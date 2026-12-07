<?php

namespace App\Services\Organisation;

use App\Enums\AuditEvent;
use App\Models\Document;
use App\Models\DocumentShare;
use App\Models\User;
use App\Services\Security\AuditLogger;
use App\Support\AccessCache;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Partage nominatif d'un document (08/12/2026, série 2, point 6.1).
 *
 * - Destinataires : comptes actifs de la même organisation (jamais le compte qui partage).
 * - Consultation seule : le destinataire voit, prévisualise et télécharge (selon son rôle) ce
 *   document, sans le dossier qui le contient ; il ne peut ni le modifier, ni le déplacer, ni le
 *   supprimer, ni le valider, ni le partager à son tour.
 * - Distinct de la validation : partager ne soumet rien, ne change pas le statut et ne fait pas du
 *   destinataire un valideur ; le circuit du type reste le seul chemin de validation.
 */
class DocumentShareService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Comptes de l'organisation proposés comme destinataires.
     *
     * @return Collection<int, User>
     */
    public function recipients(User $actor): Collection
    {
        return User::query()->where('company_id', $actor->company_id)->where('is_active', true)
            ->whereKeyNot($actor->id)->with(['department:id,name', 'roles:id,name'])
            ->orderBy('name')->limit(1000)->get()
            ->reject(fn (User $user) => $user->isPlatformAccount())->values();
    }

    /**
     * @param  list<int>  $userIds
     * @return Collection<int, User> destinataires ajoutés (déjà destinataires exclus)
     */
    public function share(Document $document, array $userIds, User $actor): Collection
    {
        $ids = collect($userIds)->map(fn ($id) => (int) $id)->unique()->reject(fn (int $id) => $id === $actor->id)->values();

        if ($ids->count() > DocumentShare::MAX_RECIPIENTS) {
            throw ValidationException::withMessages(['share_with' => 'Vingt destinataires au plus.']);
        }

        $users = User::query()->whereIn('id', $ids)->where('company_id', $document->company_id)->where('is_active', true)->get()
            ->reject(fn (User $user) => $user->isPlatformAccount());

        if ($users->count() !== $ids->count()) {
            throw ValidationException::withMessages(['share_with' => 'Destinataire inconnu ou hors de votre organisation.']);
        }

        $already = $document->shares()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $added = $users->reject(fn (User $user) => in_array($user->id, $already, true))->values();

        foreach ($added as $user) {
            DocumentShare::create([
                'company_id' => $document->company_id,
                'document_id' => $document->id,
                'user_id' => $user->id,
                'shared_by' => $actor->id,
                'created_at' => now(),
            ]);
        }

        if ($added->isNotEmpty()) {
            AccessCache::forget();
            $this->audit->log(AuditEvent::DocumentShared, true, details: [
                'document' => $document->auditReference(),
                'recipients' => $added->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->all(),
            ], actor: $actor);
            $this->notifications->documentShared($document, $actor, $added);
        }

        return $added;
    }

    public function revoke(Document $document, User $recipient, User $actor): void
    {
        $deleted = $document->shares()->where('user_id', $recipient->id)->delete();

        if ($deleted > 0) {
            AccessCache::forget();
            $this->audit->log(AuditEvent::DocumentShareRevoked, true, details: [
                'document' => $document->auditReference(),
                'recipient' => ['id' => $recipient->id, 'name' => $recipient->name],
            ], actor: $actor);
        }
    }
}
