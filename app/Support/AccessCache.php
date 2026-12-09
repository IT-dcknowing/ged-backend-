<?php

namespace App\Support;

use App\Models\DocumentShare;
use App\Models\Folder;
use App\Models\User;
use App\Services\Organisation\PerimeterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Mémoire des droits calculés pendant UNE requête HTTP (optimisation du 01/12/2026).
 *
 * Une liste de documents évaluait pour chaque document et chaque action (voir, télécharger,
 * déplacer, modifier, supprimer, valider) la même requête « dossiers accessibles au compte ». Le
 * résultat est désormais calculé une fois par requête et par compte.
 *
 * Stocké dans les attributs de la requête courante : chaque nouvelle requête (et chaque requête de
 * test) repart de zéro ; aucune donnée ne survit d'une requête à l'autre.
 */
final class AccessCache
{
    /**
     * Dossiers dont le contenu est accessible au compte (Folder::accessibleTo), en clés.
     *
     * @return array<int, true>
     */
    public static function accessibleFolderIds(User $user): array
    {
        return self::remember('folders.'.$user->getKey(), fn () => array_fill_keys(
            Folder::query()->accessibleTo($user)->pluck('id')->map(fn ($id) => (int) $id)->all(),
            true,
        ));
    }

    /**
     * Documents partagés nommément avec le compte (consultation seule), en clés.
     *
     * @return array<int, true>
     */
    public static function sharedDocumentIds(User $user): array
    {
        return self::remember('shared-documents.'.$user->getKey(), fn () => array_fill_keys(
            DocumentShare::query()->withoutGlobalScopes()->where('user_id', $user->id)->where('company_id', $user->company_id)
                ->pluck('document_id')->map(fn ($id) => (int) $id)->all(),
            true,
        ));
    }

    /**
     * Clients suivis par le département du compte, en clés.
     *
     * @return array<int, true>
     */
    public static function departmentClientIds(User $user): array
    {
        if ($user->department_id === null) {
            return [];
        }

        return self::remember('department-clients.'.$user->getKey(), fn () => array_fill_keys(
            DB::table('client_department')->where('department_id', $user->department_id)->pluck('client_id')->map(fn ($id) => (int) $id)->all(),
            true,
        ));
    }

    /**
     * Dossier ouvert en écriture au compte (PerimeterService::canWrite), mémorisé par dossier.
     */
    public static function canWrite(User $user, Folder|int $folder): bool
    {
        $id = $folder instanceof Folder ? (int) $folder->getKey() : $folder;

        return self::remember('writable.'.$user->getKey().'.'.$id, function () use ($user, $folder) {
            $folder = $folder instanceof Folder ? $folder : Folder::query()->find($folder);

            return $folder !== null && PerimeterService::canWrite($user, $folder);
        });
    }

    /**
     * Le dossier existe encore dans la compagnie du compte (journal d'activité : un dossier supprimé
     * n'a plus de droits à vérifier).
     */
    public static function folderExists(User $user, int $folderId): bool
    {
        return self::remember('folder-exists.'.$user->getKey().'.'.$folderId, fn () => Folder::query()->whereKey($folderId)->exists());
    }

    /** À appeler après une modification des droits au cours de la même requête. */
    public static function forget(): void
    {
        $request = self::request();

        foreach (array_keys($request?->attributes->all() ?? []) as $key) {
            if (str_starts_with((string) $key, 'access-cache.')) {
                $request->attributes->remove($key);
            }
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $compute
     * @return T
     */
    private static function remember(string $key, callable $compute)
    {
        $request = self::request();

        if ($request === null) {
            return $compute();
        }

        $key = 'access-cache.'.$key;

        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, $compute());
        }

        return $request->attributes->get($key);
    }

    private static function request(): ?Request
    {
        return app()->bound('request') ? app('request') : null;
    }
}
