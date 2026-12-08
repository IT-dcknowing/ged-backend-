<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Folder;
use App\Services\Organisation\ClipboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Coller dans l'Explorateur (Ctrl+V, 08/12/2026) les documents et dossiers copiés (Ctrl+C) ou
 * coupés (Ctrl+X). Le presse-papiers est tenu par l'interface : le serveur reçoit les éléments et
 * le dossier de destination, et applique les mêmes règles qu'un dépôt ou un déplacement.
 */
class ClipboardController extends Controller
{
    public function __construct(private readonly ClipboardService $clipboard) {}

    public function paste(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'in:copy,cut'],
            'destination_id' => ['required', 'integer'],
            'documents' => ['array', 'max:'.ClipboardService::MAX_DOCUMENTS],
            'documents.*' => ['integer', 'min:1'],
            'folders' => ['array', 'max:'.ClipboardService::MAX_FOLDERS],
            'folders.*' => ['integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:300'],
            'confirm_share' => ['sometimes', 'boolean'],
        ], [
            'mode.required' => 'Copiez ou coupez d\'abord des éléments.',
            'mode.in' => 'Copiez ou coupez d\'abord des éléments.',
            'destination_id.required' => 'Ouvrez le dossier dans lequel coller.',
            'documents.max' => ClipboardService::MAX_DOCUMENTS.' documents au plus par collage.',
            'folders.max' => ClipboardService::MAX_FOLDERS.' dossiers au plus par collage.',
        ]);

        $documents = $data['documents'] ?? [];
        $folders = $data['folders'] ?? [];

        if ($documents === [] && $folders === []) {
            return response()->json(['message' => 'Le presse-papiers est vide : copiez ou coupez d\'abord des éléments.', 'errors' => ['items' => ['Le presse-papiers est vide.']]], 422);
        }

        $destination = Folder::query()->findOrFail($data['destination_id']);
        $result = $this->clipboard->paste($data['mode'], $documents, $folders, $destination, $request->user(), $data['reason'] ?? null, (bool) ($data['confirm_share'] ?? false));

        $done = count($result['done']);
        $skipped = count($result['skipped']);
        $verb = $data['mode'] === 'cut' ? 'déplacé(s)' : 'copié(s)';

        return response()->json([
            ...$result,
            'message' => $done.' élément(s) '.$verb.($skipped ? ', '.$skipped.' ignoré(s)' : '').'.',
        ]);
    }
}
