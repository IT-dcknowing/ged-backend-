<?php

namespace App\Services\Organisation;

use App\Exceptions\ServerConfigurationException;
use App\Models\DocumentVersion;
use App\Services\Documents\Crypto\DocumentCipher;
use App\Services\Documents\Crypto\DocumentIntegrityException;
use App\Support\FileFormats;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stockage des fichiers déposés (lot 3.2, décisions Q-03, Q-04, D3).
 *
 * - Disque privé `local` (storage/app/private) : aucun fichier n'est servi directement, tout
 *   passe par l'API après contrôle des droits.
 * - Nom technique aléatoire, rangé par compagnie ; le nom lisible est en base.
 * - Formats autorisés par l'organisation dans un catalogue (exécutables toujours refusés), 500 Mo
 *   au plus. Le contenu réel est contrôlé (type MIME détecté et structure des fichiers Office).
 */
class DocumentStorageService
{
    public const DISK = 'local';

    public const MAX_BYTES = 500 * 1024 * 1024;

    /** Formats : App\Support\FileFormats (catalogue, formats interdits, réglage de chaque organisation). */
    public function __construct(private readonly DocumentCipher $cipher) {}

    /**
     * Contrôle puis enregistre un fichier, CHIFFRÉ (exigence du 01/12/2026) : le fichier reçu par
     * PHP est chiffré en flux directement vers le disque privé ; aucune copie en clair n'est écrite
     * dans storage. Le fichier temporaire de PHP est supprimé dès le chiffrement terminé.
     *
     * @return array<string, mixed>
     */
    public function store(UploadedFile $file, int $companyId): array
    {
        $extension = $this->check($file, null, $companyId);
        $mime = $this->detectMime($file);
        $source = (string) $file->getRealPath();
        $hmac = $this->cipher->contentHmac($source, $companyId);
        $size = (int) $file->getSize();

        // Nom sans extension métier : rien sur le disque ne révèle le format ni le contenu.
        $path = 'documents/'.$companyId.'/'.Str::uuid()->toString().'.gedenc';
        $disk = Storage::disk(self::DISK);
        $this->ensureDirectory($disk, $companyId);

        try {
            $keys = $this->cipher->encryptFile($source, $disk->path($path), $companyId, $path);
        } catch (\Throwable $e) {
            $disk->delete($path);

            throw $e;
        }

        @unlink($source);

        return [
            'company_id' => $companyId,
            'storage_path' => $path,
            'original_name' => Str::limit($file->getClientOriginalName(), 250, ''),
            'mime_type' => $mime,
            'extension' => $extension,
            'size_bytes' => $size,
            'sha256' => null,
            'content_hmac' => $hmac,
            'encryption' => DocumentCipher::FORMAT,
            'key_id' => $keys['key_id'],
            'wrapped_key' => $keys['wrapped_key'],
        ];
    }

    /**
     * Contrôle préalable avant d'envoyer les en-têtes : en-tête et premier bloc vérifiés.
     *
     * @throws DocumentIntegrityException
     */
    public function assertReadable(DocumentVersion $version): void
    {
        $this->stream($version, null, 1);
    }

    /**
     * Restitue le contenu en clair, bloc par bloc, uniquement côté serveur. Fichier antérieur au
     * chiffrement (« none ») : lu tel quel en attendant sa migration (ged:documents-encrypt).
     *
     * @param  callable(string): void|null  $emit
     *
     * @throws DocumentIntegrityException
     */
    public function stream(DocumentVersion $version, ?callable $emit, ?int $maxBlocks = null): void
    {
        foreach ($this->chunks($version, $maxBlocks) as $chunk) {
            if ($emit !== null) {
                $emit($chunk);
            }
        }
    }

    /**
     * Contenu en clair sous forme de générateur (ZIP en flux, restauration de version).
     *
     * @return \Generator<int, string>
     *
     * @throws DocumentIntegrityException
     */
    public function chunks(DocumentVersion $version, ?int $maxBlocks = null): \Generator
    {
        $path = Storage::disk(self::DISK)->path($version->storage_path);
        $companyId = (int) ($version->company_id ?? $version->document?->company_id);

        if ($version->isEncrypted()) {
            yield from $this->cipher->decryptChunks($path, (string) $version->key_id, (string) $version->wrapped_key, $companyId, $version->storage_path, $maxBlocks);

            return;
        }

        $in = @fopen($path, 'rb');
        if ($in === false) {
            throw new DocumentIntegrityException('Fichier introuvable.');
        }

        try {
            $blocks = 0;
            while (! feof($in)) {
                $chunk = fread($in, 1048576);
                if ($chunk === false || $chunk === '') {
                    break;
                }

                yield $chunk;

                if ($maxBlocks !== null && ++$blocks >= $maxBlocks) {
                    break;
                }
            }
        } finally {
            fclose($in);
        }
    }

    /**
     * Copie re-chiffrée d'une version existante (restauration, décision B3) : le contenu déchiffré
     * passe directement dans un nouveau fichier chiffré (nouvelle clé de fichier), sans copie en
     * clair sur le disque. L'empreinte et la taille sont recalculées au passage.
     *
     * @return array<string, mixed>
     *
     * @throws DocumentIntegrityException
     */
    public function storeCopy(DocumentVersion $source, int $companyId): array
    {
        $path = 'documents/'.$companyId.'/'.Str::uuid()->toString().'.gedenc';
        $disk = Storage::disk(self::DISK);
        $this->ensureDirectory($disk, $companyId);
        $hmac = $this->cipher->contentHmacContext($companyId);
        $size = 0;

        $plain = (function () use ($source, $hmac, &$size) {
            foreach ($this->chunks($source) as $chunk) {
                hash_update($hmac, $chunk);
                $size += strlen($chunk);

                yield $chunk;
            }
        })();

        try {
            $keys = $this->cipher->encryptChunks($plain, $disk->path($path), $companyId, $path);

            if ($size !== (int) $source->size_bytes) {
                throw new DocumentIntegrityException('Taille restituée différente de la taille enregistrée.');
            }
        } catch (\Throwable $e) {
            $disk->delete($path);

            throw $e;
        }

        return [
            'company_id' => $companyId,
            'storage_path' => $path,
            'original_name' => $source->original_name,
            'mime_type' => $source->mime_type,
            'extension' => $source->extension,
            'size_bytes' => $size,
            'sha256' => null,
            'content_hmac' => hash_final($hmac),
            'encryption' => DocumentCipher::FORMAT,
            'key_id' => $keys['key_id'],
            'wrapped_key' => $keys['wrapped_key'],
        ];
    }

    /**
     * Aperçu PDF d'un fichier Office (étape 3, décision T2), chiffré comme un fichier : nouvelle clé
     * de fichier, données associées liées à la compagnie et au chemin de l'aperçu.
     *
     * @return array{path: string, key_id: string, wrapped_key: string, size: int}
     */
    public function storePreview(string $pdf, int $companyId): array
    {
        $path = 'documents/'.$companyId.'/'.Str::uuid()->toString().'.apercu.gedenc';
        $disk = Storage::disk(self::DISK);
        $this->ensureDirectory($disk, $companyId);

        try {
            $keys = $this->cipher->encryptChunks([$pdf], $disk->path($path), $companyId, $path);
        } catch (\Throwable $e) {
            $disk->delete($path);

            throw $e;
        }

        return ['path' => $path, 'key_id' => $keys['key_id'], 'wrapped_key' => $keys['wrapped_key'], 'size' => strlen($pdf)];
    }

    /**
     * Aperçu PDF déchiffré, bloc par bloc.
     *
     * @return \Generator<int, string>
     *
     * @throws DocumentIntegrityException
     */
    public function previewChunks(DocumentVersion $version, ?int $maxBlocks = null): \Generator
    {
        $companyId = (int) ($version->company_id ?? $version->document?->company_id);

        yield from $this->cipher->decryptChunks(
            Storage::disk(self::DISK)->path((string) $version->preview_storage_path),
            (string) $version->preview_key_id,
            (string) $version->preview_wrapped_key,
            $companyId,
            (string) $version->preview_storage_path,
            $maxBlocks,
        );
    }

    public function delete(string $storagePath): void
    {
        Storage::disk(self::DISK)->delete($storagePath);
    }

    /** Chemin sur le disque (commandes de migration et de vérification uniquement). */
    public function absolutePath(string $storagePath): string
    {
        return Storage::disk(self::DISK)->path($storagePath);
    }

    public function exists(string $storagePath): bool
    {
        return Storage::disk(self::DISK)->exists($storagePath);
    }

    /**
     * Retourne l'extension (en minuscules) si le fichier est accepté.
     */
    public function check(UploadedFile $file, ?int $maxBytes = null, ?int $companyId = null): string
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages(['files' => 'Le fichier n\'a pas pu être reçu.']);
        }

        $extension = strtolower($file->getClientOriginalExtension());
        // Formats autorisés par l'organisation (Paramètres, 04/12/2026), toujours pris dans le catalogue.
        $allowed = $this->allowedFormats($companyId);

        if (in_array($extension, FileFormats::FORBIDDEN, true) || ! in_array($extension, $allowed, true)) {
            throw ValidationException::withMessages([
                'files' => "Format refusé (.{$extension}). Formats acceptés : ".implode(', ', array_map('strtoupper', $allowed)).'.',
            ]);
        }

        // Taille maximale réglée dans les Paramètres (S3), jamais au-delà du plafond Q-04.
        $max = min($maxBytes ?? self::MAX_BYTES, self::MAX_BYTES);

        if ($file->getSize() > $max) {
            throw ValidationException::withMessages(['files' => 'Le fichier dépasse la taille maximale autorisée ('.intdiv($max, 1024 * 1024).' Mo).']);
        }

        if ($file->getSize() === 0) {
            throw ValidationException::withMessages(['files' => 'Le fichier est vide.']);
        }

        if (! in_array($this->detectMime($file), FileFormats::CATALOGUE[$extension][1], true)
            || ($problem = $this->structureProblem((string) $file->getRealPath(), $extension)) === 'mismatch') {
            throw ValidationException::withMessages([
                'files' => "Le contenu du fichier ne correspond pas à son extension (.{$extension}).",
            ]);
        }

        if ($problem === 'macros') {
            throw ValidationException::withMessages([
                'files' => "Ce fichier contient des macros : il doit porter l'extension ".strtoupper(rtrim($extension, 'x')).'M (format avec macros).',
            ]);
        }

        return $extension;
    }

    /**
     * Formats autorisés d'une organisation (réglage « deposit.formats »), sans jamais un format interdit.
     *
     * @return list<string>
     */
    public function allowedFormats(?int $companyId): array
    {
        $formats = $companyId === null
            ? FileFormats::DEFAULT_ALLOWED
            : (array) app(CompanySettingsService::class)->get('deposit.formats', $companyId);

        return array_values(array_diff(FileFormats::normalize($formats), FileFormats::FORBIDDEN));
    }

    /**
     * Contrôle de la structure réelle (04/12/2026), au-delà du type MIME :
     * - document Office récent (DOCX, XLSX, PPTX et versions avec macros) : archive contenant
     *   « [Content_Types].xml » et le dossier du logiciel (word/, xl/, ppt/) ; un fichier avec
     *   macros (vbaProject.bin) doit porter l'extension avec macros (DOCM, XLSM, PPTM) ;
     * - OpenDocument : fichier « mimetype » de l'archive ;
     * - Word ou Excel 97-2003 : signature OLE en début de fichier.
     * Une simple archive ZIP renommée en .docx n'est donc plus acceptée.
     *
     * @return 'mismatch'|'macros'|null
     */
    private function structureProblem(string $path, string $extension): ?string
    {
        if (in_array($extension, ['doc', 'xls'], true)) {
            $handle = fopen($path, 'rb');
            $head = $handle ? (string) fread($handle, 8) : '';
            if ($handle) {
                fclose($handle);
            }

            return $head === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" ? null : 'mismatch';
        }

        $isOoxml = array_key_exists($extension, FileFormats::OOXML_PARTS);
        if ((! $isOoxml && ! in_array($extension, ['odt', 'ods'], true)) || ! class_exists(\ZipArchive::class)) {
            return null;
        }

        $zip = new \ZipArchive;
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return 'mismatch';
        }

        try {
            if (! $isOoxml) {
                $expected = $extension === 'odt' ? 'application/vnd.oasis.opendocument.text' : 'application/vnd.oasis.opendocument.spreadsheet';

                return trim((string) $zip->getFromName('mimetype')) === $expected ? null : 'mismatch';
            }

            $hasPart = false;
            $hasMacros = false;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $hasPart = $hasPart || str_starts_with($name, FileFormats::OOXML_PARTS[$extension]);
                $hasMacros = $hasMacros || str_ends_with(strtolower($name), 'vbaproject.bin');
            }

            if ($zip->locateName('[Content_Types].xml') === false || ! $hasPart) {
                return 'mismatch';
            }

            return $hasMacros && ! in_array($extension, FileFormats::MACRO_ENABLED, true) ? 'macros' : null;
        } finally {
            $zip->close();
        }
    }

    /**
     * Dossier de la compagnie sur le disque privé ; un échec (droits d'écriture) est une erreur
     * de configuration du serveur, signalée comme telle.
     */
    private function ensureDirectory(FilesystemAdapter $disk, int $companyId): void
    {
        $error = null;

        try {
            $created = $disk->makeDirectory('documents/'.$companyId);
        } catch (\Throwable $e) {
            $created = false;
            $error = $e;
        }

        if ($created === false && ! is_dir($disk->path('documents/'.$companyId))) {
            throw new ServerConfigurationException(
                'Stockage : impossible de créer '.$disk->path('documents/'.$companyId).' (droits d\'écriture).',
                "le dossier de stockage des documents n'est pas accessible en écriture",
                $error,
            );
        }
    }

    /**
     * Type MIME lu dans le contenu du fichier (jamais déduit de l'extension ni de l'en-tête envoyé).
     */
    public function detectMime(UploadedFile $file): string
    {
        if (class_exists(\finfo::class)) {
            return (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        }

        if (function_exists('mime_content_type')) {
            return (string) mime_content_type((string) $file->getRealPath());
        }

        // Sans lecture du contenu, le contrôle « contenu conforme à l'extension » est impossible :
        // le dépôt est refusé plutôt que d'accepter un fichier non vérifié.
        throw new ServerConfigurationException(
            'Extension PHP « fileinfo » absente : le type des fichiers ne peut pas être contrôlé.',
            "l'extension PHP « fileinfo » n'est pas activée sur le serveur",
        );
    }

    /**
     * Les formats qu'un navigateur affiche sans risque dans la visionneuse. Un contenu actif
     * (HTML, SVG) ne l'est jamais, même détecté comme du texte : téléchargement seulement.
     */
    public static function previewable(string $mime, ?string $extension = null): bool
    {
        if ($extension !== null && FileFormats::isActive($extension)) {
            return false;
        }

        return in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'text/plain', 'text/csv'], true);
    }
}
