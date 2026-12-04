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

    /**
     * Erreurs de copie fréquentes tolérées (04/12/2026), sans changer la valeur d'une clé valide :
     * guillemets et espaces autour, préfixe « index: » recopié depuis ged:keys-generate, préfixe
     * « base64: » ajouté par habitude Laravel, base64 « URL » (- et _). Aucun de ces caractères ne
     * peut figurer dans une clé base64 standard : une clé correcte est lue à l'identique.
     */
    private function decode(string $value, string $name): string
    {
        $clean = strtr((string) preg_replace('/^(?:index:|base64:)/i', '', trim($value, " \t\n\r\0\x0B\"'")), '-_', '+/');
        $raw = base64_decode($clean, true);

        if ($raw === false || strlen($raw) !== 32) {
            $problem = match (true) {
                $clean === '' => 'la valeur est vide',
                $raw === false => 'la valeur contient des caractères qui ne sont pas du base64 (clé tronquée, coupée ou mal copiée ?)',
                default => 'la valeur décodée fait '.strlen($raw).' octets au lieu de 32',
            };

            throw new ServerConfigurationException("Chiffrement des documents : {$name} doit être une clé de 32 octets encodée en base64 ({$problem}). Après correction du .env : php artisan config:clear.", self::REASON);
        }

        return $raw;
    }
}
