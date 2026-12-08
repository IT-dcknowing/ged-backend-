<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditEvent;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Security\AuditLogger;
use App\Services\Security\ProfilePhotoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Mon profil (08/12/2026) : informations du compte, photo, sessions ouvertes et dernières connexions.
 * Chacun ne modifie que son propre profil ; le nom, l'adresse e-mail, le rôle et le département
 * restent gérés par l'administrateur.
 */
class ProfileController extends Controller
{
    /** Dernières connexions affichées. */
    private const LOGINS = 10;

    public function __construct(
        private readonly ProfilePhotoService $photos,
        private readonly AuditLogger $audit,
    ) {}

    public function update(Request $request): UserResource
    {
        $data = $request->validate([
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^\+?[0-9 ().-]{6,30}$/'],
            'job_title' => ['nullable', 'string', 'max:120'],
        ], [
            'phone.regex' => 'Numéro de téléphone invalide : chiffres, espaces et « + » seulement.',
            'phone.max' => 'Le numéro contient 30 caractères au plus.',
            'job_title.max' => 'La fonction contient 120 caractères au plus.',
        ]);

        $user = $request->user();
        $next = [
            'phone' => filled($data['phone'] ?? null) ? trim((string) $data['phone']) : null,
            'job_title' => filled($data['job_title'] ?? null) ? trim((string) preg_replace('/\s+/', ' ', (string) $data['job_title'])) : null,
        ];
        $before = ['phone' => $user->phone, 'job_title' => $user->job_title];
        $changes = array_filter($next, fn ($value, $key) => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH);

        if ($changes !== []) {
            $user->forceFill($next)->save();
            $this->audit->log(AuditEvent::ProfileUpdated, true, $user, details: [
                'before' => array_intersect_key($before, $changes),
                'after' => $changes,
            ], actor: $user);
        }

        return (new UserResource($user->load('department')))->additional(['message' => 'Profil enregistré.']);
    }

    public function storePhoto(Request $request): UserResource
    {
        $request->validate([
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [
            'photo.required' => 'Choisissez une photo.',
            'photo.mimes' => 'Formats acceptés : JPG, PNG ou WebP.',
            'photo.max' => 'La photo dépasse 2 Mo.',
        ]);

        $user = $this->photos->store($request->user(), $request->file('photo'));

        return (new UserResource($user->load('department')))->additional(['message' => 'Photo de profil enregistrée.']);
    }

    public function destroyPhoto(Request $request): UserResource
    {
        $user = $this->photos->remove($request->user());

        return (new UserResource($user->load('department')))->additional(['message' => 'Photo de profil retirée.']);
    }

    /**
     * Photo d'un compte : visible par le titulaire et par les comptes de la même organisation.
     */
    public function photo(Request $request, int $owner): Response
    {
        $viewer = $request->user();
        $owner = User::query()->find($owner);

        $allowed = $owner !== null && ($owner->is($viewer) || ($owner->company_id !== null && $owner->company_id === $viewer->company_id));

        if (! $allowed || $owner->photo_path === null || ! Storage::disk('local')->exists($owner->photo_path)) {
            throw new NotFoundHttpException('Photo introuvable.');
        }

        $path = $owner->photo_path;

        return response((string) Storage::disk('local')->get($path), 200, [
            'Content-Type' => str_ends_with($path, '.webp') ? 'image/webp' : 'image/jpeg',
            // L'adresse change avec la photo (paramètre v) : le navigateur la garde en cache.
            'Cache-Control' => 'private, max-age=604800, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Sessions ouvertes du compte : appareil, navigateur, adresse IP, dernière activité. Jamais
     * l'identifiant de session (il vaut le cookie) : une empreinte sert à fermer une session.
     */
    public function sessions(Request $request): JsonResponse
    {
        if (config('session.driver') !== 'database') {
            return response()->json(['data' => [], 'available' => false]);
        }

        $current = $request->hasSession() ? $request->session()->getId() : null;
        $rows = DB::table(config('session.table', 'sessions'))
            ->where('user_id', $request->user()->id)
            ->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity']);

        return response()->json([
            'available' => true,
            'data' => $rows->map(fn ($row) => [
                'key' => self::sessionKey((string) $row->id),
                'current' => $row->id === $current,
                'device' => self::device($row->user_agent),
                'ip' => $row->ip_address,
                'last_activity' => now()->setTimestamp((int) $row->last_activity)->toIso8601String(),
            ])->values(),
        ]);
    }

    /**
     * Ferme une autre session (key) ou toutes les autres (sans key). La session en cours reste ouverte.
     */
    public function closeSessions(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['nullable', 'string', 'size:64']]);
        $user = $request->user();
        $current = $request->hasSession() ? $request->session()->getId() : null;

        $query = DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)
            ->when($current, fn ($q) => $q->where('id', '!=', $current));

        $ids = $query->pluck('id')
            ->filter(fn ($id) => empty($data['key']) || hash_equals(self::sessionKey((string) $id), (string) $data['key']))
            ->values();

        $closed = $ids->isEmpty() ? 0 : DB::table(config('session.table', 'sessions'))->whereIn('id', $ids)->delete();

        if ($closed > 0) {
            $this->audit->log(AuditEvent::SessionsClosed, true, $user, details: ['sessions' => $closed], actor: $user);
        }

        return response()->json([
            'closed' => $closed,
            'message' => $closed === 0 ? 'Aucune autre session ouverte.' : ($closed === 1 ? 'Session fermée.' : $closed.' sessions fermées.'),
        ]);
    }

    /**
     * Dernières connexions au compte, réussies ou échouées, pour repérer un accès inhabituel.
     */
    public function logins(Request $request): JsonResponse
    {
        $user = $request->user();
        $logs = AuditLog::query()
            ->whereIn('event', [AuditEvent::LoginSucceeded->value, AuditEvent::LoginFailed->value])
            ->where(fn ($q) => $q->where('user_id', $user->id)->orWhere('email', $user->email))
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->limit(self::LOGINS)
            ->get(['id', 'event', 'result', 'ip', 'user_agent', 'occurred_at']);

        return response()->json([
            'data' => $logs->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'success' => $log->result === 'success',
                'ip' => $log->ip,
                'device' => self::device($log->user_agent),
                'at' => $log->occurred_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    private static function sessionKey(string $id): string
    {
        return hash_hmac('sha256', $id, (string) config('app.key'));
    }

    /** « Chrome sur Windows », « Safari sur iPhone »… d'après l'agent utilisateur. */
    public static function device(?string $agent): string
    {
        $agent = (string) $agent;

        if ($agent === '') {
            return 'Appareil inconnu';
        }

        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'Navigateur',
        };

        $system = match (true) {
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') || str_contains($agent, 'Macintosh') => 'Mac',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $system ? $browser.' sur '.$system : $browser;
    }
}
