<?php

namespace App\Notifications;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Invitation : identifiants de connexion envoyés au titulaire du compte (08/12/2026), à la création
 * du compte ou à « Renvoyer l'invitation ». Le mot de passe n'est jamais affiché à l'administrateur
 * ni renvoyé par l'API : seul le titulaire le reçoit, par e-mail.
 *
 * Message HTML responsive aux couleurs de la GED (logo de l'organisation intégré au message s'il
 * existe), avec une version texte. Envoi immédiat, jamais mis en file d'attente : le mot de passe ne
 * doit pas être enregistré dans la table des tâches.
 */
class AccountCredentialsNotification extends Notification
{
    public const CREATED = 'created';

    public const RESET = 'reset';

    /** Formats de logo lus par les messageries courantes (le WebP ne l'est pas partout). */
    private const LOGO_TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'];

    /** Largeur du logo intégré (pixels) : deux fois sa largeur affichée, net sur un écran haute densité. */
    private const LOGO_WIDTH = 160;

    public function __construct(
        #[\SensitiveParameter] public readonly string $password,
        public readonly string $reason = self::CREATED,
        public readonly bool $mustChange = true,
        public readonly ?CarbonInterface $expiresAt = null,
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
        $company = $notifiable instanceof User ? $notifiable->company : null;
        $sender = $company?->displayName() ?? (string) config('app.platform_name');
        $platform = 'GED '.$sender;
        $expires = $this->expiresAt?->copy()->setTimezone((string) config('app.timezone'));

        return (new MailMessage)
            ->subject($this->reason === self::RESET
                ? 'Votre nouveau mot de passe temporaire pour la '.$platform
                : 'Bienvenue sur la '.$platform.' : vos identifiants de connexion')
            ->view(['emails.account-invitation', 'emails.account-invitation-text'], [
                'platform' => $platform,
                'name' => (string) $notifiable->name,
                'email' => (string) $notifiable->email,
                'password' => $this->password,
                'reset' => $this->reason === self::RESET,
                'mustChange' => $this->mustChange,
                'expires' => $expires ? $expires->format('d/m/Y').' à '.$expires->format('H:i') : null,
                'loginUrl' => $this->loginUrl(),
                'identity' => $company?->identityLines() ?? [],
                'logo' => $this->logo($company?->logo_path),
                // Logo officiel de la GED (09/12/2026), affiché quand l'organisation n'a pas de logo.
                'appLogo' => self::appLogo(),
            ]);
    }

    /**
     * Icône officielle de la GED (resources/brand), intégrée au message.
     *
     * @return array{data: string, name: string, mime: string}|null
     */
    private static function appLogo(): ?array
    {
        $path = resource_path('brand/ged-icon-96.png');

        return is_file($path) ? ['data' => (string) file_get_contents($path), 'name' => 'ged.png', 'mime' => 'image/png'] : null;
    }

    /**
     * Logo de l'organisation (disque privé), intégré au message ; null s'il n'existe pas ou si son
     * format n'est pas lu par les messageries.
     *
     * @return array{data: string, name: string, mime: string}|null
     */
    private function logo(?string $path): ?array
    {
        if (! $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        $disk = Storage::disk('local');
        // Logo réduit une seule fois puis réutilisé (08/12/2026) : plusieurs secondes gagnées par envoi.
        // Clé liée au fichier : un nouveau logo est réduit à son premier envoi.
        $key = 'mail-logo:'.sha1($path.'|'.$disk->lastModified($path).'|'.$disk->size($path).'|'.self::LOGO_WIDTH);
        $cached = Cache::remember($key, now()->addDays(30), function () use ($disk, $path) {
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $data = (string) $disk->get($path);

            // Réduit (message léger) et converti en PNG (le WebP n'est pas lu partout) quand le serveur
            // le permet ; sinon PNG ou JPEG tels quels, et pas de logo WebP (l'en-tête garde le nom).
            $logo = self::thumbnail($data)
                ?? (isset(self::LOGO_TYPES[$extension]) ? ['data' => $data, 'name' => 'logo.'.$extension, 'mime' => self::LOGO_TYPES[$extension]] : null);

            // Base64 : le cache peut être une table de base de données (texte).
            return $logo === null ? false : ['data' => base64_encode($logo['data'])] + $logo;
        });

        return is_array($cached) ? ['data' => (string) base64_decode($cached['data'], true)] + $cached : null;
    }

    /**
     * Logo réduit à LOGO_WIDTH pixels de large au plus, en PNG (transparence conservée).
     *
     * @return array{data: string, name: string, mime: string}|null
     */
    private static function thumbnail(string $data): ?array
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagepng')) {
            return null;
        }

        $source = @imagecreatefromstring($data);

        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, self::LOGO_WIDTH / max(1, $width));
        $image = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 255, 255, 127));
        imagecopyresampled($image, $source, 0, 0, 0, 0, imagesx($image), imagesy($image), $width, $height);

        ob_start();
        imagepng($image, null, 9);
        $png = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($image);

        return $png !== '' ? ['data' => $png, 'name' => 'logo.png', 'mime' => 'image/png'] : null;
    }
}
