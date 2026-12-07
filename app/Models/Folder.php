<?php

namespace App\Models;

use App\Enums\FolderKind;
use App\Models\Concerns\BelongsToCompany;
use App\Services\Organisation\PerimeterService;
use App\Support\DocumentTree;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dossier de l'Explorateur documentaire (décisions X1, X2, X7 du 29/11/2026).
 *
 * `space` : client ou cabinet. `level` : niveau sous le dossier client (qui vaut 0) ou dans
 * l'Espace Cabinet (rubrique = 1). `model_key` : clé du modèle (null pour un dossier ajouté).
 * `permission` : permission requise pour un dossier à accès restreint (héritée par le contenu).
 */
#[Fillable([
    'parent_id', 'client_id', 'department_id', 'company_id', 'space', 'name', 'code', 'path', 'depth', 'level', 'kind',
    'model_key', 'client_visible', 'permission', 'access_level', 'position',
    'is_restricted', 'is_read_only', 'is_system', 'created_by',
])]
class Folder extends Model
{
    use BelongsToCompany;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'depth' => 'integer',
            'level' => 'integer',
            'position' => 'integer',
            'kind' => FolderKind::class,
            'client_visible' => 'boolean',
            'is_restricted' => 'boolean',
            'is_read_only' => 'boolean',
            'is_system' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Folder, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Folder, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('position')->orderBy('name');
    }

    /**
     * @return HasMany<Document, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Service propriétaire du dossier (espace interne d'une entreprise).
     *
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isCabinet(): bool
    {
        return $this->space === 'cabinet';
    }

    /**
     * Racines figées de l'Espace Clients : dossier client, « À classer », 00_PERMANENT, EX_AAAA.
     */
    public function isFixedRoot(): bool
    {
        return in_array($this->kind, [FolderKind::Client, FolderKind::Inbox, FolderKind::Permanent, FolderKind::Exercise], true);
    }

    public function isRenamable(): bool
    {
        return ! $this->isFixedRoot();
    }

    /**
     * Un document se dépose dans « À classer », dans l'Espace Cabinet ou à partir du niveau 2
     * d'un dossier client (pas directement à la racine ni dans 00_PERMANENT ou EX_AAAA).
     */
    public function acceptsDocuments(): bool
    {
        return $this->kind === FolderKind::Inbox || $this->isCabinet() || $this->level >= 2;
    }

    /**
     * Dossiers visibles par un compte : rubriques du cabinet, dossiers de ses clients visibles,
     * sans les dossiers à accès restreint dont il n'a pas la permission.
     *
     * @param  Builder<Folder>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        // Navigation : les dossiers parents d'un dossier ouvert par un accès nominatif sont visibles.
        self::applyPerimeter($query, $user, true);
    }

    /**
     * Dossiers dont le contenu est accessible (documents, dépôt) : sans les dossiers parents
     * visibles seulement pour la navigation (lot 2.4).
     *
     * @param  Builder<Folder>  $query
     */
    public function scopeAccessibleTo(Builder $query, User $user): void
    {
        self::applyPerimeter($query, $user, false);
    }

    /**
     * @param  Builder<Folder>  $query
     */
    private static function applyPerimeter(Builder $query, User $user, bool $navigation): void
    {
        $granted = $user->getAllPermissions()->pluck('name')->all();
        $folders = PerimeterService::grantedFolders($user);

        $query->where(function (Builder $query) use ($user, $folders, $navigation, $granted) {
            // Espace interne. Entreprise (02/12/2026) : le dossier d'un service n'est visible que par
            // ce service et par les comptes qui voient toute l'organisation (accès nominatifs à part).
            $query->where(fn (Builder $internal) => $internal->where('folders.space', 'cabinet')
                ->where(fn (Builder $service) => $service->whereNull('folders.department_id')
                    ->when($user->hasCompanyWideScope(), fn (Builder $all) => $all->orWhereNotNull('folders.department_id'))
                    ->when($user->department_id !== null, fn (Builder $own) => $own->orWhere('folders.department_id', $user->department_id)))
                // Confidentialité (07/12/2026, série 2, point 5) : une rubrique « restreinte » n'est
                // visible que par les comptes qui voient toute l'organisation (Administrateur, Direction,
                // Responsable GED) et par les comptes habilités nommément : permission d'espace accordée
                // au compte (Direction, RH, Archives) ou accès « dossier » (plus bas).
                ->when(! $user->hasCompanyWideScope(), fn (Builder $open) => $open->where(
                    fn (Builder $level) => $level->where('folders.access_level', DocumentTree::ACCESS_ALL)
                        ->orWhere(fn (Builder $habilitated) => $habilitated->whereNotNull('folders.permission')->whereIn('folders.permission', $granted)),
                )))
                ->orWhere(fn (Builder $sub) => $sub->where('folders.space', 'client')
                    ->whereIn('folders.client_id', Client::query()->fullyVisibleTo($user)->select('id')));
            PerimeterService::whereWithinFolders($query, $folders, $navigation);
        })->where(fn (Builder $query) => $query->whereNull('folders.permission')->orWhereIn('folders.permission', $granted));
    }

    /**
     * @param  Builder<Folder>  $query
     */
    public function scopeWithinPath(Builder $query, string $path): void
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $path);

        $query->where(fn (Builder $sub) => $sub->where('path', $path)->orWhereRaw("path like ? escape '!'", [$escaped.'/%']));
    }

    /**
     * @return array{id: int, name: string, path: string}
     */
    public function auditReference(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'path' => $this->path];
    }
}
