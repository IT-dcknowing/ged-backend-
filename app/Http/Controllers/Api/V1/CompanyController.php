<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Admin\UserController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Companies\StoreCompanyAdministratorRequest;
use App\Http\Requests\Companies\StoreCompanyRequest;
use App\Http\Requests\Companies\UpdateCompanyRequest;
use App\Http\Resources\AdminUserResource;
use App\Http\Resources\CompanyResource;
use App\Models\Company;
use App\Services\Organisation\CompanyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Gestion des compagnies (étape A, M1). Réservée au Super Administrateur de la plateforme
 * (permission companies.manage, contrôlée par la route).
 */
class CompanyController extends Controller
{
    public function __construct(private readonly CompanyService $companies) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $companies = Company::query()
            ->withCount('users')
            ->withSum('documentVersions as storage_used_bytes', 'size_bytes')
            ->with('administrators:id,name,email,is_active,company_id')
            ->when($filters['search'] ?? null, function ($q, $search) {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
                $q->where(fn ($q) => $q
                    ->whereRaw("name like ? escape '!'", [$pattern])
                    ->orWhereRaw("code like ? escape '!'", [$pattern]));
            })
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('is_active', $status === 'active'))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        return CompanyResource::collection($companies);
    }

    public function show(Company $company): CompanyResource
    {
        return new CompanyResource($company->loadCount('users')->loadSum('documentVersions as storage_used_bytes', 'size_bytes')->load(['administrators', 'creator:id,name']));
    }

    public function store(StoreCompanyRequest $request): JsonResponse
    {
        $company = $this->companies->create($request->validated(), $request->user());

        return (new CompanyResource($company->loadCount('users')->loadSum('documentVersions as storage_used_bytes', 'size_bytes')->load(['administrators', 'creator:id,name'])))
            ->additional(['message' => 'Compagnie créée, avec son arborescence et ses référentiels documentaires.'])
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateCompanyRequest $request, Company $company): CompanyResource
    {
        $company = $this->companies->update($company, $request->validated(), $request->user());

        return new CompanyResource($company->loadCount('users')->loadSum('documentVersions as storage_used_bytes', 'size_bytes')->load(['administrators', 'creator:id,name']));
    }

    public function deactivate(Request $request, Company $company): CompanyResource
    {
        $company = $this->companies->deactivate($company, $request->user());

        return (new CompanyResource($company->loadCount('users')->loadSum('documentVersions as storage_used_bytes', 'size_bytes')->load('administrators')))
            ->additional(['message' => 'Compagnie désactivée. Ses comptes ne peuvent plus se connecter.']);
    }

    public function activate(Request $request, Company $company): CompanyResource
    {
        $company = $this->companies->activate($company, $request->user());

        return (new CompanyResource($company->loadCount('users')->loadSum('documentVersions as storage_used_bytes', 'size_bytes')->load('administrators')))
            ->additional(['message' => 'Compagnie réactivée.']);
    }

    /**
     * Crée un Administrateur de compagnie ; ses identifiants lui sont envoyés par e-mail (08/12/2026).
     */
    public function storeAdministrator(StoreCompanyAdministratorRequest $request, Company $company): JsonResponse
    {
        [$user, $sent] = $this->companies->createAdministrator($company, $request->validated(), $request->user());

        return (new AdminUserResource($user->load('company')))
            ->additional(UserController::credentialsOutcome($user, $sent, 'Administrateur créé.'))
            ->response()
            ->setStatusCode(201);
    }
}
