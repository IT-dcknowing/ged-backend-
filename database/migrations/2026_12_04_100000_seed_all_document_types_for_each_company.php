<?php

use App\Models\Company;
use App\Services\Organisation\DocumentReferentialService;
use Illuminate\Database\Migrations\Migration;

/**
 * 04/12/2026 : chaque organisation reçoit les types de documents de la plateforme qui ont un dossier
 * de rangement dans son arborescence. Rien n'est supprimé ni modifié : seuls les types manquants
 * sont ajoutés (opération rejouable).
 */
return new class extends Migration
{
    public function up(): void
    {
        $referential = app(DocumentReferentialService::class);

        Company::query()->orderBy('id')->pluck('id')->each(fn ($id) => $referential->seedForCompany((int) $id));
    }

    public function down(): void
    {
        // Types ajoutés conservés : des documents peuvent déjà les utiliser.
    }
};
