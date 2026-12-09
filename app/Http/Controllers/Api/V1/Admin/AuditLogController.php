<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AuditEvent;
use App\Http\Controllers\Controller;
use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use App\Services\Security\AuditLogger;
use App\Support\AuditLogPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Journal d'activité (maquette : vJournal), permission journal.view. Lecture seule.
 *
 * Un compte de compagnie ne lit que le journal de sa compagnie ; le Super Administrateur de la
 * plateforme lit tout le journal, avec un filtre facultatif par compagnie (étape A).
 */
class AuditLogController extends Controller
{
    /** Nombre maximal de lignes d'un export CSV. */
    public const EXPORT_LIMIT = 10000;

    public function index(Request $request): AnonymousResourceCollection
    {
        $logs = $this->query($request)
            ->with(['user:id,name,email', 'actor:id,name,email'])
            ->paginate(50)
            ->withQueryString();

        return AuditLogResource::collection($logs);
    }

    /**
     * Listes des filtres : actions (par catégorie), utilisateurs et, pour la plateforme, compagnies.
     */
    public function options(Request $request): JsonResponse
    {
        $user = $request->user();

        $events = collect(AuditEvent::cases())->map(fn (AuditEvent $event) => [
            'key' => $event->value,
            'label' => $event->label(),
            'category' => AuditLogPresenter::category($event),
        ])->sortBy('label', SORT_LOCALE_STRING)->values();

        $users = User::query()
            ->when(! $user->isPlatformAccount(), fn ($q) => $q->where('company_id', $user->company_id))
            ->orderBy('name')
            ->limit(1000)
            ->get(['id', 'name', 'email']);

        return response()->json([
            'categories' => collect(AuditLogPresenter::CATEGORIES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'events' => $events,
            'users' => $users,
            'companies' => $user->isPlatformAccount() ? Company::query()->orderBy('name')->get(['id', 'code', 'name']) : [],
            'export_limit' => self::EXPORT_LIMIT,
        ]);
    }

    /**
     * Export CSV des entrées filtrées (séparateur « ; », encodage UTF-8 lisible par Excel).
     * L'export est lui-même inscrit au journal.
     */
    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        // L'export porte sur les entrées existantes au moment de la demande, sans sa propre trace.
        $query = $this->query($request)->where('id', '<=', (int) AuditLog::query()->max('id'));
        $filters = array_filter($request->only(['event', 'category', 'result', 'user_id', 'email', 'from', 'to', 'company_id']), fn ($v) => filled($v));
        $total = (clone $query)->count();
        $count = min($total, self::EXPORT_LIMIT);

        $audit->log(AuditEvent::JournalExported, true, details: [
            'count' => $count,
            'truncated' => $total > self::EXPORT_LIMIT,
            'filters' => $filters ?: null,
        ], actor: $request->user());

        $query->with(['user:id,name,email', 'actor:id,name,email']);

        // Fiche d'identité (02/12/2026) : l'organisation du compte, ou celle filtrée par le Super Administrateur.
        $actor = $request->user();
        $company = $actor->company ?? ($request->filled('company_id') ? Company::query()->find((int) $request->input('company_id')) : null);
        $name = 'journal-activite_'.($company?->code ? $company->code.'_' : '').now()->format('Y-m-d_His').'.csv';
        $heading = [
            ['Journal d\'activité', $company?->legalName() ?? config('app.platform_name').' (toutes les organisations)'],
            ...($company ? array_map(fn (string $line) => ['', $line], array_slice($company->identityLines(), 1)) : []),
            ['Exporté le', now()->format('d/m/Y H:i'), 'par '.$actor->name],
            [],
        ];

        return response()->streamDownload(function () use ($query, $count, $heading, $actor) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($heading as $row) {
                fputcsv($out, array_map([self::class, 'cell'], $row), ';');
            }
            fputcsv($out, ['Horodatage', 'Utilisateur', 'E-mail', 'Catégorie', 'Action', 'Objet concerné', 'Résultat', 'Adresse IP', 'Détails'], ';');

            // Par paquets de 500, dans la limite de l'export.
            for ($offset = 0; $offset < $count; $offset += 500) {
                foreach ((clone $query)->offset($offset)->limit(min(500, $count - $offset))->get() as $log) {
                    $this->writeRow($out, $log, $actor);
                }
            }

            fclose($out);
        }, $name, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @param  resource  $out
     */
    private function writeRow($out, AuditLog $log, User $viewer): void
    {
        $actor = $log->actor ?? $log->user;
        // Audit de sécurité (09/12/2026) : mêmes masquages qu'à l'écran.
        $details = AuditLogPresenter::details($log, $viewer);

        fputcsv($out, array_map([self::class, 'cell'], [
            $log->occurred_at->format('d/m/Y H:i:s'),
            $actor?->name ?? '',
            $actor?->email ?? $log->email ?? '',
            AuditLogPresenter::CATEGORIES[AuditLogPresenter::category($log->event)],
            $log->event->label(),
            AuditLogPresenter::target($log, $viewer) ?? '',
            $log->result === 'success' ? 'Succès' : 'Échec',
            $log->ip ?? '',
            $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
        ]), ';');
    }

    /**
     * Neutralise une valeur qu'un tableur interpréterait comme une formule (nom de document, motif...).
     */
    public static function cell(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /**
     * Requête filtrée commune à la liste et à l'export, de la plus récente à la plus ancienne.
     *
     * @return Builder<AuditLog>
     */
    private function query(Request $request): Builder
    {
        $filters = $request->validate([
            'event' => ['nullable', Rule::enum(AuditEvent::class)],
            'category' => ['nullable', Rule::in(array_keys(AuditLogPresenter::CATEGORIES))],
            'result' => ['nullable', Rule::in(['success', 'failure'])],
            'user_id' => ['nullable', 'integer'],
            'email' => ['nullable', 'string', 'max:255'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'company_id' => ['nullable', 'integer'],
        ], [
            'to.after_or_equal' => 'La date de fin doit suivre la date de début.',
        ]);

        $user = $request->user();
        $category = $filters['category'] ?? null;

        return AuditLog::query()
            ->when(
                ! $user->isPlatformAccount(),
                fn ($q) => $q->where('company_id', $user->company_id),
                fn ($q) => $q->when($filters['company_id'] ?? null, fn ($q, $id) => $q->where('company_id', $id)),
            )
            ->when($filters['event'] ?? null, fn ($q, $event) => $q->where('event', $event))
            ->when($category, fn ($q) => $q->whereIn('event', collect(AuditEvent::cases())
                ->filter(fn (AuditEvent $e) => AuditLogPresenter::category($e) === $category)
                ->map(fn (AuditEvent $e) => $e->value)->values()->all()))
            ->when($filters['result'] ?? null, fn ($q, $result) => $q->where('result', $result))
            // Utilisateur : auteur de l'action ou compte concerné.
            ->when($filters['user_id'] ?? null, fn ($q, $id) => $q->where(fn ($q) => $q->where('actor_id', $id)->orWhere('user_id', $id)))
            ->when($filters['email'] ?? null, fn ($q, $email) => $q->where('email', 'like', '%'.mb_strtolower($email).'%'))
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('occurred_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('occurred_at', '<', now()->parse($to)->addDay()->startOfDay()))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');
    }
}
