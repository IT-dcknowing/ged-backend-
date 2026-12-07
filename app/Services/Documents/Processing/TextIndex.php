<?php

namespace App\Services\Documents\Processing;

use App\Models\Document;
use App\Services\Documents\Crypto\DocumentCipher;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Index de recherche dans le contenu (décision T3) : chaque mot normalisé (minuscules, sans accents)
 * est remplacé par une empreinte HMAC propre à la compagnie. La base ne contient aucun mot lisible.
 *
 * Série 2, point 20 : chaque mot donne aussi les empreintes de ses débuts (3 caractères au moins),
 * séparées des mots entiers par leur préfixe « > » (un mot normalisé n'a que des lettres et des
 * chiffres) : « fact » retrouve « facture » sans qu'aucun mot ni début de mot ne soit lisible.
 */
class TextIndex
{
    /** Longueur minimale d'un début de mot recherché dans le contenu. */
    public const PREFIX_MIN = 3;

    /** Au-delà, seul le début du mot (20 caractères) est comparé. */
    public const PREFIX_MAX = 20;

    public function __construct(private readonly DocumentCipher $cipher) {}

    /**
     * Mots distincts d'un texte, normalisés (2 caractères au moins).
     *
     * @return list<string>
     */
    public static function words(string $text, ?int $limit = null): array
    {
        $normalized = mb_strtolower(Str::ascii($text));
        $words = preg_split('/[^a-z0-9]+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $unique = [];

        foreach ($words as $word) {
            if (strlen($word) >= 2 && strlen($word) <= 60) {
                $unique[$word] = true;

                if ($limit !== null && count($unique) >= $limit) {
                    break;
                }
            }
        }

        return array_keys($unique);
    }

    /** Remplace l'index d'un document par les mots de sa version courante. */
    public function replace(Document $document, string $text): int
    {
        $companyId = (int) $document->company_id;
        $words = self::words($text, (int) config('processing.max_tokens', 20000));
        $tokens = [];

        foreach ($words as $word) {
            $tokens[$this->cipher->wordToken($word, $companyId)] = true;
        }

        // Débuts de mots (recherche partielle), plafonnés pour qu'un très long texte reste raisonnable.
        $prefixLimit = (int) config('processing.max_prefix_tokens', 60000);
        $prefixes = [];

        foreach ($words as $word) {
            for ($length = self::PREFIX_MIN; $length <= min(strlen($word), self::PREFIX_MAX); $length++) {
                $prefixes[substr($word, 0, $length)] = true;
            }

            if (count($prefixes) >= $prefixLimit) {
                break;
            }
        }

        foreach (array_keys($prefixes) as $prefix) {
            $tokens[$this->prefixToken($prefix, $companyId)] = true;
        }

        $tokens = array_keys($tokens);

        DB::transaction(function () use ($document, $companyId, $tokens) {
            DB::table('document_search_tokens')->where('document_id', $document->id)->delete();

            foreach (array_chunk($tokens, 500) as $chunk) {
                DB::table('document_search_tokens')->insert(array_map(fn (string $t) => [
                    'company_id' => $companyId,
                    'document_id' => $document->id,
                    'token' => $t,
                ], $chunk));
            }
        });

        return count($tokens);
    }

    public function clear(Document $document): void
    {
        DB::table('document_search_tokens')->where('document_id', $document->id)->delete();
    }

    /**
     * Empreinte d'un début de mot (recherche partielle).
     */
    private function prefixToken(string $prefix, int $companyId): string
    {
        return $this->cipher->wordToken('>'.$prefix, $companyId);
    }

    /**
     * Empreintes qui retrouvent un mot recherché : le mot entier, et ses débuts dès 3 caractères
     * (« fact » trouve « facture »). Le mot entier reste comparé pour les documents indexés avant la
     * recherche partielle (commande ged:search-reindex).
     *
     * @return list<string>
     */
    public function tokensFor(string $word, int $companyId): array
    {
        $tokens = [$this->cipher->wordToken($word, $companyId)];

        if (strlen($word) >= self::PREFIX_MIN) {
            $tokens[] = $this->prefixToken(substr($word, 0, self::PREFIX_MAX), $companyId);
        }

        return $tokens;
    }

    /**
     * Sous-requête des documents dont le contenu contient un mot (entier ou son début).
     */
    public function containing(string $word, int $companyId): Builder
    {
        return DB::table('document_search_tokens')->select('document_id')
            ->where('company_id', $companyId)->whereIn('token', $this->tokensFor($word, $companyId));
    }

    /**
     * Sous-requête des documents dont le contenu contient TOUS les mots de $query (null : aucun mot
     * exploitable). À combiner avec la visibilité du compte, jamais utilisée seule.
     */
    public function matchingIds(string $query, int $companyId): ?Builder
    {
        $words = array_slice(self::words($query), 0, 8);

        if ($words === []) {
            return null;
        }

        $matching = $this->containing(array_shift($words), $companyId)->distinct();

        foreach ($words as $word) {
            $matching->whereIn('document_id', $this->containing($word, $companyId));
        }

        return $matching;
    }

    /**
     * Mots trouvés dans le contenu de chaque document d'une liste (pour expliquer un résultat).
     *
     * @param  list<string>  $words
     * @param  list<int>  $documentIds
     * @return array<int, list<string>> identifiant du document => mots trouvés
     */
    public function wordsFound(array $words, array $documentIds, int $companyId): array
    {
        if ($words === [] || $documentIds === []) {
            return [];
        }

        $byToken = [];

        foreach ($words as $word) {
            foreach ($this->tokensFor($word, $companyId) as $token) {
                $byToken[$token][] = $word;
            }
        }

        $found = [];
        $rows = DB::table('document_search_tokens')->where('company_id', $companyId)
            ->whereIn('document_id', $documentIds)->whereIn('token', array_keys($byToken))->get(['document_id', 'token']);

        foreach ($rows as $row) {
            foreach ($byToken[$row->token] ?? [] as $word) {
                $found[(int) $row->document_id][$word] = true;
            }
        }

        return array_map(fn (array $set) => array_keys($set), $found);
    }
}
