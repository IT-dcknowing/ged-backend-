<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Document;
use App\Models\Folder;
use App\Services\Documents\Processing\TextIndex;
use App\Support\AccessCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Recherche globale de l'en-tête (maquette : globalSearch) : documents, clients et dossiers du
 * périmètre du compte, tous clients confondus. Recherche sur les métadonnées (nom calculé,
 * libellé, tiers, type), pas encore sur le contenu des fichiers.
 */
class SearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']], ['q.min' => 'Saisissez au moins 2 caractères.']);
        $q = trim($data['q']);
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';

        // Compte de la plateforme : aucun contenu documentaire (M1).
        if ($user->isPlatformAccount()) {
            return response()->json(['documents' => [], 'clients' => [], 'folders' => [], 'q' => $q]);
        }

        // Étape 3 (T3) : documents dont le CONTENU contient tous les mots (index de mots chiffrés).
        $content = app(TextIndex::class)->matchingIds($q, (int) $user->company_id);
        $contentIds = $content ? (clone $content)->limit(500)->pluck('document_id')->map(fn ($id) => (int) $id)->flip() : collect();

        $documents = Document::query()->readableBy($user)
            ->where(fn ($w) => $w->where('stored_name', 'like', $like)->orWhere('label', 'like', $like)->orWhere('tiers', 'like', $like)
                ->orWhereHas('type', fn ($t) => $t->where('name', 'like', $like)->orWhere('code', 'like', $like))
                ->when($content, fn ($w) => $w->orWhereIn('id', $content)))
            ->with(['client:id,code,name', 'folder:id,name,path,client_id'])
            ->orderByDesc('updated_at')->limit(5)->get();

        $perimeter = AccessCache::accessibleFolderIds($user);

        $clients = Client::query()->visibleTo($user)
            ->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('code', 'like', $like))
            ->orderBy('name')->limit(4)->get(['id', 'code', 'name', 'is_active']);

        $folders = Folder::query()->visibleTo($user)->where('name', 'like', $like)
            ->with('client:id,code,name')->orderBy('path')->limit(5)->get(['id', 'name', 'code', 'path', 'space', 'client_id']);

        return response()->json([
            'q' => $q,
            'documents' => $documents->map(fn (Document $d) => [
                'id' => $d->id,
                'name' => $d->stored_name,
                'label' => $d->label,
                'status' => $d->status,
                'status_label' => Document::STATUS_LABELS[$d->status] ?? $d->status,
                'space' => $d->space,
                'client' => $d->client ? ['id' => $d->client->id, 'code' => $d->client->code, 'name' => $d->client->name] : null,
                // Document partagé avec le compte (série 2, point 6.1) : son dossier n'est pas
                // accessible, il s'ouvre depuis « Partagés avec moi ».
                'shared' => ! isset($perimeter[(int) $d->folder_id]),
                'folder_id' => isset($perimeter[(int) $d->folder_id]) ? $d->folder_id : null,
                'folder_path' => isset($perimeter[(int) $d->folder_id]) ? $d->folder?->path : null,
                'in_content' => $contentIds->has($d->id),
            ]),
            'clients' => $clients->map(fn (Client $c) => ['id' => $c->id, 'code' => $c->code, 'name' => $c->name, 'is_active' => (bool) $c->is_active]),
            'folders' => $folders->map(fn (Folder $f) => [
                'id' => $f->id,
                'name' => trim(($f->code ? $f->code.' ' : '').$f->name),
                'path' => $f->path,
                'space' => $f->space,
                'client' => $f->client ? ['id' => $f->client->id, 'name' => $f->client->name] : null,
            ]),
        ]);
    }
}
