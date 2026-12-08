<?php

namespace App\Services\Security;

use App\Enums\AuditEvent;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Photo de profil (08/12/2026). L'image reçue n'est jamais conservée telle quelle : elle est décodée
 * puis réencodée par le serveur (carré de SIZE pixels, WebP, ou JPEG à défaut). Les métadonnées
 * (position GPS, appareil) disparaissent et un fichier piégé déguisé en image est refusé.
 * Stockée sur le disque privé ; servie seulement aux comptes connectés de la même organisation.
 */
class ProfilePhotoService
{
    public const SIZE = 256;

    /** Dimensions maximales acceptées à l'entrée (protection mémoire). */
    private const MAX_INPUT_PIXELS = 6000;

    public function __construct(private readonly AuditLogger $audit) {}

    public function store(User $user, UploadedFile $file): User
    {
        $data = (string) file_get_contents((string) $file->getRealPath());
        $size = @getimagesizefromstring($data);

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw ValidationException::withMessages(['photo' => 'Ce fichier n\'est pas une image lisible.']);
        }

        if ($size[0] > self::MAX_INPUT_PIXELS || $size[1] > self::MAX_INPUT_PIXELS) {
            throw ValidationException::withMessages(['photo' => 'Image trop grande : '.self::MAX_INPUT_PIXELS.' pixels de côté au plus.']);
        }

        $source = @imagecreatefromstring($data);

        if ($source === false) {
            throw ValidationException::withMessages(['photo' => 'Ce fichier n\'est pas une image lisible.']);
        }

        // Carré centré, réduit à SIZE pixels.
        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);
        $image = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagecopyresampled($image, $source, 0, 0, (int) (($width - $side) / 2), (int) (($height - $side) / 2), self::SIZE, self::SIZE, $side, $side);

        ob_start();
        $webp = function_exists('imagewebp') && imagewebp($image, null, 82);

        if (! $webp) {
            imagejpeg($image, null, 85);
        }
        $encoded = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($image);

        if ($encoded === '') {
            throw ValidationException::withMessages(['photo' => 'La photo n\'a pas pu être enregistrée.']);
        }

        $path = 'photos/'.($user->company_id ?? 'plateforme').'/'.Str::uuid()->toString().($webp ? '.webp' : '.jpg');
        Storage::disk('local')->put($path, $encoded);

        $previous = $user->photo_path;
        $user->forceFill(['photo_path' => $path])->save();

        // Ancienne photo supprimée une fois l'enregistrement validé.
        if ($previous) {
            DB::afterCommit(fn () => Storage::disk('local')->delete($previous));
        }

        $this->audit->log(AuditEvent::ProfilePhotoUpdated, true, $user, actor: $user);

        return $user;
    }

    public function remove(User $user): User
    {
        if ($user->photo_path === null) {
            return $user;
        }

        $path = $user->photo_path;
        $user->forceFill(['photo_path' => null])->save();
        DB::afterCommit(fn () => Storage::disk('local')->delete($path));
        $this->audit->log(AuditEvent::ProfilePhotoRemoved, true, $user, actor: $user);

        return $user;
    }
}
