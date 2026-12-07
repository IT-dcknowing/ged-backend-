<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditEvent;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentTypeResource;
use App\Models\Department;
use App\Models\DocumentCategory;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Models\User;
use App\Services\Organisation\CompanySettingsService;
use App\Services\Organisation\DocumentStorageService;
use App\Services\Organisation\FolderService;
use App\Services\Organisation\StorageQuotaService;
use App\Services\Security\AuditLogger;
use App\Support\DocumentTree;
use App\Support\FileFormats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Paramètres (maquette : vSettings, décisions S1 à S4 du 30/11/2026).
 *
 * Accès : settings.manage (Administrateur de compagnie : tout) ou settings.documentary
 * (Responsable GED : sections documentaires ; notifications en lecture seule, comme la maquette).
 */
class SettingsController extends Controller
{
    public function __construct(
        private readonly CompanySettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly StorageQuotaService $quota,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureAccess($user);

        return response()->json([
            'settings' => $this->settings->all(),
            'can' => $this->can($user),
            'categories' => DocumentCategory::query()->withCount('types')->orderBy('name')->get()
                ->map(fn (DocumentCategory $c) => ['id' => $c->id, 'code' => $c->code, 'name' => $c->name, 'types' => (int) $c->types_count]),
            'types' => DocumentTypeResource::collection(DocumentType::query()->with('category')->orderBy('space')->orderBy('position')->orderBy('code')->get())->resolve($request),
            'targets' => DocumentTree::targets($user->company?->organizationType()),
            'naming' => [
                'pattern' => 'AAAA-MM-JJ_PROPRIETAIRE_TYPE_TIERS_LIBELLE.ext',
                'rules' => 'Propriétaire : code du client, ou CAB pour l\'Espace Cabinet. Tiers : « Divers » s\'il n\'est pas renseigné. Accents translittérés, espaces remplacés par des tirets ; suffixe « -2 » si le nom existe déjà dans le dossier.',
            ],
            'deposit' => [
                'max_cap_mb' => intdiv(DocumentStorageService::MAX_BYTES, 1024 * 1024),
                'max_files' => 20,
                // Formats (04/12/2026) : chaque format du catalogue, autorisé ou refusé par l'organisation ;
                // les programmes et scripts sont toujours refusés et ne peuvent pas être déplacés.
                'formats' => $this->formats((int) $user->company_id),
                'forbidden' => array_map('strtoupper', FileFormats::FORBIDDEN),
                'antivirus' => 'Analyse ClamAV prévue en production ; en local, les fichiers sont marqués « Non analysé ».',
            ],
            // Quota de stockage (décision B4) : espace utilisé en clair, quota fixé par la plateforme.
            'storage' => $this->quota->summary((int) $user->company_id),
            // Confidentialité des rubriques de l'espace interne (07/12/2026, série 2, point 5).
            'rubrics' => Folder::query()->where('space', 'cabinet')->whereNull('parent_id')->orderBy('position')->orderBy('code')->get()
                ->map(fn (Folder $f) => [
                    'id' => $f->id,
                    'code' => $f->code,
                    'name' => $f->name,
                    'access_level' => $f->access_level,
                    'permission' => $f->permission !== null,
                    'locked' => in_array($f->model_key, ['cab/'.DocumentTree::SERVICES, 'cab/'.DocumentTree::SHARED], true),
                ])->values(),
            'departments' => Department::query()->where('is_active', true)->with('manager:id,name')->withCount('clients')->orderBy('name')->get()
                ->map(fn (Department $d) => ['id' => $d->id, 'code' => $d->code, 'name' => $d->name, 'manager' => $d->manager?->name, 'clients' => (int) $d->clients_count]),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureAccess($user);
        $data = $request->validate(['settings' => ['required', 'array', 'min:1']]);

        return response()->json([
            'settings' => $this->settings->update($data['settings'], $user),
            'message' => 'Paramètres enregistrés.',
        ]);
    }

    /**
     * Renommage d'une catégorie (décision S2) : pas d'ajout ni de retrait.
     */
    public function renameCategory(Request $request, DocumentCategory $category): JsonResponse
    {
        $user = $request->user();

        if ($user->isPlatformAccount() || ! $user->checkPermissionTo(PermissionName::SettingsDocumentary->value)) {
            throw new AccessDeniedHttpException('Le renommage des catégories est réservé au Responsable GED et à l\'Administrateur de compagnie.');
        }

        $data = $request->validate(['name' => ['required', 'string', 'min:3', 'max:120']], ['name.min' => 'Le nom doit compter au moins 3 caractères.']);
        $before = $category->name;
        $category->forceFill(['name' => trim($data['name'])])->save();

        if ($before !== $category->name) {
            $this->audit->log(AuditEvent::DocumentCategoryRenamed, true, details: [
                'category' => ['id' => $category->id, 'code' => $category->code],
                'before' => $before,
                'after' => $category->name,
            ], actor: $user);
        }

        return response()->json([
            'data' => ['id' => $category->id, 'code' => $category->code, 'name' => $category->name, 'types' => $category->types()->count()],
            'message' => 'Catégorie renommée.',
        ]);
    }

    /**
     * Niveau d'accès d'une rubrique de l'espace interne : Administrateur et Responsable GED.
     */
    public function updateRubricAccess(Request $request, Folder $folder): JsonResponse
    {
        $user = $request->user();
        $this->ensureAccess($user);

        if (! $user->checkPermissionTo(PermissionName::SettingsDocumentary->value)) {
            throw new AccessDeniedHttpException("La confidentialité des rubriques est réservée au Responsable GED et à l'Administrateur de compagnie.");
        }

        $data = $request->validate(['access_level' => ['required', 'in:tous,restreint']], ['access_level.in' => "Niveau d'accès inconnu."]);
        $folder = app(FolderService::class)->setAccessLevel($folder, $data['access_level'], $user);

        return response()->json([
            'data' => ['id' => $folder->id, 'name' => $folder->name, 'access_level' => $folder->access_level],
            'message' => $folder->access_level === DocumentTree::ACCESS_ALL ? 'Rubrique ouverte à tous les membres.' : 'Rubrique restreinte.',
        ]);
    }

    /**
     * @return list<array{ext: string, label: string, allowed: bool, active: bool}>
     */
    private function formats(int $companyId): array
    {
        $allowed = app(DocumentStorageService::class)->allowedFormats($companyId);

        return array_map(fn (string $ext) => [
            'ext' => $ext,
            'label' => FileFormats::CATALOGUE[$ext][0],
            'allowed' => in_array($ext, $allowed, true),
            'active' => FileFormats::isActive($ext),
        ], array_keys(FileFormats::CATALOGUE));
    }

    /**
     * @return array{manage: bool, documentary: bool}
     */
    private function can(User $user): array
    {
        return [
            'manage' => $user->checkPermissionTo(PermissionName::SettingsManage->value),
            'documentary' => $user->checkPermissionTo(PermissionName::SettingsDocumentary->value),
        ];
    }

    private function ensureAccess(User $user): void
    {
        $can = $this->can($user);

        if ($user->isPlatformAccount() || (! $can['manage'] && ! $can['documentary'])) {
            throw new AccessDeniedHttpException('Les paramètres ne sont pas disponibles pour votre profil.');
        }
    }
}
