<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Valideurs choisis au dépôt (09/12/2026) : comptes désignés par le déposant pour la première étape
 * du circuit. Gardés sur le document : une nouvelle soumission (correction, nouvelle version) leur
 * revient. Colonne ajoutée seulement, aucune donnée modifiée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->json('designated_validators')->nullable()->after('validation_step_role');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('designated_validators');
        });
    }
};
