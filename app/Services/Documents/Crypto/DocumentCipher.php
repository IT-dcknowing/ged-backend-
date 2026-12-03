<?php

namespace App\Services\Documents\Crypto;

use App\Exceptions\ServerConfigurationException;
use RuntimeException;

/**
 * Chiffrement authentifié des documents (exigence de sécurité du 01/12/2026).
 *
 * Format « GEDENC1 » (fichier sur le disque) :
 *   en-tête (21 octets) : « GEDENC1\0 » (8) | version (1) | taille des blocs (4, gros-boutiste) | préfixe de nonce (8)
 *   puis des blocs : chiffré AES-256-GCM (≤ taille des blocs) | étiquette (16)
 *
 * - Clé du fichier (DEK) : 32 octets aléatoires, jamais stockée en clair ; « emballée » en
 *   AES-256-GCM avec la clé de la compagnie, dérivée par HKDF-SHA256 de la clé maîtresse.
 * - Nonce d'un bloc : préfixe aléatoire du fichier (8) | numéro du bloc (4) : jamais réutilisé.
 * - Données associées d'un bloc : en-tête | numéro | drapeau « dernier bloc » | compagnie | chemin.
 *   Un bloc modifié, réordonné, supprimé, un fichier tronqué, échangé avec un autre document ou
 *   déplacé vers une autre compagnie est refusé : aucun octet n'est rendu pour un bloc invalide.
 * - Traitement en flux : mémoire constante, contenu restitué à l'octet près (tous formats).
 */
class DocumentCipher
{
    public const FORMAT = 'gedenc1-aes256gcm';

    private const MAGIC = "GEDENC1\0";

    private const VERSION = 1;

    private const HEADER_LENGTH = 21;

    private const TAG_LENGTH = 16;

    private const CIPHER = 'aes-256-gcm';

    public function __construct(private readonly KeyProvider $keys) {}

    /**
     * Chiffre un fichier source vers un fichier destination (ouvert en création exclusive).
     *
     * @return array{key_id: string, wrapped_key: string}
     */
    public function encryptFile(string $source, string $destination, int $companyId, string $storagePath): array
    {
        $in = @fopen($source, 'rb');

        if ($in === false) {
            throw new RuntimeException('Chiffrement : fichier source ou destination inaccessible.');
        }

        try {
            return $this->encryptChunks($this->fileChunks($in), $destination, $companyId, $storagePath);
        } finally {
            fclose($in);
        }
    }

    /**
     * Chiffre un flux de morceaux en clair de taille quelconque (restauration d'une version : le
     * contenu déchiffré de l'ancienne version est re-chiffré sans jamais toucher le disque en clair).
     * Les morceaux sont regroupés en blocs de taille fixe ; le dernier bloc est marqué.
     *
     * @param  iterable<string>  $chunks
     * @return array{key_id: string, wrapped_key: string}
     */
    public function encryptChunks(iterable $chunks, string $destination, int $companyId, string $storagePath): array
    {
        $keyId = $this->keys->activeKeyId();
        $chunkSize = $this->chunkSize();
        $header = self::MAGIC.chr(self::VERSION).pack('N', $chunkSize).random_bytes(8);
        $context = $this->context($companyId, $storagePath);
        $out = @fopen($destination, 'xb');

        if ($out === false) {
            throw new ServerConfigurationException(
                'Chiffrement : fichier de destination inaccessible ('.$destination.') : fichier déjà présent, ou dossier absent ou non accessible en écriture.',
                "le dossier de stockage des documents n'est pas accessible en écriture",
            );
        }

        $dek = random_bytes(32);

        try {
            $this->write($out, $header);
            $index = 0;
            $buffer = '';

            foreach ($chunks as $chunk) {
                $buffer .= $chunk;

                // Un bloc n'est écrit que si d'autres octets le suivent : le dernier reste en attente.
                while (strlen($buffer) > $chunkSize) {
                    $this->write($out, $this->seal(substr($buffer, 0, $chunkSize), $dek, $header, $index++, false, $context));
                    $buffer = substr($buffer, $chunkSize);
                }
            }

            $this->write($out, $this->seal($buffer, $dek, $header, $index, true, $context));

            if (! fflush($out)) {
                throw new RuntimeException('Chiffrement : écriture du fichier chiffré incomplète.');
            }

            $wrapped = $this->wrap($dek, $keyId, $companyId);
        } finally {
            fclose($out);
            self::wipe($dek);
        }

        return ['key_id' => $keyId, 'wrapped_key' => $wrapped];
    }

    private function seal(string $plain, string $dek, string $header, int $index, bool $final, string $context): string
    {
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $dek, OPENSSL_RAW_DATA, $this->nonce($header, $index), $tag,
            $this->aad($header, $index, $final, $context), self::TAG_LENGTH);

        if ($cipher === false) {
            throw new RuntimeException('Chiffrement : échec d\'OpenSSL.');
        }

        return $cipher.$tag;
    }

    /**
     * @param  resource  $handle
     * @return \Generator<int, string>
     */
    private function fileChunks($handle): \Generator
    {
        while (($chunk = $this->readFull($handle, $this->chunkSize())) !== '') {
            yield $chunk;
        }
    }

    /**
     * Déchiffre en flux : chaque bloc n'est transmis qu'après vérification de son étiquette.
     *
     * @param  callable(string): void|null  $emit  reçoit les blocs en clair (null : vérification seule)
     * @param  int|null  $maxBlocks  arrêt après ce nombre de blocs (contrôle préalable rapide)
     *
     * @throws DocumentIntegrityException
     */
    public function decryptFile(string $path, string $keyId, string $wrappedKey, int $companyId, string $storagePath, ?callable $emit, ?int $maxBlocks = null): void
    {
        foreach ($this->decryptChunks($path, $keyId, $wrappedKey, $companyId, $storagePath, $maxBlocks) as $plain) {
            if ($emit !== null) {
                $emit($plain);
            }
        }
    }

    /**
     * Même déchiffrement, sous forme de générateur (ZIP en flux, restauration de version) : le
     * consommateur tire les blocs vérifiés un à un. Le fichier est refermé et la clé effacée dès que
     * le générateur est terminé ou abandonné.
     *
     * @return \Generator<int, string>
     *
     * @throws DocumentIntegrityException
     */
    public function decryptChunks(string $path, string $keyId, string $wrappedKey, int $companyId, string $storagePath, ?int $maxBlocks = null): \Generator
    {
        $in = @fopen($path, 'rb');

        if ($in === false) {
            throw new DocumentIntegrityException('Fichier chiffré introuvable.');
        }

        try {
            $header = $this->readFull($in, self::HEADER_LENGTH);

            if (strlen($header) !== self::HEADER_LENGTH || ! str_starts_with($header, self::MAGIC) || ord($header[8]) !== self::VERSION) {
                throw new DocumentIntegrityException('En-tête du fichier chiffré invalide.');
            }

            $chunkSize = unpack('N', substr($header, 9, 4))[1];

            if ($chunkSize < 16 || $chunkSize > 64 * 1024 * 1024) {
                throw new DocumentIntegrityException('Taille de bloc invalide.');
            }

            $dek = $this->unwrap($wrappedKey, $keyId, $companyId);
            $context = $this->context($companyId, $storagePath);
            $blockSize = $chunkSize + self::TAG_LENGTH;
            $index = 0;
            $current = $this->readFull($in, $blockSize);

            try {
                while (true) {
                    if (strlen($current) < self::TAG_LENGTH) {
                        throw new DocumentIntegrityException('Fichier chiffré tronqué.');
                    }

                    $next = $this->readFull($in, $blockSize);
                    $final = $next === '';
                    $plain = openssl_decrypt(substr($current, 0, -self::TAG_LENGTH), self::CIPHER, $dek, OPENSSL_RAW_DATA,
                        $this->nonce($header, $index), substr($current, -self::TAG_LENGTH), $this->aad($header, $index, $final, $context));

                    if ($plain === false) {
                        throw new DocumentIntegrityException('Bloc chiffré altéré, déplacé ou clé incorrecte.');
                    }

                    yield $plain;

                    $index++;

                    if ($final || ($maxBlocks !== null && $index >= $maxBlocks)) {
                        break;
                    }

                    $current = $next;
                }
            } finally {
                self::wipe($dek);
            }
        } finally {
            fclose($in);
        }
    }

    public function activeKeyId(): string
    {
        return $this->keys->activeKeyId();
    }

    /**
     * Ré-emballe une clé de fichier avec la clé maîtresse active (rotation, sans réécrire le fichier).
     *
     * @return array{key_id: string, wrapped_key: string}
     */
    public function rewrap(string $wrappedKey, string $keyId, int $companyId): array
    {
        $dek = $this->unwrap($wrappedKey, $keyId, $companyId);
        $active = $this->keys->activeKeyId();
        $wrapped = $this->wrap($dek, $active, $companyId);
        self::wipe($dek);

        return ['key_id' => $active, 'wrapped_key' => $wrapped];
    }

    /**
     * Empreinte anti-doublon (choix 3) : HMAC-SHA256 avec une clé propre à la compagnie.
     */
    public function contentHmac(string $path, int $companyId): string
    {
        return (string) hash_hmac_file('sha256', $path, $this->indexKey($companyId));
    }

    /**
     * Chiffre un texte court (texte extrait par l'OCR, étape 3, décision T3) avec la clé de la
     * compagnie et la clé maîtresse active. Format : « t1:{key_id}:{base64(nonce|chiffré|étiquette)} ».
     * $context (ex. « version:12 ») est authentifié : un texte recopié ailleurs est refusé.
     */
    public function encryptString(string $plain, int $companyId, string $context): string
    {
        $keyId = $this->keys->activeKeyId();
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $this->companyKey($keyId, $companyId), OPENSSL_RAW_DATA, $nonce, $tag,
            $this->textAad($keyId, $companyId, $context), self::TAG_LENGTH);

        if ($cipher === false) {
            throw new RuntimeException('Chiffrement : échec du chiffrement du texte.');
        }

        return 't1:'.$keyId.':'.base64_encode($nonce.$cipher.$tag);
    }

    /**
     * @throws DocumentIntegrityException
     */
    public function decryptString(string $sealed, int $companyId, string $context): string
    {
        $parts = explode(':', $sealed, 3);
        $raw = count($parts) === 3 && $parts[0] === 't1' ? base64_decode($parts[2], true) : false;

        if ($raw === false || strlen($raw) < 12 + self::TAG_LENGTH) {
            throw new DocumentIntegrityException('Texte chiffré invalide.');
        }

        try {
            $key = $this->companyKey($parts[1], $companyId);
        } catch (RuntimeException $e) {
            throw new DocumentIntegrityException($e->getMessage(), previous: $e);
        }

        $plain = openssl_decrypt(substr($raw, 12, -self::TAG_LENGTH), self::CIPHER, $key, OPENSSL_RAW_DATA, substr($raw, 0, 12),
            substr($raw, -self::TAG_LENGTH), $this->textAad($parts[1], $companyId, $context));

        if ($plain === false) {
            throw new DocumentIntegrityException('Texte chiffré altéré ou clé incorrecte.');
        }

        return $plain;
    }

    /** Identifiant de la clé maîtresse d'un texte chiffré (rotation). */
    public static function textKeyId(string $sealed): ?string
    {
        $parts = explode(':', $sealed, 3);

        return count($parts) === 3 ? $parts[1] : null;
    }

    private function textAad(string $keyId, int $companyId, string $context): string
    {
        return 'ged-text|v1|company:'.$companyId.'|key:'.$keyId.'|'.$context;
    }

    /**
     * Empreinte d'un mot pour l'index de recherche (décision T3) : HMAC avec la clé d'index de la
     * compagnie ; le mot lui-même n'est jamais stocké.
     */
    public function wordToken(string $word, int $companyId): string
    {
        return hash_hmac('sha256', 'word|'.$word, $this->indexKey($companyId));
    }

    /**
     * Empreinte calculée au fil d'un flux (restauration de version, sans fichier en clair).
     */
    public function contentHmacContext(int $companyId): \HashContext
    {
        return hash_init('sha256', HASH_HMAC, $this->indexKey($companyId));
    }

    private function indexKey(int $companyId): string
    {
        return hash_hkdf('sha256', $this->keys->indexKey(), 32, 'ged-document-index|company:'.$companyId);
    }

    private function wrap(string $dek, string $keyId, int $companyId): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($dek, self::CIPHER, $this->companyKey($keyId, $companyId), OPENSSL_RAW_DATA, $nonce, $tag,
            $this->wrapAad($keyId, $companyId), self::TAG_LENGTH);

        if ($cipher === false) {
            throw new RuntimeException('Chiffrement : échec de l\'emballage de la clé.');
        }

        return base64_encode($nonce.$cipher.$tag);
    }

    private function unwrap(string $wrappedKey, string $keyId, int $companyId): string
    {
        $raw = base64_decode($wrappedKey, true);

        if ($raw === false || strlen($raw) !== 12 + 32 + self::TAG_LENGTH) {
            throw new DocumentIntegrityException('Clé de fichier emballée invalide.');
        }

        try {
            $companyKey = $this->companyKey($keyId, $companyId);
        } catch (RuntimeException $e) {
            throw new DocumentIntegrityException($e->getMessage(), previous: $e);
        }

        $dek = openssl_decrypt(substr($raw, 12, 32), self::CIPHER, $companyKey, OPENSSL_RAW_DATA, substr($raw, 0, 12),
            substr($raw, -self::TAG_LENGTH), $this->wrapAad($keyId, $companyId));

        if ($dek === false) {
            throw new DocumentIntegrityException('Clé de fichier impossible à déballer (compagnie ou clé maîtresse incorrecte).');
        }

        return $dek;
    }

    /**
     * Écriture complète ou exception (disque plein, quota) : jamais de fichier chiffré incomplet
     * enregistré comme valide.
     *
     * @param  resource  $handle
     */
    private function write($handle, string $data): void
    {
        $length = strlen($data);
        $written = 0;

        while ($written < $length) {
            $result = fwrite($handle, substr($data, $written));

            if ($result === false || $result === 0) {
                throw new RuntimeException('Chiffrement : écriture du fichier chiffré impossible (espace disque ?).');
            }

            $written += $result;
        }
    }

    /** Clé de compagnie (choix 2) : HKDF-SHA256 de la clé maîtresse et de l'identifiant de compagnie. */
    private function companyKey(string $keyId, int $companyId): string
    {
        return hash_hkdf('sha256', $this->keys->masterKey($keyId), 32, 'ged-document-kek|company:'.$companyId);
    }

    private function wrapAad(string $keyId, int $companyId): string
    {
        return 'ged-dek|v1|company:'.$companyId.'|key:'.$keyId;
    }

    private function context(int $companyId, string $storagePath): string
    {
        return '|company:'.$companyId.'|path:'.$storagePath;
    }

    private function nonce(string $header, int $index): string
    {
        return substr($header, 13, 8).pack('N', $index);
    }

    private function aad(string $header, int $index, bool $final, string $context): string
    {
        return $header.pack('N', $index).($final ? "\x01" : "\x00").$context;
    }

    private function chunkSize(): int
    {
        $size = (int) config('documents.chunk_size', 1048576);

        return max(16, min($size, 64 * 1024 * 1024));
    }

    /**
     * Lit exactement $length octets (moins à la fin du fichier) : fread peut rendre moins.
     *
     * @param  resource  $handle
     */
    private function readFull($handle, int $length): string
    {
        $data = '';

        while (strlen($data) < $length && ! feof($handle)) {
            $chunk = fread($handle, $length - strlen($data));

            if ($chunk === false || $chunk === '') {
                break;
            }

            $data .= $chunk;
        }

        return $data;
    }

    /**
     * Efface une clé de la mémoire : sodium_memzero si l'extension sodium est active (souvent
     * absente des hébergements cPanel), sinon écrasement de la chaîne.
     */
    private static function wipe(string &$secret): void
    {
        if (function_exists('sodium_memzero')) {
            sodium_memzero($secret);

            return;
        }

        $secret = str_repeat(" ", strlen($secret));
    }
}
