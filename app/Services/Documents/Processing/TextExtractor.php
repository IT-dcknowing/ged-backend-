<?php

namespace App\Services\Documents\Processing;

use Smalot\PdfParser\Config as PdfConfig;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Extraction du texte d'un fichier déjà déchiffré EN MÉMOIRE (décisions T2, T5) :
 * - texte et CSV : le contenu lui-même ;
 * - PDF : texte intégré lu par smalot/pdfparser ; PDF scanné (pas de texte) : OCR page par page
 *   si Tesseract et pdftoppm sont configurés avec un dossier en mémoire vive ;
 * - images : OCR Tesseract en flux ;
 * - Office : texte de l'aperçu PDF produit par LibreOffice, s'il existe.
 */
class TextExtractor
{
    public const INDEXED = 'indexe';

    public const NO_TEXT = 'sans_texte';

    public const OCR_UNAVAILABLE = 'ocr_indisponible';

    public const CONVERSION_UNAVAILABLE = 'conversion_indisponible';

    public const TOO_LARGE = 'trop_volumineux';

    public const FAILED = 'erreur';

    public const IMAGES = ['jpg', 'jpeg', 'png', 'tif', 'tiff'];

    public const OFFICE = ['doc', 'docx', 'xls', 'xlsx', 'odt', 'ods'];

    public function __construct(private readonly ExternalTools $tools) {}

    /**
     * @return array{status: string, text: string|null}
     */
    public function extract(string $content, string $extension, ?string $previewPdf = null): array
    {
        $extension = strtolower($extension);

        try {
            $text = match (true) {
                in_array($extension, ['txt', 'csv'], true) => $this->plain($content),
                $extension === 'pdf' => $this->pdf($content),
                in_array($extension, self::IMAGES, true) => $this->tools->ocrAvailable() ? $this->tools->ocr($content) : null,
                in_array($extension, self::OFFICE, true) => $previewPdf !== null ? $this->pdf($previewPdf) : null,
                default => '',
            };
        } catch (Throwable $e) {
            report($e);

            return ['status' => self::FAILED, 'text' => null];
        }

        if ($text === null) {
            return ['status' => in_array($extension, self::OFFICE, true) ? self::CONVERSION_UNAVAILABLE : self::OCR_UNAVAILABLE, 'text' => null];
        }

        $text = $this->clean($text);

        if (mb_strlen(trim($text)) < 3) {
            // PDF sans texte intégré : scanné, à passer par l'OCR quand il est disponible.
            if ($extension === 'pdf' && ! $this->tools->scannedPdfAvailable()) {
                return ['status' => self::OCR_UNAVAILABLE, 'text' => null];
            }

            return ['status' => self::NO_TEXT, 'text' => null];
        }

        return ['status' => self::INDEXED, 'text' => $text];
    }

    private function pdf(string $content): ?string
    {
        $text = '';

        try {
            // Audit de sécurité (09/12/2026) : un flux compressé malveillant (« bombe ») ne
            // peut pas épuiser la mémoire ; l'imbrication des objets est aussi bornée.
            $config = new PdfConfig;
            $config->setDecodeMemoryLimit(max(1, (int) config('processing.pdf_decode_memory_limit', 64 * 1024 * 1024)));
            $config->setMaxNestingDepth(min($config->getMaxNestingDepth(), 512));
            $config->setRetainImageContent(false);
            $text = (new Parser([], $config))->parseContent($content)->getText();
        } catch (Throwable $e) {
            // PDF illisible pour l'analyseur (chiffré, non standard) : tentative par l'OCR.
            report($e);
        }

        if (mb_strlen(trim($text)) < 3 && $this->tools->scannedPdfAvailable()) {
            return $this->tools->ocrPdf($content);
        }

        return $text;
    }

    private function plain(string $content): string
    {
        return mb_check_encoding($content, 'UTF-8') ? $content : mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }

    private function clean(string $text): string
    {
        $text = mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        $text = (string) preg_replace('/[^\P{C}\n\t]+/u', ' ', $text);
        $text = (string) preg_replace('/[ \t]+/', ' ', $text);

        return mb_strcut($text, 0, (int) config('processing.max_text_bytes', 2 * 1024 * 1024), 'UTF-8');
    }
}
