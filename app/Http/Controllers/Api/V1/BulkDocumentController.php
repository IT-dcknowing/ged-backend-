<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Folder;
use App\Services\Documents\Crypto\DocumentIntegrityException;
use App\Services\Organisation\BulkDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use ZipStream\ZipStream;

/**
 * Barre de sélection multiple de l'Explorateur (étape 2, décisions B1 et B2 du 01/12/2026) :
 * corbeille, déplacement, soumission et téléchargement ZIP. Au plus 100 documents par lot.
 */
class BulkDocumentController extends Controller
{
    /** Budget de documents téléchargés en ZIP par minute et par compte (même plafond que C6). */
    private const ZIP_DOCUMENTS_PER_MINUTE = 120;

    public function __construct(private readonly BulkDocumentService $bulk) {}

    public function trash(Request $request): JsonResponse
    {
        $data = $request->validate($this->idsRules() + ['reason' => ['nullable', 'string', 'max:300']], $this->messages());
        $result = $this->bulk->trash($data['ids'], $request->user(), $data['reason'] ?? null);

        return $this->result($result, 'placé(s) dans la corbeille');
    }

    public function move(Request $request): JsonResponse
    {
        $data = $request->validate($this->idsRules() + [
            'destination_id' => ['required', 'integer'],
            'reason' => ['nullable', 'string', 'max:300'],
            'confirm_share' => ['sometimes', 'boolean'],
        ], $this->messages());
        $destination = Folder::query()->findOrFail($data['destination_id']);
        $result = $this->bulk->move($data['ids'], $destination, $request->user(), $data['reason'] ?? null, (bool) ($data['confirm_share'] ?? false));

        return $this->result($result, 'déplacé(s)');
    }

    public function submit(Request $request): JsonResponse
    {
        $data = $request->validate($this->idsRules(), $this->messages());
        $result = $this->bulk->submit($data['ids'], $request->user());

        return $this->result($result, 'soumis à validation');
    }

    /**
     * Préparation du ZIP : ce qui sera inclus, ce qui sera écarté, taille totale.
     */
    public function zipCheck(Request $request): JsonResponse
    {
        $data = $request->validate($this->idsRules(), $this->messages());
        $plan = $this->bulk->zipPlan($data['ids'], $request->user());

        return response()->json([
            'count' => $plan['documents']->count(),
            'total_bytes' => $plan['total_bytes'],
            'skipped' => $plan['skipped'],
            'ids' => $plan['documents']->pluck('id')->values(),
        ]);
    }

    /**
     * Téléchargement du ZIP (GET, pour un enregistrement natif par le navigateur, sans charger
     * l'archive en mémoire) : ids séparés par des virgules.
     */
    public function zip(Request $request): StreamedResponse|JsonResponse
    {
        $request->merge(['ids' => array_values(array_filter(array_map('intval', explode(',', (string) $request->query('ids', '')))))]);
        $data = $request->validate($this->idsRules(), $this->messages());
        $user = $request->user();
        $plan = $this->bulk->zipPlan($data['ids'], $user);
        $count = $plan['documents']->count();

        if ($count === 0) {
            return response()->json(['message' => 'Aucun document de la sélection ne peut être téléchargé.', 'skipped' => $plan['skipped']], 422);
        }

        // Un ZIP compte autant de documents qu'il en contient dans le budget par minute (choix C6).
        $key = 'document-zip|'.$user->getAuthIdentifier();
        if (RateLimiter::attempts($key) + $count > self::ZIP_DOCUMENTS_PER_MINUTE) {
            return response()->json([
                'message' => 'Trop de documents téléchargés en peu de temps : réessayez dans '.max(1, RateLimiter::availableIn($key)).' secondes.',
                'code' => 'TOO_MANY_REQUESTS',
            ], 429, ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
        }
        RateLimiter::increment($key, 60, $count);

        $fileName = 'GED_documents_'.now()->format('Y-m-d_Hi').'.zip';

        return response()->stream(function () use ($plan, $user) {
            $zip = new ZipStream(sendHttpHeaders: false, flushOutput: true, defaultEnableZeroHeader: true);

            try {
                $this->bulk->writeZip($plan['documents'], $user, $zip);
            } catch (DocumentIntegrityException $e) {
                // Altération détectée en cours d'envoi : l'archive est interrompue, l'incident journalisé.
                report($e);
            } catch (Throwable $e) {
                report($e);
            }
        }, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @return array<string, list<string>>
     */
    private function idsRules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:'.BulkDocumentService::MAX_DOCUMENTS],
            'ids.*' => ['integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'ids.required' => 'Sélectionnez au moins un document.',
            'ids.min' => 'Sélectionnez au moins un document.',
            'ids.max' => 'Cent documents au plus par action groupée.',
            'destination_id.required' => 'Choisissez le dossier de destination.',
        ];
    }

    /**
     * @param  array{done: list<array{id: int, name: string}>, skipped: list<array{id: int, name: string|null, reason: string}>}  $result
     */
    private function result(array $result, string $verb): JsonResponse
    {
        $done = count($result['done']);
        $skipped = count($result['skipped']);

        return response()->json([
            ...$result,
            'message' => $done.' document(s) '.$verb.($skipped ? ', '.$skipped.' ignoré(s)' : '').'.',
        ]);
    }
}
