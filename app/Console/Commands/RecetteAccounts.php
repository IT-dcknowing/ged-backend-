<?php

namespace App\Console\Commands;

use App\Enums\AuditEvent;
use App\Models\User;
use App\Services\Security\AuditLogger;
use Database\Seeders\RecetteAccountsSeeder;
use Illuminate\Console\Command;

/**
 * Comptes de recette sur un serveur de TEST en ligne (03/12/2026).
 *
 * Mêmes 15 comptes que RecetteAccountsSeeder (Super Administrateur de recette, 7 rôles dans le
 * cabinet DC-KNOWING, 7 rôles dans ENTREPRISE RECETTE), mais avec des mots de passe ALÉATOIRES :
 * les mots de passe connus du poste local ne doivent jamais exister sur un serveur accessible
 * depuis Internet.
 *
 * - Les mots de passe sont affichés une seule fois dans le terminal et ne sont enregistrés nulle part.
 * - Chaque exécution en génère de nouveaux (les précédents cessent de fonctionner).
 * - Confirmation obligatoire ; --force pour un terminal non interactif.
 * - Chaque compte créé ou remis à zéro est inscrit au journal d'audit.
 *
 * Usage (terminal du serveur, dans le dossier de l'API) : php artisan ged:recette-comptes
 */
class RecetteAccounts extends Command
{
    protected $signature = 'ged:recette-comptes {--force : Ne pas demander de confirmation}';

    protected $description = 'Crée ou remet à zéro les comptes de recette (tous les rôles) avec des mots de passe aléatoires';

    public function handle(AuditLogger $audit): int
    {
        // Audit de sécurité (09/12/2026) : 15 comptes, dont un Super Administrateur, ne doivent pas
        // pouvoir apparaître par erreur sur une plateforme de production.
        if ($this->laravel->isProduction() && ! config('app.recette_accounts_allowed')) {
            $this->components->error('Commande refusée en production (APP_ENV=production) : aucun compte créé.');
            $this->line('  Sur un serveur qui sert uniquement aux tests, ajoutez GED_RECETTE_ACCOUNTS_ALLOWED=true au .env,');
            $this->line('  lancez « php artisan config:clear », puis relancez la commande.');

            return self::FAILURE;
        }

        $this->components->warn('Serveur de TEST uniquement : ne lancez pas cette commande sur une plateforme utilisée par de vrais clients.');
        $this->line('  Comptes @'.RecetteAccountsSeeder::DOMAIN.' : 1 Super Administrateur de recette, 7 rôles dans le cabinet');
        $this->line('  DC-KNOWING (code DCK, créé s\'il n\'existe pas) et 7 rôles dans ENTREPRISE RECETTE (code '.RecetteAccountsSeeder::ENTERPRISE_CODE.').');
        $this->line('  De nouveaux mots de passe aléatoires sont générés à chaque exécution.');
        $this->newLine();

        if (! $this->option('force') && ! $this->confirm('Créer ou remettre à zéro ces comptes ?', false)) {
            $this->components->info('Annulé : aucun compte modifié.');

            return self::SUCCESS;
        }

        $seeder = new RecetteAccountsSeeder;
        $seeder->randomPasswords = true;
        $seeder->allowAnyEnvironment = true;
        $seeder->setContainer($this->laravel)->__invoke();

        foreach ($seeder->accounts as $account) {
            $audit->log(
                $account['created'] ? AuditEvent::UserCreated : AuditEvent::UserPasswordReset,
                true,
                User::withoutGlobalScopes()->find($account['id']),
                details: ['via' => 'console', 'commande' => 'ged:recette-comptes'],
            );
        }

        $this->table(['Organisation', 'Rôle', 'Adresse e-mail', 'Mot de passe'], array_map(
            fn (array $a) => [$a['organisation'], $a['role'], $a['email'], $a['password']],
            $seeder->accounts,
        ));

        $this->components->warn('Notez ces mots de passe maintenant : ils ne sont enregistrés nulle part et ne seront plus affichés.');
        $this->line('  Relancer la commande génère de nouveaux mots de passe.');

        return self::SUCCESS;
    }
}
