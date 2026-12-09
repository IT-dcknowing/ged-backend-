<?php

namespace App\Services\Organisation;

use App\Enums\AuditEvent;
use App\Enums\PermissionName;
use App\Models\Document;
use App\Models\DocumentDecision;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Models\User;
use App\Models\ValidationCircuitStep;
use App\Services\Security\AuditLogger;
use App\Support\AccessCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Circuit de validation (maquette : vValidations, décisions du 30/11/2026 ; circuits réutilisables
 * du 07/12/2026, série 2, point 4).
 *
 * - Le type documentaire désigne un circuit : une suite d'étapes, chacune avec son valideur
 *   (valideurs du périmètre, responsable du département du document, ou un rôle).
 * - Le circuit est copié dans le document à la soumission : le modifier ensuite ne change pas les
 *   documents en cours.
 * - Chaque étape : En attente -> En cours de vérification -> approuvée (étape suivante, ou Validé à
 *   la dernière), rejetée (motif obligatoire, le circuit s'arrête) ou renvoyée en correction (motif
 *   obligatoire, retour au déposant, reprise à l'étape 1 après correction).
 * - Personne ne valide son propre dépôt : une étape dont le seul valideur est le déposant est passée
 *   (et tracée) ; une étape sans valideur revient à la Direction. Un circuit entièrement passé
 *   demande quand même une validation de la Direction.
 * - Une nouvelle version d'un document du circuit le soumet de nouveau (RG-09).
 * - Valideurs choisis au dépôt (09/12/2026, facultatif) : ils remplacent la première étape du
 *   circuit et l'un d'eux suffit ; les étapes suivantes restent. Seuls des comptes qui peuvent
 *   valider le document (droit de valider, dossier dans leur périmètre, pas le déposant) sont
 *   acceptés ; s'ils ne le peuvent plus à la soumission, la Direction prend le relais.
 * - Aucune soumission sans valideur (07/12/2026) : si personne d'autre que le déposant ne peut
 *   valider, la soumission est refusée au lieu de laisser le document bloqué « En attente ». Les
 *   documents bloqués en cours de circuit (valideur désactivé, rôle retiré...) sont signalés aux
 *   administrateurs (blocked()).
 */
class DocumentValidationService
{
    public const REASON_MIN = 10;

    /** Valideurs choisis au dépôt : nombre maximal. */
    public const MAX_DESIGNATED = 10;

    public const NO_APPROVER = "Aucun valideur disponible : personne d'autre que le déposant ne peut valider ce document. "
        .'Un administrateur doit créer un compte Directeur ou Responsable de département, ou donner le droit de valider à un rôle.';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Statut d'un nouveau dépôt : « Déposé » sans validation, sinon brouillon ou en attente.
     */
    public static function initialStatus(DocumentType $type, bool $submit): string
    {
        if (! $type->requires_validation) {
            return Document::STATUS_DEPOSITED;
        }

        return $submit ? Document::STATUS_PENDING : Document::STATUS_DRAFT;
    }

    /** Vrai si le compte a déposé le document ou sa version courante. */
    public static function isOwnDeposit(Document $document, User $user): bool
    {
        return $document->depositor_id === $user->id || $document->currentVersion?->uploader_id === $user->id;
    }

    /**
     * Le compte est-il le valideur désigné de l'étape en cours (permission documents.validate et
     * visibilité du document vérifiées à part) ? Même règle que Document::scopeValidatableBy.
     */
    public static function matchesStep(User $user, Document $document): bool
    {
        return match ($document->validation_step_type ?? ValidationCircuitStep::PERIMETER) {
            ValidationCircuitStep::ROLE => $document->validation_step_role !== null && $user->hasRole($document->validation_step_role),
            ValidationCircuitStep::DIRECTION => $user->hasCompanyWideScope(),
            ValidationCircuitStep::DESIGNATED => in_array((int) $user->id, array_map('intval', $document->designated_validators ?? []), true),
            ValidationCircuitStep::DEPARTMENT_MANAGER => self::inUserDepartment($user, $document),
            default => $user->hasCompanyWideScope() || self::inUserDepartment($user, $document),
        };
    }

    /**
     * Document du département du compte : client suivi par le département, ou dossier du service
     * (organisation de type entreprise, 02/12/2026).
     */
    private static function inUserDepartment(User $user, Document $document): bool
    {
        if (! $user->hasDepartmentScope() || $user->department_id === null) {
            return false;
        }

        if ($document->space === 'cabinet') {
            return $document->folder !== null && (int) $document->folder->department_id === (int) $user->department_id;
        }

        return isset(AccessCache::departmentClientIds($user)[(int) $document->client_id]);
    }

    /**
     * Valideurs de l'étape en cours (sans le déposant).
     *
     * @return Collection<int, User>
     */
    public function approvers(Document $document): Collection
    {
        return $this->candidates((int) $document->company_id)
            ->filter(fn (User $user) => Gate::forUser($user)->allows('validate', $document))
            ->values();
    }

    /**
     * Comptes actifs de l'organisation qui valident (documents.validate).
     *
     * @return Collection<int, User>
     */
    private function candidates(int $companyId): Collection
    {
        return User::query()->where('company_id', $companyId)->where('is_active', true)->get()
            ->filter(fn (User $user) => $user->checkPermissionTo(PermissionName::DocumentsValidate->value))
            ->values();
    }

    /**
     * Comptes que le déposant peut désigner comme valideurs d'un document déposé dans ce dossier :
     * actifs, de l'organisation, avec le droit de valider, dossier dans leur périmètre, sauf lui-même.
     *
     * @return Collection<int, User>
     */
    public function eligibleFor(Folder $folder, User $actor): Collection
    {
        return $this->candidates((int) $folder->company_id)
            ->reject(fn (User $user) => $user->is($actor))
            ->filter(fn (User $user) => isset(AccessCache::accessibleFolderIds($user)[(int) $folder->id]))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * Contrôle des valideurs choisis au dépôt : chacun doit pouvoir valider un document de ce dossier.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function checkDesignated(Folder $folder, User $actor, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            return [];
        }

        if (count($ids) > self::MAX_DESIGNATED) {
            throw ValidationException::withMessages(['validators' => self::MAX_DESIGNATED.' valideurs au plus.']);
        }

        if (in_array((int) $actor->id, $ids, true)) {
            throw ValidationException::withMessages(['validators' => 'Personne ne valide son propre dépôt : retirez-vous de la liste des valideurs.']);
        }

        $eligible = $this->eligibleFor($folder, $actor)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $refused = array_diff($ids, $eligible);

        if ($refused !== []) {
            $names = User::query()->whereIn('id', $refused)->where('company_id', $folder->company_id)->pluck('name')->implode(', ');

            throw ValidationException::withMessages(['validators' => ($names !== '' ? $names.' ne peut' : 'Un des comptes choisis ne peut')
                .' pas valider ce document (droit de valider ou accès au dossier manquant).']);
        }

        return $ids;
    }

    /**
     * Documents en attente que personne ne peut valider à l'étape en cours (déposant exclu) :
     * signalés aux administrateurs, qui doivent désigner un valideur.
     *
     * @return Collection<int, Document>
     */
    public function blocked(int $companyId): Collection
    {
        $candidates = $this->candidates($companyId);

        return Document::query()->where('company_id', $companyId)
            ->whereIn('status', [Document::STATUS_PENDING, Document::STATUS_REVIEW])
            ->with(['folder', 'currentVersion', 'depositor:id,name'])
            ->orderBy('submitted_at')
            ->get()
            ->reject(fn (Document $document) => $candidates->contains(fn (User $user) => Gate::forUser($user)->allows('validate', $document)))
            ->values();
    }

    /**
     * Entrée dans le circuit d'un document qui vient de passer En attente (dépôt, soumission d'un
     * brouillon ou d'une correction, nouvelle version) : copie du circuit, étape 1. À appeler dans
     * la transaction ; prévenir ensuite les valideurs avec notifyCurrentStep().
     */
    public function enterCircuit(Document $document, User $actor): void
    {
        $steps = $document->type?->effectiveCircuit()?->snapshot() ?: [[
            'label' => 'Validation', 'type' => ValidationCircuitStep::PERIMETER, 'role' => null,
        ]];

        // Valideurs choisis au dépôt : ils remplacent la première étape (les suivantes restent).
        $designated = array_map('intval', $document->designated_validators ?? []);
        if ($designated !== []) {
            $names = User::query()->whereIn('id', $designated)->orderBy('name')->pluck('name')->implode(', ');
            $steps[0] = ['label' => 'Valideurs désignés : '.$names, 'type' => ValidationCircuitStep::DESIGNATED, 'role' => null];
        }

        $document->forceFill([
            'status' => Document::STATUS_PENDING,
            'validator_id' => null,
            'submitted_at' => now(),
            'decided_at' => null,
            'reject_reason' => null,
            'validation_steps' => $steps,
        ]);
        $this->record($document, $actor, DocumentDecision::SUBMITTED, null);
        $this->openStep($document, 1);

        // Personne pour valider (même la Direction, déposant exclu) : refus, la transaction annule tout.
        if ($document->status === Document::STATUS_PENDING && $this->approvers($document)->isEmpty()) {
            throw ValidationException::withMessages(['status' => self::NO_APPROVER]);
        }

        $document->save();
    }

    /**
     * Prévient les valideurs de l'étape en cours (après validation de la transaction).
     */
    public function notifyCurrentStep(Document $document, User $actor): void
    {
        if ($document->status !== Document::STATUS_PENDING) {
            return;
        }

        // Étape « valideurs du périmètre » : règle d'origine (le responsable concerné, sinon la
        // Direction), pour ne pas prévenir toute la Direction de chaque dépôt.
        $this->notifications->documentSubmitted($document, $actor,
            $document->validation_step_type === ValidationCircuitStep::PERIMETER ? null : $this->approvers($document));
    }

    public function submit(Document $document, User $actor): Document
    {
        $this->expectStatus($document, [Document::STATUS_DRAFT, Document::STATUS_CORRECTION], 'Seul un brouillon ou un document à corriger peut être soumis à validation.');

        return $this->transition($document, $actor, AuditEvent::DocumentSubmitted, function (Document $locked) use ($actor) {
            $this->enterCircuit($locked, $actor);

            return null;
        });
    }

    public function takeInCharge(Document $document, User $actor): Document
    {
        $this->expectStatus($document, [Document::STATUS_PENDING], 'Seul un document en attente peut être pris en charge.');

        return $this->transition($document, $actor, AuditEvent::DocumentTakenInCharge, function (Document $locked) use ($actor) {
            $locked->forceFill(['status' => Document::STATUS_REVIEW, 'validator_id' => $actor->id])->save();
            $this->record($locked, $actor, DocumentDecision::TAKEN, null);

            return null;
        });
    }

    /**
     * Approuve l'étape en cours : étape suivante, ou document validé à la dernière étape.
     */
    public function approve(Document $document, User $actor): Document
    {
        $this->expectStatus($document, [Document::STATUS_PENDING, Document::STATUS_REVIEW], 'Ce document n\'est pas en attente de validation.');
        $final = false;

        $result = $this->transition($document, $actor, AuditEvent::DocumentApproved, function (Document $locked) use ($actor, &$final) {
            $step = (int) ($locked->validation_step ?? 1);
            $last = $step >= count($locked->validation_steps ?? []);
            $this->record($locked, $actor, $last ? DocumentDecision::APPROVED : DocumentDecision::STEP_APPROVED, null);
            $locked->forceFill(['validator_id' => $actor->id]);

            if ($last) {
                $this->complete($locked);
            } else {
                $this->openStep($locked, $step + 1);
            }

            $locked->save();
            $final = $locked->status === Document::STATUS_APPROVED;

            return $final ? null : AuditEvent::DocumentStepApproved;
        });

        $final
            ? $this->notifications->documentDecided($result, $actor, 'approved')
            : $this->notifyCurrentStep($result, $actor);

        return $result;
    }

    public function reject(Document $document, User $actor, string $reason): Document
    {
        $this->expectStatus($document, [Document::STATUS_PENDING, Document::STATUS_REVIEW], 'Ce document n\'est pas en attente de validation.');
        $reason = $this->reason($reason, 'Le motif du rejet');

        $result = $this->transition($document, $actor, AuditEvent::DocumentRejected, function (Document $locked) use ($actor, $reason) {
            $this->decide($locked, $actor, Document::STATUS_REJECTED, DocumentDecision::REJECTED, $reason);

            return null;
        }, $reason);

        $this->notifications->documentDecided($result, $actor, 'rejected');

        return $result;
    }

    /**
     * Demande de correction : le document revient au déposant (« À corriger ») ; il repart de
     * l'étape 1 quand il est de nouveau soumis ou qu'une nouvelle version est déposée.
     */
    public function requestCorrection(Document $document, User $actor, string $reason): Document
    {
        $this->expectStatus($document, [Document::STATUS_PENDING, Document::STATUS_REVIEW], 'Ce document n\'est pas en attente de validation.');
        $reason = $this->reason($reason, 'Le motif de la demande de correction');

        $result = $this->transition($document, $actor, AuditEvent::DocumentCorrectionRequested, function (Document $locked) use ($actor, $reason) {
            $this->decide($locked, $actor, Document::STATUS_CORRECTION, DocumentDecision::CORRECTION, $reason);

            return null;
        }, $reason);

        $this->notifications->documentDecided($result, $actor, 'correction');

        return $result;
    }

    /**
     * Après une nouvelle version : un document du circuit (hors brouillon) repart de l'étape 1, les
     * décisions précédentes restent dans l'historique.
     */
    public function resubmitAfterNewVersion(Document $document, User $actor): void
    {
        if (! $document->inWorkflow() || $document->status === Document::STATUS_DRAFT) {
            return;
        }

        $this->enterCircuit($document, $actor);
        $this->notifyCurrentStep($document, $actor);
    }

    /**
     * Ouvre l'étape $position : valideur désigné, passage si le déposant en est le seul valideur,
     * repli sur la Direction si l'étape n'a aucun valideur. Après la dernière étape : validé.
     */
    private function openStep(Document $document, int $position): void
    {
        $steps = $document->validation_steps ?? [];
        $start = $position;

        for (; $position <= count($steps); $position++) {
            $step = $steps[$position - 1];
            $this->assign($document, $position, $step['type'] ?? ValidationCircuitStep::PERIMETER, $step['role'] ?? null);

            if ($this->approvers($document)->isNotEmpty()) {
                return;
            }

            if ($this->depositorIsApprover($document)) {
                $this->record($document, null, DocumentDecision::STEP_SKIPPED, 'Le déposant est le valideur désigné de cette étape : personne ne valide son propre dépôt.');

                continue;
            }

            // Aucun valideur pour cette étape : la Direction prend le relais.
            $this->assign($document, $position, ValidationCircuitStep::DIRECTION, null);

            return;
        }

        if ($start === 1) {
            // Toutes les étapes ont été passées : une validation de la Direction reste nécessaire.
            $this->assign($document, max(1, count($steps)), ValidationCircuitStep::DIRECTION, null);

            return;
        }

        // Les étapes restantes ont été passées après au moins une approbation : document validé.
        $this->complete($document);
    }

    private function assign(Document $document, int $position, string $type, ?string $role): void
    {
        $document->forceFill([
            'status' => Document::STATUS_PENDING,
            'validator_id' => null,
            'validation_step' => $position,
            'validation_step_type' => $type,
            'validation_step_role' => $type === ValidationCircuitStep::ROLE ? $role : null,
        ]);
    }

    private function complete(Document $document): void
    {
        $document->forceFill([
            'status' => Document::STATUS_APPROVED,
            'decided_at' => now(),
            'reject_reason' => null,
        ]);
    }

    private function decide(Document $document, User $actor, string $status, string $action, string $reason): void
    {
        $this->record($document, $actor, $action, $reason);
        $document->forceFill([
            'status' => $status,
            'validator_id' => $actor->id,
            'decided_at' => now(),
            'reject_reason' => mb_substr($reason, 0, 500),
        ])->save();
    }

    private function depositorIsApprover(Document $document): bool
    {
        $depositor = $document->depositor_id !== null ? User::query()->find($document->depositor_id) : null;

        return $depositor !== null && $depositor->is_active
            && $depositor->checkPermissionTo(PermissionName::DocumentsValidate->value)
            && Gate::forUser($depositor)->allows('view', $document)
            && self::matchesStep($depositor, $document);
    }

    private function reason(string $reason, string $subject): string
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < self::REASON_MIN) {
            throw ValidationException::withMessages(['reason' => $subject.' doit compter au moins '.self::REASON_MIN.' caractères.']);
        }

        return $reason;
    }

    /**
     * @param  list<string>  $allowed
     */
    private function expectStatus(Document $document, array $allowed, string $message): void
    {
        if (! in_array($document->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }

    /**
     * Applique une décision sous verrou ; $apply peut remplacer l'événement journalisé.
     *
     * @param  callable(Document): ?AuditEvent  $apply
     */
    private function transition(Document $document, User $actor, AuditEvent $event, callable $apply, ?string $reason = null): Document
    {
        $result = DB::transaction(function () use ($document, $actor, $event, $apply, $reason) {
            $locked = Document::query()->lockForUpdate()->findOrFail($document->id);
            $from = $locked->status;
            $fromStep = $locked->validation_step;

            // Le statut ou l'étape ont pu changer entre l'affichage et l'action (autre valideur).
            if ($from !== $document->status || $fromStep !== $document->validation_step) {
                throw ValidationException::withMessages(['status' => 'Le statut du document a changé entre-temps : actualisez la page.']);
            }

            $event = $apply($locked) ?? $event;
            $steps = $locked->validation_steps ?? [];

            $this->audit->log($event, true, details: array_filter([
                'document' => $locked->auditReference(),
                'from' => Document::STATUS_LABELS[$from] ?? $from,
                'to' => Document::STATUS_LABELS[$locked->status] ?? $locked->status,
                'step' => $fromStep !== null && isset($steps[$fromStep - 1]) ? $fromStep.'/'.count($steps).' · '.$steps[$fromStep - 1]['label'] : null,
                'version' => $locked->versions_count,
                'reason' => $reason,
            ], fn ($v) => $v !== null), actor: $actor);

            return $locked;
        });

        if ($event === AuditEvent::DocumentSubmitted) {
            $this->notifyCurrentStep($result, $actor);
        }

        return $result;
    }

    /**
     * Décision de l'historique, avec l'étape où elle a été prise.
     */
    private function record(Document $document, ?User $actor, string $action, ?string $reason): void
    {
        $step = $action === DocumentDecision::SUBMITTED ? null : $document->validation_step;
        $label = $step !== null ? ($document->validation_steps[$step - 1]['label'] ?? null) : null;

        DocumentDecision::create([
            'company_id' => $document->company_id,
            'document_id' => $document->id,
            'user_id' => $actor?->id,
            'action' => $action,
            'step' => $step,
            'step_label' => $label,
            'reason' => $reason !== null ? mb_substr($reason, 0, 500) : null,
            'version_number' => $document->versions_count,
            'created_at' => now(),
        ]);
    }
}
