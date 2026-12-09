<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Audit de sécurité (09/12/2026) : le verrouillage est compté par adresse e-mail ET par
     * adresse IP, avec un plafond global plus haut par adresse. Les compteurs d'une même
     * adresse partagent l'empreinte du compte, pour les retrouver (déverrouillage, liste).
     * Migration additive : les lignes existantes sont conservées et rattachées à leur compte.
     */
    public function up(): void
    {
        Schema::table('login_lockouts', function (Blueprint $table) {
            $table->char('account_hash', 64)->nullable()->after('email_hash')->index();
        });

        DB::table('login_lockouts')->whereNull('account_hash')->update(['account_hash' => DB::raw('email_hash')]);
    }

    public function down(): void
    {
        Schema::table('login_lockouts', function (Blueprint $table) {
            $table->dropIndex(['account_hash']);
            $table->dropColumn('account_hash');
        });
    }
};
