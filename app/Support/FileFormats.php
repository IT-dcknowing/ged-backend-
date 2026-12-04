<?php

namespace App\Support;

/**
 * Formats de fichiers de la GED (04/12/2026).
 *
 * - CATALOGUE : formats que l'Administrateur ou le Responsable GED d'une organisation peut autoriser
 *   ou refuser (Paramètres › Formats autorisés). Chacun indique les types MIME acceptés, lus dans le
 *   CONTENU du fichier (jamais déduits de l'extension).
 * - FORBIDDEN : exécutables et scripts, toujours refusés, quel que soit le réglage.
 * - ACTIVE : contenus capables d'exécuter du code dans un navigateur (HTML, SVG) : jamais affichés
 *   par l'application, seulement téléchargés comme fichier binaire.
 */
final class FileFormats
{
    /**
     * Extension => [libellé, types MIME acceptés].
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    public const CATALOGUE = [
        'pdf' => ['PDF', ['application/pdf']],
        'jpg' => ['Image JPEG', ['image/jpeg']],
        'jpeg' => ['Image JPEG', ['image/jpeg']],
        'png' => ['Image PNG', ['image/png']],
        'tif' => ['Image TIFF', ['image/tiff']],
        'tiff' => ['Image TIFF', ['image/tiff']],
        'docx' => ['Word', ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream']],
        'xlsx' => ['Excel', ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream']],
        'pptx' => ['PowerPoint', ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream']],
        'doc' => ['Word 97-2003', ['application/msword', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage', 'application/octet-stream']],
        'xls' => ['Excel 97-2003', ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage', 'application/octet-stream']],
        'odt' => ['Texte OpenDocument', ['application/vnd.oasis.opendocument.text', 'application/zip']],
        'ods' => ['Classeur OpenDocument', ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip']],
        'csv' => ['CSV', ['text/csv', 'text/plain', 'application/csv']],
        'txt' => ['Texte', ['text/plain']],
        'zip' => ['Archive ZIP', ['application/zip', 'application/x-zip-compressed']],
        '7z' => ['Archive 7-Zip', ['application/x-7z-compressed']],
        'rar' => ['Archive RAR', ['application/x-rar', 'application/vnd.rar', 'application/x-rar-compressed']],
        'xlsm' => ['Excel avec macros', ['application/vnd.ms-excel.sheet.macroenabled.12', 'application/vnd.ms-excel.sheet.macroEnabled.12', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream']],
        'docm' => ['Word avec macros', ['application/vnd.ms-word.document.macroenabled.12', 'application/vnd.ms-word.document.macroEnabled.12', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream']],
        'pptm' => ['PowerPoint avec macros', ['application/vnd.ms-powerpoint.presentation.macroenabled.12', 'application/vnd.ms-powerpoint.presentation.macroEnabled.12', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream']],
        'html' => ['Page HTML', ['text/html', 'text/plain', 'text/xml']],
        'htm' => ['Page HTML', ['text/html', 'text/plain', 'text/xml']],
        'svg' => ['Image SVG', ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain', 'text/html']],
    ];

    /** Autorisés par défaut dans une organisation (liste d'origine, plus ZIP, XLSM, 7Z et HTML). */
    public const DEFAULT_ALLOWED = [
        'pdf', 'jpg', 'jpeg', 'png', 'tif', 'tiff', 'docx', 'xlsx', 'doc', 'xls', 'odt', 'ods', 'csv', 'txt',
        'zip', 'xlsm', '7z', 'html', 'htm',
    ];

    /** Toujours refusés : programmes et scripts. */
    public const FORBIDDEN = ['exe', 'bat', 'cmd', 'com', 'msi', 'js', 'vbs', 'ps1', 'sh', 'scr', 'dll', 'jar', 'apk', 'hta', 'wsf', 'lnk', 'php', 'phar'];

    /** Contenus actifs : jamais affichés dans l'application, téléchargement seulement. */
    public const ACTIVE = ['html', 'htm', 'svg'];

    /** Conteneurs Office (format ZIP) : dossier attendu dans l'archive. */
    public const OOXML_PARTS = [
        'docx' => 'word/', 'docm' => 'word/',
        'xlsx' => 'xl/', 'xlsm' => 'xl/',
        'pptx' => 'ppt/', 'pptm' => 'ppt/',
    ];

    public const MACRO_ENABLED = ['docm', 'xlsm', 'pptm'];

    /**
     * Extensions du catalogue rangées dans son ordre (enregistrement stable d'un réglage).
     *
     * @param  list<string>  $extensions
     * @return list<string>
     */
    public static function normalize(array $extensions): array
    {
        $wanted = array_map(fn ($e) => strtolower(trim((string) $e, " .\t")), $extensions);

        return array_values(array_filter(array_keys(self::CATALOGUE), fn (string $e) => in_array($e, $wanted, true)));
    }

    public static function isActive(string $extension): bool
    {
        return in_array(strtolower($extension), self::ACTIVE, true);
    }

    /**
     * Libellé pour l'écran, par exemple « ZIP (Archive ZIP) ».
     */
    public static function label(string $extension): string
    {
        return strtoupper($extension).' ('.(self::CATALOGUE[$extension][0] ?? $extension).')';
    }
}
