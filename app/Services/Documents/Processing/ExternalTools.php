<?php

namespace App\Services\Documents\Processing;

use Symfony\Component\Process\Process;

/**
 * Outils externes facultatifs de l'étape 3 (décisions T2 et T6) : OCR Tesseract, conversion des
 * pages d'un PDF en images (pdftoppm) et conversion Office vers PDF (LibreOffice).
 *
 * - Tesseract lit l'image sur son entrée standard et écrit le texte sur sa sortie : aucun fichier.
 * - pdftoppm et LibreOffice exigent des fichiers : ils ne travaillent que dans le dossier en mémoire
 *   vive (MemoryTempDirectory), sinon ils ne sont pas appelés.
 *
 * Un outil se configure par le chemin de son exécutable (config/processing.php) ; une liste
 * [exécutable, argument...] est aussi acceptée (tests).
 */
class ExternalTools
{
    public function __construct(private readonly MemoryTempDirectory $memory) {}

    public function ocrAvailable(): bool
    {
        return $this->command('tesseract') !== null;
    }

    public function scannedPdfAvailable(): bool
    {
        return $this->ocrAvailable() && $this->command('pdftoppm') !== null && $this->memory->available();
    }

    public function officeAvailable(): bool
    {
        return $this->command('libreoffice') !== null && $this->memory->available();
    }

    /**
     * OCR d'une image transmise en mémoire (entrée standard de Tesseract).
     */
    public function ocr(string $image): string
    {
        $command = $this->command('tesseract') ?? throw new \RuntimeException('OCR non configuré.');
        $this->ensureReasonableImage($image);
        $process = new Process([...$command, 'stdin', 'stdout', '-l', (string) config('processing.tesseract.languages', 'fra+eng')]);
        $process->setInput($image);
        $process->setTimeout((int) config('processing.tesseract.timeout', 120));
        $process->mustRun();

        return $process->getOutput();
    }

    /**
     * Pages d'un PDF scanné en images PNG (dossier en mémoire vive), puis OCR de chaque page.
     */
    public function ocrPdf(string $pdf): string
    {
        $command = $this->command('pdftoppm') ?? throw new \RuntimeException('pdftoppm non configuré.');

        return $this->memory->run(function (string $dir) use ($pdf, $command) {
            file_put_contents($dir.DIRECTORY_SEPARATOR.'source.pdf', $pdf);
            // Audit de sécurité (09/12/2026) : le plus grand côté de chaque page rendue est fixé
            // en pixels (-scale-to, environ 200 dpi pour une page A4) au lieu d'une résolution :
            // une page au format démesuré ne produit plus une image géante.
            $process = new Process([
                ...$command, '-scale-to', (string) max(500, (int) config('processing.pdftoppm.scale_to', 2400)), '-png',
                '-l', (string) config('processing.pdftoppm.max_pages', 10), 'source.pdf', 'page',
            ], $dir);
            $process->setTimeout(300);
            $process->mustRun();
            @unlink($dir.DIRECTORY_SEPARATOR.'source.pdf');

            $pages = glob($dir.DIRECTORY_SEPARATOR.'page*.png') ?: [];
            sort($pages, SORT_NATURAL);
            $text = '';

            foreach ($pages as $page) {
                $text .= $this->ocr((string) file_get_contents($page))."\n";
                @unlink($page);
            }

            return $text;
        });
    }

    /**
     * Conversion Office vers PDF par LibreOffice sans interface (dossier en mémoire vive).
     */
    public function officeToPdf(string $content, string $extension): string
    {
        $command = $this->command('libreoffice') ?? throw new \RuntimeException('LibreOffice non configuré.');

        return $this->memory->run(function (string $dir) use ($content, $extension, $command) {
            $source = 'document.'.preg_replace('/[^a-z0-9]/', '', strtolower($extension));
            file_put_contents($dir.DIRECTORY_SEPARATOR.$source, $content);
            // Profil LibreOffice dans le même dossier en mémoire : rien n'est écrit ailleurs.
            $profile = 'file:///'.ltrim(str_replace('\\', '/', $dir), '/').'/profil';
            $process = new Process([...$command, '-env:UserInstallation='.$profile, '--headless', '--norestore', '--convert-to', 'pdf', '--outdir', $dir, $source], $dir);
            $process->setTimeout((int) config('processing.libreoffice.timeout', 180));
            $process->mustRun();

            $pdf = $dir.DIRECTORY_SEPARATOR.'document.pdf';

            if (! is_file($pdf)) {
                throw new \RuntimeException('LibreOffice n\'a pas produit de PDF.');
            }

            return (string) file_get_contents($pdf);
        });
    }

    /**
     * Refuse une image aux dimensions démesurées avant de la confier à Tesseract
     * (« bombe » de décompression : petit fichier, milliards de pixels).
     */
    private function ensureReasonableImage(string $image): void
    {
        $size = @getimagesizefromstring($image);

        if ($size === false) {
            return; // Format non reconnu par PHP : Tesseract le rejettera lui-même.
        }

        [$width, $height] = $size;
        $maxSide = max(500, (int) config('processing.max_image_side', 10000));
        $maxPixels = (int) config('processing.max_image_pixels', 80_000_000);

        if ($width > $maxSide || $height > $maxSide || $width * $height > $maxPixels) {
            throw new \RuntimeException('Image trop grande pour l\'OCR.');
        }
    }

    /**
     * @return list<string>|null
     */
    private function command(string $tool): ?array
    {
        $value = config("processing.$tool.binary");

        if (is_array($value)) {
            return $value === [] ? null : array_values(array_map('strval', $value));
        }

        return is_string($value) && trim($value) !== '' ? [trim($value)] : null;
    }
}
