<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Profil (08/12/2026) : photo, téléphone et fonction, renseignés par le titulaire du compte.
 * Colonnes ajoutées, toutes facultatives ; rien n'est supprimé ni modifié.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('photo_path')->nullable()->after('email');
            $table->string('phone', 30)->nullable()->after('photo_path');
            $table->string('job_title', 120)->nullable()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['photo_path', 'phone', 'job_title']);
        });
    }
};
