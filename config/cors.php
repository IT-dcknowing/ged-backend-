<?php

/*
| CORS (04/12/2026). Sans ce fichier, Laravel appliquait sa configuration par défaut : toutes les
| origines (« * ») et sans cookies, ce qui ne fonctionne pas avec l'authentification par session.
|
| - Même domaine (installation cPanel : interface et API dans le même public_html) : aucune
|   requête CORS, ce réglage ne joue pas.
| - Interface sur un autre sous-domaine (ex. https://ged.dc-knowing.com vers
|   https://api-ged.dc-knowing.com) : son adresse exacte doit figurer dans CORS_ALLOWED_ORIGINS
|   (à défaut, FRONTEND_URL), avec SANCTUM_STATEFUL_DOMAINS et SESSION_DOMAIN (voir
|   docs/MISE_EN_PRODUCTION.md). Jamais « * » : les cookies de session ne sont envoyés qu'aux
|   origines listées.
*/

$origins = array_values(array_filter(array_map(
    fn (string $origin) => rtrim(trim($origin), '/'),
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', env('FRONTEND_URL', 'http://localhost:5173'))),
), fn (string $origin) => $origin !== '' && $origin !== '*'));

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $origins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Content-Type', 'X-Requested-With', 'X-XSRF-TOKEN', 'X-CSRF-TOKEN', 'X-GED-Background'],

    // Nom du fichier téléchargé, lisible par l'interface.
    'exposed_headers' => ['Content-Disposition'],

    // Réponse aux requêtes OPTIONS (preflight) gardée 2 heures par le navigateur.
    'max_age' => 7200,

    'supports_credentials' => true,
];
