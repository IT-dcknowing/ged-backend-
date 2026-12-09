<?php

namespace App\Models;

use App\Enums\PermissionName;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Document déposé (lot 3.2, décisions D1 à D5, X3, X4).
 *
 * La fiche porte le type, le tiers, le libellé, le montant (FCFA, entier) et la date ; le
 * fichier est dans document_versions (un nouveau fichier crée une version). Suppression logique.
 */
#[Fillable([
    'company_id', 'space', 'client_id', 'folder_id', 'document_type_id', 'stored_name', 'label', 'tiers',
    'amount', 'document_date', 'status', 'current_version_id', 'versions_count', 'depositor_id',
    'validator_id', 'submitted_at', 'decided_at', 'reject_reason',
    'validation_steps', 'validation_step', 'validation_step_type', 'validation_step_role',
    'designated_validators',
])]
class Document extends Model
{
    use BelongsToCompany;

    /** Type sans validation : classé directement (X3). */
    public const STATUS_DEPOSITED = 'depose';

    /** Circuit de validation (maquette : STATUS_META). */
    public const STATUS_DRAFT = 'brouillon';

    public const STATUS_PENDING = 'attente';

    public const STATUS_REVIEW = 'verification';

    public const STATUS_APPROVED = 'valide';

    public const STATUS_REJECTED = 'rejete';

    /** Correction demandée par un valideur (série 2, point 4) : retour au déposant, reprise à l'étape 1. */
    public const STATUS_CORRECTION = 'correction';

    public const STATUS_LABELS = [
        self::STATUS_DEPOSITED => 'Déposé',
        self::STATUS_DRAFT => 'Brouillon',
        self::STATUS_PENDING => 'En attente',
        self::STATUS_REVIEW => 'En cours de vérification',
        self::STATUS_APPROVED => 'Validé',
        self::STATUS_REJECTED => 'Rejeté',
        self::STATUS_CORRECTION => 'À corriger',
    ];

    /** Statuts du circuit de validation (tout sauf « Déposé »). */
    public const WORKFLOW_STATUSES = [self::STATUS_DRAFT, self::STATUS_PENDING, self::STATUS_REVIEW, self::STATUS_APPROVED, self::STATUS_REJECTED, self::STATUS_CORRECTION];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'document_date' => 'date',
            'versions_count' => 'integer',
            'deleted_at' => 'datetime',
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
            'validation_steps' => 'array',
            'designated_validators' => 'array',
            'validation_step' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // Les documents supprimés (suppression logique) n'apparaissent nulle part.
        static::addGlobalScope('not_deleted', fn (Builder $query) => $query->whereNull('documents.deleted_at'));
    }

    /**
     * @return BelongsTo<Folder, $this>
     */
    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class);
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<DocumentType, $this>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class, 'document_type_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function depositor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'depositor_id');
    }

    /**
     * @return HasMany<DocumentVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(DocumentVersion::class)->orderByDesc('version_number');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validator_id');
    }

    /**
     * @return HasMany<DocumentDecision, $this>
     */
    public function decisions(): HasMany
    {
        return $this->hasMany(DocumentDecision::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    /** Vrai si le document suit le circuit de validation. */
    public function inWorkflow(): bool
    {
        return in_array($this->status, self::WORKFLOW_STATUSES, true);
    }

    /**
     * Auteur de la mise à la corbeille.
     *
     * @return BelongsTo<User, $this>
     */
    public function deleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    /**
     * @return BelongsTo<DocumentVersion, $this>
     */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class, 'current_version_id');
    }

    /**
     * Documents rangés dans des dossiers visibles par le compte.
     *
     * @param  Builder<Document>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        // Lot 2.4 : dossiers accessibles (sans les parents vus pour la seule navigation).
        $query->whereIn('folder_id', Folder::query()->accessibleTo($user)->select('id'));
    }

    /**
     * Documents consultables : ceux du périmètre (visibleTo) et ceux partagés nommément avec le
     * compte (série 2, point 6.1). Un partage ne donne que la consultation : déplacer, modifier,
     * supprimer ou valider restent limités au périmètre (visibleTo, DocumentPolicy).
     *
     * @param  Builder<Document>  $query
     */
    public function scopeReadableBy(Builder $query, User $user): void
    {
        $query->where(fn (Builder $readable) => $readable
            ->whereIn('documents.folder_id', Folder::query()->accessibleTo($user)->select('id'))
            ->orWhereIn('documents.id', DocumentShare::query()->withoutGlobalScopes()
                ->where('user_id', $user->id)->where('company_id', $user->company_id)->select('document_id')));
    }

    /**
     * @return HasMany<DocumentShare, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(DocumentShare::class);
    }

    /**
     * Documents du périmètre de validation d'un compte (décision du 30/11/2026) : toute la compagnie
     * pour une portée « cabinet » (Directeur, Administrateur de compagnie), les clients de son
     * département pour une portée « département » (Responsable de département), rien sinon.
     * Les dossiers restreints (Direction, RH) restent filtrés par la visibilité.
     *
     * @param  Builder<Document>  $query
     */
    public function scopeValidatableBy(Builder $query, User $user): void
    {
        if ($user->isPlatformAccount() || ! $user->checkPermissionTo(PermissionName::DocumentsValidate->value)) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->visibleTo($user);
        $companyWide = $user->hasCompanyWideScope();

        // Documents dont le département est celui du compte (Responsable de département).
        $department = $user->hasDepartmentScope() && $user->department_id !== null
            ? fn (Builder $scope) => $scope
                // Cabinet : clients suivis par le département.
                ->where(fn (Builder $clients) => $clients->where('documents.space', 'client')
                    ->whereIn('documents.client_id', DB::table('client_department')->where('department_id', $user->department_id)->select('client_id')))
                // Entreprise (02/12/2026) : documents des dossiers du service.
                ->orWhere(fn (Builder $service) => $service->where('documents.space', 'cabinet')
                    ->whereIn('documents.folder_id', DB::table('folders')->where('department_id', $user->department_id)->select('id')))
            : null;

        // Circuits (07/12/2026, série 2, point 4) : le valideur dépend de l'étape en cours. Même règle
        // que DocumentValidationService::matchesStep.
        $query->where(function (Builder $step) use ($user, $companyWide, $department) {
            $step->where(fn (Builder $perimeter) => $perimeter
                ->where(fn (Builder $type) => $type->whereNull('documents.validation_step_type')
                    ->orWhere('documents.validation_step_type', ValidationCircuitStep::PERIMETER))
                ->when(! $companyWide, fn (Builder $q) => $department !== null ? $q->where($department) : $q->whereRaw('1 = 0')))
                ->orWhere(fn (Builder $role) => $role->where('documents.validation_step_type', ValidationCircuitStep::ROLE)
                    ->whereIn('documents.validation_step_role', $user->getRoleNames()->all()))
                ->when($companyWide, fn (Builder $q) => $q->orWhere('documents.validation_step_type', ValidationCircuitStep::DIRECTION))
                // Valideurs choisis au dépôt (09/12/2026) : seuls les comptes désignés.
                ->orWhere(fn (Builder $designated) => $designated->where('documents.validation_step_type', ValidationCircuitStep::DESIGNATED)
                    ->whereJsonContains('documents.designated_validators', (int) $user->id))
                ->when($department !== null, fn (Builder $q) => $q->orWhere(fn (Builder $manager) => $manager
                    ->where('documents.validation_step_type', ValidationCircuitStep::DEPARTMENT_MANAGER)->where($department)));
        });
    }

    /**
     * @return array{id: int, name: string, folder_id: int}
     */
    public function auditReference(): array
    {
        return ['id' => $this->id, 'name' => $this->stored_name, 'folder_id' => $this->folder_id];
    }
}
