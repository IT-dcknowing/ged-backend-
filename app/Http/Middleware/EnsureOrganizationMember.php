<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fonctions réservées aux comptes d'une organisation (04/12/2026).
 *
 * Le Super Administrateur administre la plateforme (organisations, comptes, groupes, journal) mais
 * n'intervient pas dans le travail des organisations : départements, clients, exercices annuels,
 * documents, dossiers, validations, paramètres. Masquer ses menus ne suffit pas : ces routes lui
 * sont refusées ici, même appelées directement.
 */
class EnsureOrganizationMember
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->company_id === null) {
            return response()->json([
                'message' => 'Cette fonction est réservée aux comptes d\'une organisation.',
                'code' => 'ORGANIZATION_REQUIRED',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
