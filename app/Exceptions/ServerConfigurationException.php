<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Configuration du serveur incomplète (clés de chiffrement, extension PHP, dossier de stockage).
 *
 * Le message technique va au journal ; l'utilisateur reçoit une réponse 503 avec une raison
 * lisible, sans détail sensible. « php artisan ged:diagnostic » liste ce qu'il faut corriger.
 */
class ServerConfigurationException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
