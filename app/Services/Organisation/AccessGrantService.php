<?php

namespace App\Services\Organisation;

use App\Enums\AuditEvent;
use App\Models\AccessGrant;
use App\Models\Client;
use App\Models\Department;
use App\Models\Folder;
use App\Models\User;
use App\Services\Security\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Accès nominatifs (lot 2.4, décisions P1 à P5) : attribution et retrait, journalisés.
 *
 * Bénéficiaires : comptes de portée « département » ou « nominatif » (Responsable de département,
 * Collaborateur, Stagiaire, Auditeur) ; les portées « cabinet » voient déjà toute la compagnie.
 * Un seul accès par compte et par périmètre (on retire puis on attribue pour changer le mode).
 */
class AccessGrantService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{user_id: int, type: string, target_id: int, mode: string, ends_on?: string|null}  $data
     */
    public function grant(array $data, User $actor): AccessGrant
    {
        return DB::transaction(function () use ($data, $actor) {
            $user = User::query()->where('company_id', $actor->company_id)->find($data['user_id']);

            if ($user === null) {
                throw ValidationException::withMessages(['user_id' => 'Ce compte n\'appartient pas à votre compagnie.']);
            }

            // Audit de sécurité (09/12/2026) : personne ne s'ouvre lui-même un accès.
            if ($user->is($actor)) {
                throw ValidationException::withMessages(['user_id' => 'Vous ne pouvez pas vous ouvrir un accès à vous-même. Demandez-le à un autre administrateur.']);
            }

            if ($user->hasCompanyWideScope()) {
                throw ValidationException::withMessages(['user_id' => 'Ce compte voit déjà toute la compagnie : un accès nominatif est inutile.']);
            }

            $this->ensureTarget($data['type'], (int) $data['target_id']);

            if (AccessGrant::query()->where('user_id', $user->id)->where('grantable_type', $data['type'])->where('grantable_id', $data['target_id'])->exists()) {
                throw ValidationException::withMessages(['target_id' => 'Ce compte a déjà un accès sur ce périmètre : retirez-le pour en changer le mode.']);
            }

            $grant = AccessGrant::create([
                'company_id' => $actor->company_id,
                'user_id' => $user->id,
                'grantable_type' => $data['type'],
                'grantable_id' => (int) $data['target_id'],
                'permission' => $data['mode'],
                'mode' => $data['mode'],
                'ends_on' => $data['ends_on'] ?? null,
                'created_by' => $actor->id,
            ]);

            $this->audit->log(AuditEvent::AccessGrantCreated, true, $user, details: [
                'grant' => $grant->auditReference() + ['target' => self::targetLabel($grant)],
            ], actor: $actor);

            return $grant;
        });
    }

    public function revoke(AccessGrant $grant, User $actor): void
    {
        $label = self::targetLabel($grant);
        $reference = $grant->auditReference();
        $grant->delete();

        $this->audit->log(AuditEvent::AccessGrantRevoked, true, User::query()->find($grant->user_id), details: [
            'grant' => $reference + ['target' => $label],
        ], actor: $actor);
    }

    /** Libellé lisible du périmètre d'un accès. */
    public static function targetLabel(AccessGrant $grant): string
    {
        return match ($grant->grantable_type) {
            AccessGrant::TYPE_CLIENT => (fn ($c) => $c ? $c->code.' · '.$c->name : 'Client supprimé')(Client::query()->find($grant->grantable_id)),
            AccessGrant::TYPE_DEPARTMENT => (fn ($d) => $d ? 'Département '.$d->name : 'Département supprimé')(Department::query()->find($grant->grantable_id)),
            AccessGrant::TYPE_FOLDER => (fn ($f) => $f ? $f->path : 'Dossier supprimé')(Folder::query()->find($grant->grantable_id)),
            default => $grant->grantable_type.' #'.$grant->grantable_id,
        };
    }

    private function ensureTarget(string $type, int $id): void
    {
        $exists = match ($type) {
            AccessGrant::TYPE_CLIENT => Client::query()->whereKey($id)->exists(),
            AccessGrant::TYPE_DEPARTMENT => Department::query()->whereKey($id)->exists(),
            // Dossier d'un client, ou dossier de l'espace interne (rubrique restreinte, 07/12/2026).
            AccessGrant::TYPE_FOLDER => Folder::query()->whereKey($id)->exists(),
            default => false,
        };

        if (! $exists) {
            throw ValidationException::withMessages(['target_id' => 'Ce périmètre n\'existe pas dans votre compagnie.']);
        }
    }
}
