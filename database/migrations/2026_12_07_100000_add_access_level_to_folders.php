<?php

use App\Services\Organisation\DocumentReferentialService;
use App\Services\Organisation\FolderService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Confidentialité de l'espace interne (07/12/2026, série 2, points 5 et 9).
 *
 * Chaque rubrique interne porte un niveau d'accès, hérité par ses sous-dossiers :
 * - « tous » : tous les membres de l'organisation (Modèles, Documentation, Partagés avec tous,
 *   Services : chaque service n'y voit que son dossier) ;
 * - « restreint » : Direction, Administrateur, Responsable GED et comptes habilités nommément.
 * Les dossiers des clients ne sont pas concernés (null) : ils suivent les départements.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('folders', function (Blueprint $table) {
            $table->string('access_level', 12)->nullable()->after('permission');
        });

        // Rubriques du modèle ouvertes à tous ; toutes les autres rubriques internes sont restreintes.
        // Une rubrique ajoutée par un utilisateur était visible par toute la compagnie (décision D3) :
        // elle le reste.
        $open = ['cab/mod', 'cab/doc', 'cab/shr', 'cab/srv'];
        $rubrics = DB::table('folders')->where('space', 'cabinet')->whereNull('parent_id')->get(['id', 'company_id', 'path', 'model_key']);

        foreach ($rubrics as $rubric) {
            $level = $rubric->model_key === null || in_array($rubric->model_key, $open, true) ? 'tous' : 'restreint';
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $rubric->path);
            DB::table('folders')->where('company_id', $rubric->company_id)->where('space', 'cabinet')
                ->where(fn ($q) => $q->where('path', $rubric->path)->orWhereRaw("path like ? escape '!'", [$escaped.'/%']))
                ->update(['access_level' => $level]);
        }

        // Rubrique « Partagés avec tous » et son type de document, pour chaque organisation.
        app(FolderService::class)->ensureCabinetTree();
        $referential = app(DocumentReferentialService::class);
        DB::table('compagnies')->orderBy('id')->pluck('id')->each(fn ($id) => $referential->seedForCompany((int) $id));
    }

    public function down(): void
    {
        Schema::table('folders', function (Blueprint $table) {
            $table->dropColumn('access_level');
        });
    }
};
