<?php

namespace App\Services\Organisation;

use App\Enums\AuditEvent;
use App\Enums\FolderKind;
use App\Enums\OrganizationType;
use App\Models\Client;
use App\Models\Company;
use App\Models\Department;
use App\Models\Document;
use App\Models\Folder;
use App\Models\Scopes\CompanyScope;
use App\Models\User;
use App\Services\Security\AuditLogger;
use App\Support\DocumentTree;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Arborescence de l'Explorateur documentaire (décisions X1, X2 du 29/11/2026).
 *
 * - Espace Cabinet : 8 rubriques par compagnie (modèle DocumentTree::cabinet()).
 * - Espace Clients : un dossier racine par client, avec « À classer », 00_PERMANENT et un
 *   dossier EX_AAAA par exercice.
 * - Dossiers ajoutés : 4 niveaux sous le dossier client, 3 dans l'Espace Cabinet. Ils héritent
 *   de la visibilité « client » et de la restriction d'accès de leur parent.
 *
 * Les dossiers du modèle sont retrouvés par leur clé (model_key) et non par leur nom : un
 * renommage pour un client ne casse rien. Toutes les requêtes indiquent la compagnie.
 */
class FolderService
{
    public const CABINET_ROOT = 'CABINET';

    private const FORBIDDEN = '/[\\\\\/:*?"<>|]/';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Ancien nom (étape A) : crée l'Espace Cabinet d'une compagnie, ou de toutes.
     */
    public function ensureReferenceTree(?int $companyId = null): void
    {
        $this->ensureCabinetTree($companyId);
    }

    /**
     * Crée ou complète les rubriques de l'Espace Cabinet, de façon idempotente.
     */
    public function ensureCabinetTree(?int $companyId = null): void
    {
        if ($companyId === null) {
            Company::query()->orderBy('id')->pluck('id')->each(fn (int $id) => $this->ensureCabinetTree($id));

            return;
        }

        $type = Company::query()->whereKey($companyId)->first()?->organizationType() ?? OrganizationType::Cabinet;

        foreach (DocumentTree::internal($type) as $position => $node) {
            $this->putModelNode($companyId, 'cabinet', null, null, $node, 'cab', FolderKind::Space, $position);
        }
    }

    /**
     * Dossier d'un service dans la rubrique « Services » d'une entreprise (02/12/2026). Idempotent ;
     * renommé avec le service. Sans effet pour un cabinet.
     */
    public function ensureServiceFolder(Department $department): ?Folder
    {
        $companyId = (int) $department->company_id;
        $company = Company::query()->find($companyId);

        if ($company === null || $company->organizationType() !== OrganizationType::Entreprise) {
            return null;
        }

        $this->ensureCabinetTree($companyId);
        $services = $this->folders($companyId)->where('space', 'cabinet')->where('model_key', 'cab/'.DocumentTree::SERVICES)->whereNull('parent_id')->first();

        if ($services === null) {
            return null;
        }

        $folder = $this->folders($companyId)->where('parent_id', $services->id)->where('department_id', $department->id)->first();
        // Audit de sécurité (09/12/2026) : le nom devient un élément du chemin ; une barre oblique
        // y créerait un faux sous-dossier (« RH/Paie » = dossier « Paie » du service RH).
        $name = self::pathSegment($department->name);

        if ($folder === null) {
            return $this->store([
                'company_id' => $companyId,
                'space' => 'cabinet',
                'parent_id' => $services->id,
                'client_id' => null,
                'department_id' => $department->id,
                'name' => $name,
                'code' => null,
                'path' => $services->path.'/'.$name,
                'depth' => $services->depth + 1,
                'level' => $services->level + 1,
                'kind' => FolderKind::Category,
                'model_key' => null,
                'client_visible' => false,
                'permission' => $services->permission,
                'access_level' => $services->access_level,
                'position' => (int) $department->id,
                'is_system' => true,
            ]);
        }

        if ($folder->name !== $name) {
            DB::transaction(function () use ($folder, $name) {
                $folder->forceFill(['name' => $name])->save();
                $this->rebuildPaths($folder);
            });
        }

        return $folder;
    }

    /**
     * Dossier d'un client : racine, « À classer » et 00_PERMANENT. Idempotent.
     */
    public function createForClient(Client $client): Folder
    {
        $companyId = (int) $client->company_id;

        $root = $this->folders($companyId)->where('client_id', $client->id)->whereNull('parent_id')->first()
            ?? $this->store([
                'company_id' => $companyId,
                'space' => 'client',
                'parent_id' => null,
                'client_id' => $client->id,
                'name' => $this->clientFolderName($client),
                'code' => null,
                'path' => $client->code,
                'depth' => 1,
                'level' => 0,
                'kind' => FolderKind::Client,
                'model_key' => null,
                'client_visible' => true,
                'permission' => null,
                'position' => 0,
                'is_system' => true,
            ]);

        $this->putModelNode($companyId, 'client', $root, $client->id, [
            'key' => DocumentTree::INBOX, 'code' => null, 'name' => DocumentTree::INBOX_NAME,
            'client_visible' => true, 'permission' => null, 'children' => [],
        ], '', FolderKind::Inbox, 0);

        $this->putModelNode($companyId, 'client', $root, $client->id, [
            'key' => DocumentTree::PERMANENT, 'code' => null, 'name' => DocumentTree::PERMANENT_NAME,
            'client_visible' => true, 'permission' => null, 'children' => DocumentTree::permanent(),
        ], '', FolderKind::Permanent, 1);

        return $root;
    }

    /**
     * Dossier EX_AAAA d'un exercice et ses rubriques. Idempotent.
     */
    public function createExerciseFolder(Client $client, int $year, ?int $createdBy = null): Folder
    {
        $root = $this->createForClient($client);
        $companyId = (int) $client->company_id;

        $existing = $this->folders($companyId)->where('parent_id', $root->id)
            ->where('model_key', DocumentTree::EXERCISE)->where('name', DocumentTree::exerciseName($year))->first();

        $folder = $existing ?? $this->store([
            'company_id' => $companyId,
            'space' => 'client',
            'parent_id' => $root->id,
            'client_id' => $client->id,
            'name' => DocumentTree::exerciseName($year),
            'code' => null,
            'path' => $root->path.'/'.DocumentTree::exerciseName($year),
            'depth' => $root->depth + 1,
            'level' => 1,
            'kind' => FolderKind::Exercise,
            'model_key' => DocumentTree::EXERCISE,
            'client_visible' => true,
            'permission' => null,
            // Les exercices récents d'abord, après « À classer » et 00_PERMANENT.
            'position' => 10000 - $year,
            'is_system' => true,
            'created_by' => $createdBy,
        ]);

        foreach (DocumentTree::exercise() as $position => $node) {
            $this->putModelNode($companyId, 'client', $folder, $client->id, $node, DocumentTree::EXERCISE, FolderKind::Category, $position);
        }

        return $folder;
    }

    /**
     * Dossier ajouté par un utilisateur.
     */
    public function create(Folder $parent, string $name, User $actor): Folder
    {
        $name = $this->cleanName($name);

        if ($parent->kind === FolderKind::Inbox) {
            throw ValidationException::withMessages(['parent_id' => '« À classer » ne reçoit pas de sous-dossier.']);
        }

        if ($parent->is_read_only) {
            throw ValidationException::withMessages(['parent_id' => 'Ce dossier est en lecture seule (exercice clôturé).']);
        }

        if ($parent->level >= $this->maxLevel($parent)) {
            throw ValidationException::withMessages([
                'parent_id' => 'La profondeur maximale est atteinte ('.$this->maxLevel($parent).' niveaux).',
            ]);
        }

        $this->ensureUniqueName($parent, $name);

        $folder = $this->store([
            'company_id' => $parent->company_id,
            'space' => $parent->space,
            'parent_id' => $parent->id,
            'client_id' => $parent->client_id,
            'name' => $name,
            'code' => $this->nextCode($parent),
            'path' => $parent->path.'/'.$name,
            'depth' => $parent->depth + 1,
            'level' => $parent->level + 1,
            'kind' => FolderKind::Free,
            'model_key' => null,
            'department_id' => $parent->department_id,
            'client_visible' => $parent->client_visible,
            'permission' => $parent->permission,
            'access_level' => $parent->access_level,
            'position' => 1000,
            'is_system' => false,
            'created_by' => $actor->id,
        ]);

        $this->audit->log(AuditEvent::FolderCreated, true, details: [
            'folder' => $folder->auditReference(),
            'parent' => $parent->auditReference(),
        ], actor: $actor);

        return $folder;
    }

    /**
     * Nouvelle rubrique de premier niveau dans l'Espace Cabinet (décisions D1 à D3 du 01/12/2026) :
     * visible par toute la compagnie, numérotée après les rubriques existantes ; elle reçoit des
     * documents et des sous-dossiers, et se renomme, se déplace ou se supprime (vide) comme tout
     * dossier ajouté. Depuis le 07/12/2026, une rubrique peut être créée « restreinte » par un compte
     * qui voit toute l'organisation (sinon son auteur ne la verrait plus).
     */
    public function createCabinetRubric(int $companyId, string $name, User $actor, ?string $accessLevel = null): Folder
    {
        $accessLevel = $accessLevel === DocumentTree::ACCESS_RESTRICTED && $actor->hasCompanyWideScope()
            ? DocumentTree::ACCESS_RESTRICTED
            : DocumentTree::ACCESS_ALL;
        $name = $this->cleanName($name);
        $roots = $this->folders($companyId)->where('space', 'cabinet')->whereNull('parent_id')->get(['name', 'code', 'position']);

        if ($roots->contains(fn (Folder $root) => mb_strtolower($root->name) === mb_strtolower($name))) {
            throw ValidationException::withMessages(['name' => 'Une rubrique de l\'Espace Cabinet porte déjà ce nom.']);
        }

        $folder = $this->store([
            'company_id' => $companyId,
            'space' => 'cabinet',
            'parent_id' => null,
            'client_id' => null,
            'name' => $name,
            'code' => str_pad((string) (((int) $roots->map(fn (Folder $r) => (int) $r->code)->max()) + 1), 2, '0', STR_PAD_LEFT),
            'path' => self::CABINET_ROOT.'/'.$name,
            'depth' => 1,
            'level' => 1,
            'kind' => FolderKind::Free,
            'model_key' => null,
            'client_visible' => false,
            // Décision D3 : aucune permission d'espace ; niveau d'accès choisi (07/12/2026).
            'permission' => null,
            'access_level' => $accessLevel,
            'position' => ((int) $roots->max('position')) + 1,
            'is_system' => false,
            'created_by' => $actor->id,
        ]);

        $this->audit->log(AuditEvent::FolderCreated, true, details: [
            'folder' => $folder->auditReference(),
            'parent' => null,
            'space' => 'cabinet',
        ], actor: $actor);

        return $folder;
    }

    /**
     * Confidentialité d'une rubrique de l'espace interne (07/12/2026, série 2, point 5) : « tous » (tous
     * les membres) ou « restreint » (Direction, Administrateur, Responsable GED et comptes habilités).
     * Appliquée à toute la rubrique. « Services » et « Partagés avec tous » restent ouvertes : la
     * première est déjà découpée par service, la seconde est faite pour être partagée.
     */
    public function setAccessLevel(Folder $rubric, string $level, User $actor): Folder
    {
        if ($rubric->space !== 'cabinet' || $rubric->parent_id !== null) {
            throw ValidationException::withMessages(['access_level' => "Le niveau d'accès se règle sur une rubrique de l'espace interne."]);
        }

        if (! in_array($level, [DocumentTree::ACCESS_ALL, DocumentTree::ACCESS_RESTRICTED], true)) {
            throw ValidationException::withMessages(['access_level' => "Niveau d'accès inconnu."]);
        }

        if (in_array($rubric->model_key, ['cab/'.DocumentTree::SERVICES, 'cab/'.DocumentTree::SHARED], true)) {
            throw ValidationException::withMessages(['access_level' => 'Cette rubrique reste ouverte à tous les membres.']);
        }

        $before = $rubric->access_level;

        if ($before !== $level) {
            $this->folders((int) $rubric->company_id)->where('space', 'cabinet')->withinPath($rubric->path)->update(['access_level' => $level]);

            $this->audit->log(AuditEvent::FolderAccessChanged, true, details: [
                'folder' => $rubric->auditReference(),
                'before' => $before,
                'after' => $level,
            ], actor: $actor);
        }

        return $rubric->fresh();
    }

    /**
     * Renomme un dossier du modèle (pour ce client seulement) ou un dossier ajouté.
     */
    public function rename(Folder $folder, string $name, User $actor): Folder
    {
        if (! $folder->isRenamable()) {
            throw ValidationException::withMessages(['name' => 'Ce dossier ne se renomme pas.']);
        }

        $name = $this->cleanName($name);
        $before = $folder->name;

        if ($name === $before) {
            return $folder;
        }

        if ($folder->parent_id !== null) {
            $this->ensureUniqueName($folder->parent, $name, $folder->id);
        } elseif ($this->folders((int) $folder->company_id)->where('space', $folder->space)->whereNull('parent_id')
            ->where('id', '!=', $folder->id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['name' => 'Un dossier porte déjà ce nom ici.']);
        }

        DB::transaction(function () use ($folder, $name) {
            $folder->forceFill(['name' => $name])->save();
            $this->rebuildPaths($folder);
        });

        $this->audit->log(AuditEvent::FolderRenamed, true, details: [
            'folder' => $folder->auditReference(),
            'before' => $before,
            'after' => $name,
        ], actor: $actor);

        return $folder->fresh();
    }

    /**
     * Déplace un dossier ajouté, avec ses sous-dossiers et ses documents.
     */
    public function move(Folder $folder, Folder $destination, User $actor, bool $confirmShare = false): Folder
    {
        if ($folder->kind !== FolderKind::Free) {
            throw ValidationException::withMessages(['folder' => 'Seul un dossier ajouté se déplace.']);
        }

        if ($destination->space !== $folder->space || $destination->client_id !== $folder->client_id) {
            throw ValidationException::withMessages(['destination_id' => 'Le dossier reste dans le même espace.']);
        }

        if ($destination->id === $folder->id || $this->isDescendant($destination, $folder)) {
            throw ValidationException::withMessages(['destination_id' => 'Un dossier ne se déplace pas dans lui-même.']);
        }

        if ($destination->kind === FolderKind::Inbox || $destination->is_read_only) {
            throw ValidationException::withMessages(['destination_id' => 'Ce dossier ne peut pas recevoir de sous-dossier.']);
        }

        // Audit de sécurité (09/12/2026) : la destination doit être ouverte en écriture au compte
        // (pas seulement visible), sinon un accès en consultation suffisait à y faire entrer un dossier.
        if (! Gate::forUser($actor)->allows('create', [Folder::class, $destination])) {
            throw ValidationException::withMessages(['destination_id' => 'Votre accès au dossier de destination ne permet pas d\'y ajouter un dossier.']);
        }

        if ($destination->id === $folder->parent_id) {
            throw ValidationException::withMessages(['destination_id' => 'Le dossier est déjà à cet emplacement.']);
        }

        if ($destination->level + 1 + $this->height($folder) > $this->maxLevel($destination)) {
            throw ValidationException::withMessages(['destination_id' => 'La profondeur maximale serait dépassée.']);
        }

        $this->ensureUniqueName($destination, $folder->name);
        // Partage involontaire (07/12/2026) : un dossier confidentiel ne devient visible par tous
        // qu'après confirmation.
        PerimeterService::ensureSharingConfirmed($folder, $destination, $confirmShare);
        $from = $folder->parent?->auditReference();

        DB::transaction(function () use ($folder, $destination) {
            $folder->forceFill([
                'parent_id' => $destination->id,
                'code' => $this->nextCode($destination),
            ])->save();
            $this->rebuildPaths($folder->fresh(), $destination);
        });

        $folder = $folder->fresh();
        $this->audit->log(AuditEvent::FolderMoved, true, details: [
            'folder' => $folder->auditReference(),
            'from' => $from,
            'to' => $destination->auditReference(),
        ], actor: $actor);

        return $folder;
    }

    /**
     * Copie d'un dossier ajouté et de ses sous-dossiers visibles par le compte (copier-coller,
     * 08/12/2026), sans les documents : l'appelant les copie ensuite dans les nouveaux dossiers.
     * Mêmes règles qu'un déplacement (même espace, ni dans lui-même, profondeur) ; les copies
     * prennent la visibilité et la confidentialité du dossier de destination, comme un dossier
     * créé à cet endroit. Un nom déjà pris devient « Nom - Copie », « Nom - Copie (2) »...
     *
     * @param  array<int, true>  $visible  dossiers visibles par le compte (id => true)
     * @return array<int, Folder> dossier d'origine (id) => copie
     */
    public function copy(Folder $folder, Folder $destination, User $actor, array $visible): array
    {
        if ($folder->kind !== FolderKind::Free) {
            throw ValidationException::withMessages(['folder' => 'Seul un dossier ajouté se copie.']);
        }

        if ($destination->space !== $folder->space || $destination->client_id !== $folder->client_id) {
            throw ValidationException::withMessages(['destination_id' => 'La copie reste dans le même dossier client ou dans l\'Espace Cabinet.']);
        }

        if ($destination->id === $folder->id || $this->isDescendant($destination, $folder)) {
            throw ValidationException::withMessages(['destination_id' => 'Un dossier ne se copie pas dans lui-même.']);
        }

        if ($destination->kind === FolderKind::Inbox || $destination->is_read_only) {
            throw ValidationException::withMessages(['destination_id' => 'Ce dossier ne peut pas recevoir de sous-dossier.']);
        }

        // Audit de sécurité (09/12/2026) : la destination doit être ouverte en écriture au compte
        // (pas seulement visible), sinon un accès en consultation suffisait à y faire entrer un dossier.
        if (! Gate::forUser($actor)->allows('create', [Folder::class, $destination])) {
            throw ValidationException::withMessages(['destination_id' => 'Votre accès au dossier de destination ne permet pas d\'y ajouter un dossier.']);
        }

        if ($destination->level + 1 + $this->height($folder) > $this->maxLevel($destination)) {
            throw ValidationException::withMessages(['destination_id' => 'La profondeur maximale serait dépassée.']);
        }

        $map = [];
        $root = $this->copyNode($folder, $destination, $this->copyName($destination, $folder->name), $actor, $visible, $map);

        $this->audit->log(AuditEvent::FolderCopied, true, details: [
            'folder' => $root->auditReference(),
            'source' => $folder->auditReference(),
            'to' => $destination->auditReference(),
            'folders' => count($map),
        ], actor: $actor);

        return $map;
    }

    /**
     * @param  array<int, true>  $visible
     * @param  array<int, Folder>  $map
     */
    private function copyNode(Folder $source, Folder $parent, string $name, User $actor, array $visible, array &$map): Folder
    {
        $copy = $this->store([
            'company_id' => $parent->company_id,
            'space' => $parent->space,
            'parent_id' => $parent->id,
            'client_id' => $parent->client_id,
            'name' => $name,
            'code' => $this->nextCode($parent),
            'path' => $parent->path.'/'.$name,
            'depth' => $parent->depth + 1,
            'level' => $parent->level + 1,
            'kind' => FolderKind::Free,
            'model_key' => null,
            'department_id' => $parent->department_id,
            'client_visible' => $parent->client_visible,
            'permission' => $parent->permission,
            'access_level' => $parent->access_level,
            'position' => $source->position ?? 1000,
            'is_system' => false,
            'created_by' => $actor->id,
        ]);
        $map[$source->id] = $copy;

        $children = $this->folders((int) $source->company_id)->where('parent_id', $source->id)->orderBy('id')->get();

        foreach ($children as $child) {
            if (isset($visible[$child->id])) {
                $this->copyNode($child, $copy, $child->name, $actor, $visible, $map);
            }
        }

        return $copy;
    }

    /** Nom libre dans le dossier de destination, à la manière de l'explorateur de Windows. */
    private function copyName(Folder $parent, string $name): string
    {
        $taken = $this->folders((int) $parent->company_id)->where('parent_id', $parent->id)->pluck('name')
            ->map(fn ($value) => mb_strtolower((string) $value))->flip();

        if (! $taken->has(mb_strtolower($name))) {
            return $name;
        }

        for ($i = 1; ; $i++) {
            $suffix = $i === 1 ? ' - Copie' : ' - Copie ('.$i.')';
            $candidate = mb_substr($name, 0, 120 - mb_strlen($suffix)).$suffix;

            if (! $taken->has(mb_strtolower($candidate))) {
                return $candidate;
            }
        }
    }

    /**
     * Supprime un dossier ajouté vide (ni sous-dossier ni document).
     */
    public function delete(Folder $folder, User $actor): void
    {
        if ($folder->kind !== FolderKind::Free) {
            throw ValidationException::withMessages(['folder' => 'Seul un dossier ajouté se supprime.']);
        }

        if ($this->folders((int) $folder->company_id)->where('parent_id', $folder->id)->exists()
            || Document::withoutGlobalScopes()->where('folder_id', $folder->id)->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['folder' => 'Videz le dossier avant de le supprimer.']);
        }

        // Les documents à la corbeille gardent leur dossier d'origine pour pouvoir être restaurés.
        if (Document::withoutGlobalScopes()->where('folder_id', $folder->id)->exists()) {
            throw ValidationException::withMessages(['folder' => 'Ce dossier contient des documents dans la corbeille : restaurez-les ou laissez le dossier en place.']);
        }

        $reference = $folder->auditReference();
        $folder->delete();

        $this->audit->log(AuditEvent::FolderDeleted, true, details: ['folder' => $reference], actor: $actor);
    }

    /**
     * Nom utilisable comme élément de chemin : ni barre oblique, ni barre inverse, ni caractère
     * de contrôle (même règle que la création d'un dossier).
     */
    public static function pathSegment(string $name): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', str_replace(['/', '\\'], '-', $name)));

        return $clean === '' ? '-' : $clean;
    }

    public function clientFolderName(Client $client): string
    {
        return Str::limit($client->code.' '.$client->name, 150, '');
    }

    public function maxLevel(Folder $folder): int
    {
        return $folder->space === 'cabinet' ? DocumentTree::CABINET_MAX_LEVEL : DocumentTree::CLIENT_MAX_LEVEL;
    }

    /**
     * Dossiers d'une compagnie, sans dépendre du compte connecté.
     *
     * @return Builder<Folder>
     */
    private function folders(int $companyId): Builder
    {
        return Folder::withoutGlobalScope(CompanyScope::class)->where('company_id', $companyId);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function store(array $attributes): Folder
    {
        return Folder::withoutGlobalScope(CompanyScope::class)->create($attributes + [
            'is_restricted' => ($attributes['permission'] ?? null) !== null,
            'is_read_only' => false,
            'created_by' => null,
        ]);
    }

    /**
     * Crée (ou retrouve par sa clé) un nœud du modèle et ses enfants.
     *
     * @param  array<string, mixed>  $node
     */
    private function putModelNode(int $companyId, string $space, ?Folder $parent, ?int $clientId, array $node, string $prefix, FolderKind $kind, int $position): Folder
    {
        $key = $prefix === '' ? $node['key'] : $prefix.'/'.$node['key'];

        $existing = $this->folders($companyId)->where('space', $space)
            ->where('model_key', $key)
            ->where('parent_id', $parent?->id)
            ->where('client_id', $clientId)
            ->first();

        // La restriction d'un parent s'applique à tout son contenu.
        $permission = $node['permission'] ?? $parent?->permission;
        // Confidentialité (07/12/2026) : niveau de la rubrique, hérité par son contenu.
        $accessLevel = $space !== 'cabinet' ? null : ($parent?->access_level ?? DocumentTree::defaultAccessLevel($node['key']));
        $path = $parent ? $parent->path.'/'.$node['name'] : self::CABINET_ROOT.'/'.$node['name'];

        $folder = $existing ?? $this->store([
            'company_id' => $companyId,
            'space' => $space,
            'parent_id' => $parent?->id,
            'client_id' => $clientId,
            'name' => $node['name'],
            'code' => $node['code'],
            'path' => $path,
            'depth' => $parent ? $parent->depth + 1 : 1,
            'level' => $parent ? $parent->level + 1 : 1,
            'kind' => $kind,
            'model_key' => $key,
            'client_visible' => (bool) $node['client_visible'] && ($parent === null || $parent->client_visible),
            'permission' => $permission,
            'access_level' => $accessLevel,
            'position' => $position,
            'is_system' => true,
        ]);

        foreach ($node['children'] as $index => $child) {
            $this->putModelNode($companyId, $space, $folder, $clientId, $child, $key, FolderKind::Category, $index);
        }

        return $folder;
    }

    private function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/', ' ', $name));

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Indiquez un nom.']);
        }

        if (mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => 'Le nom contient 120 caractères au plus.']);
        }

        if (preg_match(self::FORBIDDEN, $name)) {
            throw ValidationException::withMessages(['name' => 'Caractères interdits : \\ / : * ? " < > |']);
        }

        return $name;
    }

    private function ensureUniqueName(Folder $parent, string $name, ?int $except = null): void
    {
        $taken = $this->folders((int) $parent->company_id)->where('parent_id', $parent->id)
            ->when($except, fn ($q) => $q->where('id', '!=', $except))
            ->get(['name'])
            ->contains(fn (Folder $sibling) => mb_strtolower($sibling->name) === mb_strtolower($name));

        if ($taken) {
            throw ValidationException::withMessages(['name' => 'Un dossier porte déjà ce nom ici.']);
        }
    }

    private function nextCode(Folder $parent): string
    {
        $max = $this->folders((int) $parent->company_id)->where('parent_id', $parent->id)->pluck('code')
            ->map(fn ($code) => (int) $code)->max() ?? 0;

        return str_pad((string) ($max + 1), 2, '0', STR_PAD_LEFT);
    }

    private function height(Folder $folder): int
    {
        $children = $this->folders((int) $folder->company_id)->where('parent_id', $folder->id)->get();

        return $children->isEmpty() ? 0 : 1 + $children->map(fn (Folder $child) => $this->height($child))->max();
    }

    private function isDescendant(Folder $candidate, Folder $ancestor): bool
    {
        for ($current = $candidate->parent; $current !== null; $current = $current->parent) {
            if ($current->id === $ancestor->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recalcule chemin, profondeur et niveau d'un dossier et de ses descendants ; après un
     * déplacement, la visibilité et la restriction deviennent celles du nouveau parent.
     */
    private function rebuildPaths(Folder $folder, ?Folder $newParent = null): void
    {
        $parent = $folder->parent_id ? ($newParent ?? $folder->parent) : null;
        $attributes = [
            'path' => $parent ? $parent->path.'/'.$folder->name
                : ($folder->space === 'cabinet' ? self::CABINET_ROOT.'/'.$folder->name : $folder->path),
            'depth' => $parent ? $parent->depth + 1 : 1,
            'level' => $parent ? $parent->level + 1 : $folder->level,
        ];

        if ($newParent !== null) {
            $attributes['client_visible'] = $newParent->client_visible;
            $attributes['permission'] = $newParent->permission;
            $attributes['is_restricted'] = $newParent->permission !== null;
            // Confidentialité et service suivent le nouvel emplacement (07/12/2026).
            $attributes['access_level'] = $newParent->access_level;
            $attributes['department_id'] = $newParent->department_id;
        }

        $folder->forceFill($attributes)->save();

        foreach ($this->folders((int) $folder->company_id)->where('parent_id', $folder->id)->get() as $child) {
            $this->rebuildPaths($child, $newParent !== null ? $folder : null);
        }
    }
}
