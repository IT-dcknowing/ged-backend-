<?php

namespace App\Console\Commands;

use App\Enums\PermissionName;
use App\Services\Documents\Crypto\KeyProvider;
use App\Services\Organisation\DocumentStorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Vérifie sur le serveur tout ce dont le dépôt de documents a besoin, et dit quoi corriger.
 * Aucune valeur secrète n'est affichée (les clés sont seulement contrôlées).
 *
 * Usage (terminal cPanel, dans le dossier de l'API) : php artisan ged:diagnostic
 */
class Diagnostic extends Command
{
    protected $signature = 'ged:diagnostic';

    protected $description = 'Vérifie la configuration du serveur nécessaire au dépôt de documents';

    private int $errors = 0;

    private int $warnings = 0;

    public function handle(KeyProvider $keys): int
    {
        $this->components->info('Diagnostic de la GED');

        $this->section('PHP');
        $this->check(version_compare(PHP_VERSION, '8.3.0', '>='), 'Version '.PHP_VERSION, 'PHP 8.3 ou plus est requis (cPanel : Sélecteur de version PHP).');
        foreach (['openssl', 'fileinfo', 'mbstring', 'pdo_mysql', 'zip'] as $extension) {
            $this->check(extension_loaded($extension), "Extension {$extension}", "Activez l'extension « {$extension} » (cPanel : Sélecteur de version PHP › Extensions).");
        }
        $this->check(extension_loaded('sodium'), 'Extension sodium', 'Recommandée (effacement des clés en mémoire) : activez « sodium » si possible.', warning: true);
        $this->check(in_array('aes-256-gcm', openssl_get_cipher_methods(), true), 'Chiffrement AES-256-GCM disponible', 'OpenSSL ne propose pas aes-256-gcm : mettez à jour OpenSSL / PHP.');

        $this->section('Envoi des fichiers (php.ini)');
        $upload = $this->bytes((string) ini_get('upload_max_filesize'));
        $post = $this->bytes((string) ini_get('post_max_size'));
        $this->check($upload >= 20 * 1024 * 1024, 'upload_max_filesize = '.ini_get('upload_max_filesize'), 'Moins de 20 Mo : augmentez upload_max_filesize (cPanel : Éditeur INI MultiPHP).', warning: true);
        $this->check($post === 0 || $post >= $upload, 'post_max_size = '.ini_get('post_max_size'), 'post_max_size doit être au moins égal à upload_max_filesize, sinon les dépôts arrivent vides.');
        $this->check((int) ini_get('max_file_uploads') >= 20, 'max_file_uploads = '.ini_get('max_file_uploads'), 'Moins de 20 : les dépôts groupés seront découpés en plus petits lots.', warning: true);
        $tmp = (string) (ini_get('upload_tmp_dir') ?: sys_get_temp_dir());
        $this->check(is_dir($tmp) && is_writable($tmp), "Dossier temporaire d'envoi ({$tmp})", "Le dossier temporaire de PHP n'est pas accessible en écriture.");

        $this->section('Chiffrement des documents (.env)');
        try {
            $active = $keys->activeKeyId();
            $keys->masterKey($active);
            $this->check(true, "Clé maîtresse active « {$active} »", '');
        } catch (Throwable $e) {
            $this->check(false, 'GED_DOCUMENT_KEYS / GED_DOCUMENT_ACTIVE_KEY', $e->getMessage().' Voir docs/MISE_EN_PRODUCTION.md, section 3.');
        }
        try {
            $keys->indexKey();
            $this->check(true, "Clé d'empreinte (GED_DOCUMENT_INDEX_KEY)", '');
        } catch (Throwable $e) {
            $this->check(false, 'GED_DOCUMENT_INDEX_KEY', $e->getMessage());
        }

        $this->section('Stockage');
        $disk = Storage::disk(DocumentStorageService::DISK);
        $probe = 'documents/.diagnostic-'.bin2hex(random_bytes(4));
        try {
            $written = $disk->put($probe, 'ok') && $disk->get($probe) === 'ok';
            $disk->delete($probe);
        } catch (Throwable) {
            $written = false;
        }
        $this->check($written, 'Écriture dans '.$disk->path('documents'), 'Donnez les droits d\'écriture sur storage/ (dossiers en 755, propriétaire : le compte cPanel).');
        $this->check(is_writable(storage_path('logs')), 'Journal (storage/logs)', 'storage/logs doit être accessible en écriture pour garder la trace des erreurs.');

        $this->section('Base de données et tâches de fond');
        try {
            DB::connection()->getPdo();
            $this->check(true, 'Connexion à la base', '');
            foreach (['documents', 'document_versions', 'document_types', 'jobs', 'cache', 'sessions'] as $table) {
                $this->check(Schema::hasTable($table), "Table {$table}", 'Table absente : lancez « php artisan migrate --force ».');
            }
            $this->check(DB::table('document_types')->exists(), 'Types de documents présents', 'Aucun type : lancez « php artisan db:seed --class=DocumentReferentialsSeeder --force ».', warning: true);
        } catch (Throwable $e) {
            $this->check(false, 'Connexion à la base', $e->getMessage());
        }
        $this->check(true, 'File de tâches : '.config('queue.default'), '');

        $this->section('Sécurité et accès (04/12/2026)');
        $production = app()->isProduction();
        $this->check(! ($production && config('app.debug')), 'Mode débogage '.(config('app.debug') ? 'activé' : 'désactivé'), 'APP_DEBUG=true en production : mettez APP_DEBUG=false dans le .env, puis « php artisan config:clear && php artisan optimize ».');
        $this->check(! $production || str_starts_with((string) config('app.url'), 'https://'), 'APP_URL = '.config('app.url'), 'En production, APP_URL doit commencer par https://.', warning: true);
        try {
            $missing = array_values(array_diff(
                array_map(fn (PermissionName $p) => $p->value, PermissionName::cases()),
                DB::table(config('permission.table_names.permissions'))->where('guard_name', 'web')->pluck('name')->all(),
            ));
            $this->check($missing === [], 'Permissions à jour dans la base', count($missing).' permission(s) absente(s) ('.implode(', ', $missing).') : lancez « php artisan db:seed --class=RolesAndPermissionsSeeder --force ».');
        } catch (Throwable $e) {
            $this->check(false, 'Permissions dans la base', $e->getMessage());
        }
        // Audit de sécurité (09/12/2026) : un nom de département avec « / » ou « \ » (créé avant
        // l'interdiction) peut se confondre avec un sous-dossier d'un autre service.
        try {
            $slashed = DB::table('departments')->where(fn ($q) => $q->where('name', 'like', '%/%')->orWhere('name', 'like', '%\\\\%'))->pluck('name')->all();
            $this->check($slashed === [], 'Noms de département sans barre oblique', count($slashed).' département(s) à renommer sans « / » ni « \\ » (Paramètres › Départements) : '.implode(', ', $slashed).'.', warning: true);
        } catch (Throwable $e) {
            $this->check(false, 'Noms de département', $e->getMessage(), warning: true);
        }
        $origins = (array) config('cors.allowed_origins');
        $this->check($origins !== [], 'Origines autorisées (CORS) : '.($origins === [] ? 'aucune' : implode(', ', $origins)), 'Renseignez FRONTEND_URL (ou CORS_ALLOWED_ORIGINS) avec l\'adresse exacte de l\'interface, puis « php artisan config:clear ».', warning: true);

        $this->section('Antivirus');
        if (config('processing.clamav.enabled')) {
            $socket = @stream_socket_client((string) config('processing.clamav.socket'), $errno, $error, 5);
            $this->check($socket !== false, 'ClamAV joignable ('.config('processing.clamav.socket').')', 'ClamAV est activé mais injoignable : GED_CLAMAV_ENABLED=false si le serveur n\'en dispose pas.', warning: true);
            if ($socket !== false) {
                fclose($socket);
            }
        } else {
            $this->check(! app()->isProduction(), 'ClamAV désactivé (fichiers marqués « Non analysé »)', 'En production, installez ClamAV (démon clamd) puis GED_CLAMAV_ENABLED=true : sans antivirus, un fichier piégé déposé est restitué tel quel aux autres utilisateurs.', warning: true);
        }
        if (config('processing.clamav.required') && ! config('processing.clamav.enabled')) {
            $this->check(false, 'Antivirus obligatoire mais désactivé', 'GED_CLAMAV_REQUIRED=true sans GED_CLAMAV_ENABLED=true : aucun fichier ne peut être affiché ni téléchargé. Activez ClamAV ou retirez GED_CLAMAV_REQUIRED.');
        }

        $this->newLine();
        if ($this->errors > 0) {
            $this->components->error("{$this->errors} problème(s) bloquant(s), {$this->warnings} avertissement(s). Corrigez-les puis relancez « php artisan config:clear » et ce diagnostic.");

            return self::FAILURE;
        }

        $this->components->info($this->warnings > 0 ? "Aucun problème bloquant ({$this->warnings} avertissement(s))." : 'Tout est prêt pour le dépôt de documents.');

        return self::SUCCESS;
    }

    private function section(string $title): void
    {
        $this->newLine();
        $this->line("<options=bold>{$title}</>");
    }

    private function check(bool $ok, string $label, string $fix, bool $warning = false): void
    {
        if ($ok) {
            $this->line("  <fg=green>OK</>      {$label}");

            return;
        }

        $warning ? $this->warnings++ : $this->errors++;
        $this->line($warning ? "  <fg=yellow>ATTENTION</> {$label}" : "  <fg=red>ERREUR</>  {$label}");
        $this->line("          → {$fix}");
    }

    private function bytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
