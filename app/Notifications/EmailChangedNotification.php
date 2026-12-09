<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Avertissement envoyé à l'ANCIENNE adresse quand l'adresse de connexion d'un compte change
 * (audit de sécurité du 09/12/2026) : le titulaire est prévenu si quelqu'un tente de prendre
 * son compte en détournant les messages (mot de passe temporaire, réinitialisation).
 */
class EmailChangedNotification extends Notification
{
    public function __construct(
        private readonly User $user,
        private readonly string $newEmail,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $company = $this->user->company;
        $sender = $company?->displayName() ?? config('app.platform_name');

        $mail = (new MailMessage)
            ->subject('Adresse de connexion modifiée sur la GED '.$sender)
            ->greeting('Bonjour '.$this->user->name.',')
            ->line('L\'adresse de connexion de votre compte GED '.$sender.' vient d\'être remplacée par '.self::mask($this->newEmail).'.')
            ->line('Vos sessions ouvertes ont été fermées. Les prochains messages du compte (mot de passe, invitation) seront envoyés à la nouvelle adresse.')
            ->line('Si vous n\'êtes pas à l\'origine de ce changement, prévenez immédiatement l\'administrateur de la GED.')
            ->salutation('GED '.$sender);

        foreach ($company?->identityLines() ?? [] as $line) {
            $mail->line($line);
        }

        return $mail;
    }

    /** Nouvelle adresse partiellement masquée : reconnaissable sans être entièrement divulguée. */
    public static function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $visible = mb_substr($local, 0, min(2, mb_strlen($local)));

        return $visible.str_repeat('•', max(1, mb_strlen($local) - mb_strlen($visible))).'@'.$domain;
    }
}
