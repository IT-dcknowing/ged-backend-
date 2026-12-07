<?php

namespace App\Services\Documents\Search;

use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Folder;
use App\Models\User;
use App\Services\Documents\Crypto\DocumentCipher;
use App\Services\Documents\Processing\TextExtractor;
use App\Services\Documents\Processing\TextIndex;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Moteur de recherche documentaire (série 2, point 20).
 *
 * Chaque mot saisi doit se retrouver dans au moins une information du document : nom calculé,
 * libellé, tiers, type ou catégorie, format, nom d'origine, dossier ou dossier parent (chemin),
 * client, service, mois ou année (date du document ou du dépôt), ou contenu du fichier (index de
 * mots chiffrés, mots entiers ou débuts de mots). « facture fournisseur janvier » trouve ainsi une
 * facture fournisseur de janvier, quel que soit l'endroit où chaque mot apparaît.
 *
 * Métadonnées : la base les compare sans casse ni accents (collation utf8mb4_unicode_ci).
 * Contenu : aucun mot lisible en base, seulement des empreintes (TextIndex).
 * Visibilité : la requête reçue est déjà limitée au compte (visibleTo, readableBy) ; les dossiers
 * comparés par leur nom sont en plus limités à ceux du compte, pour qu'un document partagé ne
 * révèle pas le nom d'un dossier confidentiel.
 */
class DocumentSearch
{
    /** Nombre maximal de mots exploités par recherche. */
    public const MAX_TERMS = 8;

    /** Mois en toutes lettres et abrégés, sans accents (mots normalisés). */
    public const MONTHS = [
        'janvier' => 1, 'janv' => 1, 'fevrier' => 2, 'fevr' => 2, 'fev' => 2, 'mars' => 3, 'avril' => 4, 'avr' => 4,
        'mai' => 5, 'juin' => 6, 'juillet' => 7, 'juil' => 7, 'aout' => 8, 'septembre' => 9, 'sept' => 9,
        'octobre' => 10, 'oct' => 10, 'novembre' => 11, 'nov' => 11, 'decembre' => 12, 'dec' => 12,
    ];

    /** Taille de l'extrait montré autour du mot trouvé (caractères). */
    private const EXCERPT_BEFORE = 70;

    private const EXCERPT_AFTER = 150;

    /** Partie du texte parcourue pour construire un extrait. */
    private const EXCERPT_SCAN = 300000;

    public function __construct(
        private readonly TextIndex $index,
        private readonly DocumentCipher $cipher,
    ) {}

    /**
     * Mots exploitables d'une recherche (minuscules, sans accents, 2 caractères au moins).
     *
     * @return list<string>
     */
    public static function terms(?string $query): array
    {
        return array_slice(TextIndex::words((string) $query), 0, self::MAX_TERMS);
    }

    /**
     * Restreint la requête aux documents qui contiennent TOUS les mots. Renvoie false si la recherche
     * ne contient aucun mot exploitable (la requête n'est alors pas modifiée).
     *
     * @param  Builder<Document>  $documents
     */
    public function apply(Builder $documents, ?string $query, User $user): bool
    {
        $terms = self::terms($query);

        if ($terms === []) {
            return false;
        }

        $companyId = (int) $user->company_id;

        foreach ($terms as $term) {
            $documents->where(fn (Builder $any) => $this->matchTerm($any, $term, $companyId, $user));
        }

        return true;
    }

    /**
     * Les résultats dont le nom ou le libellé contient le premier mot viennent d'abord.
     *
     * @param  Builder<Document>  $documents
     */
    public function orderByRelevance(Builder $documents, ?string $query): void
    {
        $terms = self::terms($query);

        if ($terms !== []) {
            $like = '%'.$terms[0].'%';
            $documents->orderByRaw('case when documents.stored_name like ? or documents.label like ? then 0 else 1 end', [$like, $like]);
        }
    }

    /**
     * @param  Builder<Document>  $any
     */
    private function matchTerm(Builder $any, string $term, int $companyId, User $user): void
    {
        // Un mot normalisé ne contient que des lettres et des chiffres : rien à échapper.
        $like = '%'.$term.'%';

        $any->where('documents.stored_name', 'like', $like)
            ->orWhere('documents.label', 'like', $like)
            ->orWhere('documents.tiers', 'like', $like)
            // Type de document, ou sa catégorie (Achats, Paie, Juridique…).
            ->orWhereIn('documents.document_type_id', DocumentType::query()->withoutGlobalScopes()->where('company_id', $companyId)
                ->where(fn (Builder $type) => $type->where('name', 'like', $like)->orWhere('code', 'like', $like)
                    ->orWhereIn('document_category_id', DB::table('document_categories')->where('company_id', $companyId)->where('name', 'like', $like)->select('id')))
                ->select('id'))
            // Format (extension) et nom d'origine du fichier courant.
            ->orWhereIn('documents.current_version_id', DB::table('document_versions')->where('company_id', $companyId)
                ->where(fn ($version) => $version->where('extension', 'like', $like)->orWhere('original_name', 'like', $like))
                ->select('id'))
            // Dossier ou dossier parent (le chemin contient le nom de chaque dossier parent), service
            // du dossier : seulement parmi les dossiers du compte.
            ->orWhereIn('documents.folder_id', Folder::query()->accessibleTo($user)
                ->where(fn (Builder $folder) => $folder->where('folders.path', 'like', $like)->orWhere('folders.name', 'like', $like)->orWhere('folders.code', 'like', $like)
                    ->orWhereIn('folders.department_id', DB::table('departments')->where('company_id', $companyId)->where('name', 'like', $like)->select('id')))
                ->select('folders.id'))
            // Client (nom, code) ou service qui suit le client.
            ->orWhereIn('documents.client_id', Client::query()->withoutGlobalScopes()->where('company_id', $companyId)
                ->where(fn (Builder $client) => $client->where('name', 'like', $like)->orWhere('code', 'like', $like)
                    ->orWhereIn('id', DB::table('client_department')->join('departments', 'departments.id', '=', 'client_department.department_id')
                        ->where('departments.company_id', $companyId)->where('departments.name', 'like', $like)->select('client_department.client_id')))
                ->select('id'))
            // Contenu du fichier : mot entier ou début de mot, par empreintes.
            ->orWhereIn('documents.id', $this->index->containing($term, $companyId));

        // Mois (« janvier ») ou année (« 2026 ») : date du document ou date du dépôt.
        if (isset(self::MONTHS[$term])) {
            $month = self::MONTHS[$term];
            $any->orWhereMonth('documents.document_date', $month)->orWhereMonth('documents.created_at', $month);
        } elseif (preg_match('/^(19|20)\d{2}$/', $term) === 1) {
            $any->orWhereYear('documents.document_date', (int) $term)->orWhereYear('documents.created_at', (int) $term);
        }
    }

    /**
     * Informations où les mots ont été trouvés, pour chaque document d'une page de résultats.
     * Les relations type.category, client.departments, folder.department et currentVersion
     * doivent être chargées.
     *
     * @param  iterable<Document>  $documents
     * @param  array<int, true>  $perimeter  dossiers accessibles au compte
     * @return array<int, list<string>> identifiant du document => informations
     */
    public function explain(iterable $documents, ?string $query, int $companyId, array $perimeter): array
    {
        $terms = self::terms($query);
        $list = is_array($documents) ? $documents : iterator_to_array($documents, false);

        if ($terms === [] || $list === []) {
            return [];
        }

        $inContent = $this->index->wordsFound($terms, array_map(fn (Document $d) => (int) $d->id, $list), $companyId);
        $explained = [];

        foreach ($list as $document) {
            $inFolder = isset($perimeter[(int) $document->folder_id]);
            $fields = [
                'Nom' => [$document->stored_name],
                'Libellé' => [$document->label],
                'Tiers' => [$document->tiers],
                'Type' => [$document->type?->name, $document->type?->code, $document->type?->category?->name],
                'Format' => [$document->currentVersion?->extension, $document->currentVersion?->original_name],
                'Dossier' => $inFolder ? [$document->folder?->path, $document->folder?->name, $document->folder?->code] : [],
                'Client' => [$document->client?->name, $document->client?->code],
                'Service' => array_merge(
                    $inFolder ? [$document->folder?->department?->name] : [],
                    $document->client ? $document->client->departments->pluck('name')->all() : [],
                ),
            ];
            $found = [];

            foreach ($terms as $term) {
                foreach ($fields as $label => $values) {
                    foreach ($values as $value) {
                        if ($value !== null && str_contains(self::normalize((string) $value), $term)) {
                            $found[$label] = true;
                        }
                    }
                }

                if ($this->matchesDate($document, $term)) {
                    $found['Date'] = true;
                }

                if (in_array($term, $inContent[(int) $document->id] ?? [], true)) {
                    $found['Contenu'] = true;
                }
            }

            $explained[(int) $document->id] = array_keys($found);
        }

        return $explained;
    }

    private function matchesDate(Document $document, string $term): bool
    {
        $dates = array_filter([$document->document_date, $document->created_at]);

        if (isset(self::MONTHS[$term])) {
            return collect($dates)->contains(fn ($date) => (int) $date->month === self::MONTHS[$term]);
        }

        return preg_match('/^(19|20)\d{2}$/', $term) === 1 && collect($dates)->contains(fn ($date) => (int) $date->year === (int) $term);
    }

    /**
     * Court extrait du contenu autour du premier mot trouvé, découpé en morceaux (mot trouvé ou
     * non) pour être affiché sans HTML. Seulement pour un compte autorisé à consulter le document :
     * le texte extrait est déchiffré côté serveur, en mémoire, et jamais envoyé en entier.
     *
     * @return list<array{text: string, hit: bool}>|null
     */
    public function excerpt(Document $document, ?string $query, User $user): ?array
    {
        $terms = self::terms($query);
        $version = $document->currentVersion;

        if ($terms === [] || $version === null || $version->text_status !== TextExtractor::INDEXED
            || $version->extracted_text === null || ! Gate::forUser($user)->allows('view', $document)) {
            return null;
        }

        try {
            $text = $this->cipher->decryptString($version->extracted_text, (int) $document->company_id, 'version:'.$version->id);
        } catch (Throwable $e) {
            Log::warning('Extrait de recherche indisponible.', ['document_id' => $document->id, 'exception' => $e::class]);

            return null;
        }

        $text = mb_substr($text, 0, self::EXCERPT_SCAN);
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        unset($version);

        if (preg_match_all('/[\p{L}\p{N}]+/u', $text, $words, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

        // Mots du texte qui commencent par un mot recherché (comme l'index : début de mot).
        $hits = [];
        $limit = null;

        foreach ($words[0] as [$word, $offset]) {
            // Au-delà de l'extrait du premier mot trouvé, inutile de continuer.
            if ($limit !== null && $offset > $limit) {
                break;
            }

            $normalized = self::normalize($word);

            foreach ($terms as $term) {
                if (str_starts_with($normalized, $term) || (strlen($term) > TextIndex::PREFIX_MAX && $normalized === $term)) {
                    $hits[] = [mb_strlen(substr($text, 0, $offset)), mb_strlen($word)];
                    $limit ??= $offset + self::EXCERPT_AFTER * 4;
                    break;
                }
            }
        }

        if ($hits === []) {
            return null;
        }

        $start = max(0, $hits[0][0] - self::EXCERPT_BEFORE);
        $end = min(mb_strlen($text), $hits[0][0] + self::EXCERPT_AFTER);

        // Couper sur des mots entiers.
        if ($start > 0 && ($space = mb_strpos($text, ' ', $start)) !== false && $space < $hits[0][0]) {
            $start = $space + 1;
        }

        if ($end < mb_strlen($text) && ($space = mb_strrpos(mb_substr($text, 0, $end), ' ')) !== false && $space > $hits[0][0] + $hits[0][1]) {
            $end = $space;
        }

        $parts = [];
        $cursor = $start;

        foreach ($hits as [$at, $length]) {
            if ($at < $start || $at + $length > $end) {
                continue;
            }

            if ($at > $cursor) {
                $parts[] = ['text' => mb_substr($text, $cursor, $at - $cursor), 'hit' => false];
            }

            $parts[] = ['text' => mb_substr($text, $at, $length), 'hit' => true];
            $cursor = $at + $length;
        }

        if ($cursor < $end) {
            $parts[] = ['text' => mb_substr($text, $cursor, $end - $cursor), 'hit' => false];
        }

        if ($start > 0) {
            array_unshift($parts, ['text' => '… ', 'hit' => false]);
        }

        if ($end < mb_strlen($text)) {
            $parts[] = ['text' => ' …', 'hit' => false];
        }

        return $parts;
    }

    public static function normalize(string $value): string
    {
        return mb_strtolower(Str::ascii($value));
    }
}
