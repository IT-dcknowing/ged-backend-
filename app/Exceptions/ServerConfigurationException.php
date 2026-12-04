<?php

namespace App\Exceptions;

use App\Services\Documents\Crypto\EnvKeyProvider;
use RuntimeException;
use Throwable;

/**
 * Configuration du serveur incomplète (clés de chiffrement, extension PHP, dossier de stockage).
 *
 * Le message technique va au journal ; l'utilisateur reçoit une réponse 503 avec un message
 * compréhensible, sans détail sensible. « php artisan ged:diagnostic » liste ce qu'il faut corriger.
 */
class ServerConfigurationException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Message montré à l'utilisateur : jamais de nom de variable, de chemin ni de valeur.
     */
    public function userMessage(): string
    {
        if ($this->reason === EnvKeyProvider::REASON) {
            return 'Une erreur est survenue lors de la sécurisation du document. Veuillez réessayer ou contacter l\'administrateur si le problème persiste.';
        }

        return 'L\'opération n\'a pas pu aboutir : '.$this->reason.'. Veuillez réessayer ou contacter l\'administrateur si le problème persiste.';
    }
}
