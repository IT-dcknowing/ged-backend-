<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Identifiants de connexion envoyés au titulaire du compte (08/12/2026) : à la création du compte ou
 * après une réinitialisation par un administrateur. Le mot de passe n'est jamais affiché à
 * l'administrateur ni renvoyé par l'API : seul le titulaire le reçoit, par e-mail.
 *
 * Envoi immédiat, jamais mis en file d'attente : le mot de passe ne doit pas être enregistré dans la
 * table des tâches.
 */
class AccountCredentialsNotification extends Notification
{
    public const CREATED = 'created';

    public const RESET = 'reset';

    public function __construct(
        #[\SensitiveParameter] public readonly string $password,
        public readonly string $reason = self::CREATED,
        public readonly bool $mustChange = true,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function loginUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/connexion';
    }

    public function toMail(object $notifiable): MailMessage
    {
        // Identité de l'organisation du compte, jamais une organisation codée en dur.
        $company = $notifiable->company;
        $sender = $company?->displayName() ?? config('app.platform_name');

        $mail = (new MailMessage)
            ->subject($this->reason === self::RESET
                ? 'Nouveau mot de passe pour votre compte GED '.$sender
                : 'Vos identifiants de connexion à la GED '.$sender)
            ->greeting('Bonjour '.$notifiable->name.',')
            ->line($this->reason === self::RESET
                ? 'Un administrateur a réinitialisé le mot de passe de votre compte GED '.$sender.'. L\'ancien mot de passe n\'est plus valable.'
                : 'Un compte vient d\'être créé pour vous sur la GED '.$sender.'. Voici vos identifiants de connexion :')
            ->line('**Identifiant (adresse e-mail) :** '.self::code($notifiable->email))
            ->line('**Mot de passe'.($this->mustChange ? ' temporaire' : '').' :** '.self::code($this->password))
            ->action('Se connecter à la GED', $this->loginUrl())
            ->line('Pour vous connecter : ouvrez la page de connexion, saisissez votre adresse e-mail, puis copiez et collez le mot de passe ci-dessus.')
            ->line($this->mustChange
                ? 'À la première connexion, vous devrez choisir votre propre mot de passe (8 caractères au moins, avec une majuscule, une minuscule et un chiffre).'
                : 'Vous pourrez modifier ce mot de passe à tout moment depuis votre profil.')
            ->line('Ne communiquez jamais ce mot de passe. Si vous n\'attendiez pas ce message, prévenez l\'administrateur de la GED.')
            ->salutation('GED '.$sender);

        // Fiche d'identité : raison sociale, immatriculation et coordonnées renseignées, en pied de message.
        foreach ($company?->identityLines() ?? [] as $line) {
            $mail->line($line);
        }

        return $mail;
    }

    /**
     * Valeur à copier, en police fixe. Les lignes du message sont échappées en HTML puis lues en
     * Markdown : une valeur contenant & < > " ' ou ` (mot de passe défini par le Super Administrateur)
     * est écrite en texte, ses signes Markdown neutralisés, pour s'afficher telle quelle.
     */
    private static function code(string $value): string
    {
        if (! preg_match('/[&<>"\'`]/', $value)) {
            return '`'.$value.'`';
        }

        return (string) preg_replace('/([\\\\`*_\[\]()#+\-.!|~{}])/', '\\\\$1', $value);
    }
}
