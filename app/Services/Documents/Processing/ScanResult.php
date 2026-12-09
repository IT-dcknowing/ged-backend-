<?php

namespace App\Services\Documents\Processing;

/**
 * Résultat d'une analyse antivirus (décision T1).
 */
final class ScanResult
{
    public const CLEAN = 'sain';

    public const INFECTED = 'infecte';

    public const NOT_SCANNED = 'non_analyse';

    private function __construct(
        public readonly string $status,
        public readonly ?string $signature = null,
        public readonly ?string $error = null,
    ) {}

    public static function clean(): self
    {
        return new self(self::CLEAN);
    }

    public static function infected(string $signature): self
    {
        return new self(self::INFECTED, mb_substr($signature, 0, 120));
    }

    public static function unavailable(string $error): self
    {
        return new self(self::NOT_SCANNED, null, mb_substr($error, 0, 200));
    }

    public function isInfected(): bool
    {
        return $this->status === self::INFECTED;
    }

    /**
     * Le fichier doit-il être retenu (ni affiché, ni téléchargé) ? Un fichier infecté l'est
     * toujours ; un fichier « non analysé » l'est quand l'antivirus est obligatoire
     * (processing.clamav.required, audit de sécurité du 09/12/2026), jusqu'à sa réanalyse.
     */
    public static function withheld(?string $status): bool
    {
        return $status === self::INFECTED
            || ($status === self::NOT_SCANNED && (bool) config('processing.clamav.required', false));
    }
}
