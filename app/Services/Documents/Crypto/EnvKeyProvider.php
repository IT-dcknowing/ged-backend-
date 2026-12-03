<?php

namespace App\Services\Documents\Crypto;

use App\Exceptions\ServerConfigurationException;

/**
 * Clés maîtresses lues dans l'environnement (config/documents.php, .env ignoré par Git).
 *
 * Format de GED_DOCUMENT_KEYS : « k2026a:BASE64,k2026b:BASE64 » (32 octets chacune).
 * Une erreur de configuration bloque le chiffrement plutôt que d'écrire un fichier en clair.
 */
class EnvKeyProvider implements KeyProvider
{
    public const REASON = "le chiffrement des documents n'est pas configuré sur le serveur";

    /** @var array<string, string>|null */
    private ?array $keys = null;

    public function activeKeyId(): string
    {
        $id = (string) config('documents.active_key');

        if ($id === '' || ! array_key_exists($id, $this->keys())) {
            throw new ServerConfigurationException('Chiffrement des documents : GED_DOCUMENT_ACTIVE_KEY absente ou inconnue du trousseau.', self::REASON);
        }

        return $id;
    }

    public function masterKey(string $keyId): string
    {
        $keys = $this->keys();

        if (! array_key_exists($keyId, $keys)) {
            throw new ServerConfigurationException("Chiffrement des documents : la clé « {$keyId} » n'est pas dans le trousseau.", self::REASON);
        }

        return $keys[$keyId];
    }

    public function keyIds(): array
    {
        return array_keys($this->keys());
    }

    public function indexKey(): string
    {
        return $this->decode((string) config('documents.index_key'), 'GED_DOCUMENT_INDEX_KEY');
    }

    /**
     * @return array<string, string>
     */
    private function keys(): array
    {
        if ($this->keys !== null) {
            return $this->keys;
        }

        $keys = [];
        foreach (array_filter(array_map('trim', explode(',', (string) config('documents.keys')))) as $entry) {
            [$id, $value] = array_pad(explode(':', $entry, 2), 2, '');

            if (! preg_match('/^[A-Za-z0-9_-]{1,32}$/', $id)) {
                throw new ServerConfigurationException('Chiffrement des documents : identifiant de clé invalide dans GED_DOCUMENT_KEYS.', self::REASON);
            }

            $keys[$id] = $this->decode($value, "GED_DOCUMENT_KEYS ({$id})");
        }

        if ($keys === []) {
            throw new ServerConfigurationException('Chiffrement des documents : GED_DOCUMENT_KEYS est vide (php artisan ged:keys-generate).', self::REASON);
        }

        return $this->keys = $keys;
    }

    private function decode(string $value, string $name): string
    {
        $raw = base64_decode($value, true);

        if ($raw === false || strlen($raw) !== 32) {
            throw new ServerConfigurationException("Chiffrement des documents : {$name} doit être une clé de 32 octets encodée en base64.", self::REASON);
        }

        return $raw;
    }
}
