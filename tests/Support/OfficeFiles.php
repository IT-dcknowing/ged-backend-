<?php

namespace Tests\Support;

use ZipArchive;

/**
 * Fichiers Office minimaux mais réels (archive avec [Content_Types].xml et le dossier du logiciel),
 * pour les contrôles de structure du dépôt.
 */
final class OfficeFiles
{
    /**
     * @param  array<string, string>  $extra  fichiers supplémentaires dans l'archive
     */
    public static function make(string $part, string $text, array $extra = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'office');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString($part.'document.xml', '<?xml version="1.0"?><doc>'.htmlspecialchars($text).'</doc>');
        foreach ($extra as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $content = (string) file_get_contents($path);
        unlink($path);

        return $content;
    }

    public static function docx(string $text = 'document'): string
    {
        return self::make('word/', $text);
    }

    /**
     * @param  array<string, string>  $extra
     */
    public static function zip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $content = (string) file_get_contents($path);
        unlink($path);

        return $content;
    }
}
