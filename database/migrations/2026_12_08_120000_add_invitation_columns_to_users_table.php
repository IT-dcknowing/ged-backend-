<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invitations (08/12/2026) : suivi de l'e-mail des identifiants (en attente, envoyée, échec) et
 * date d'expiration du mot de passe temporaire. Colonnes ajoutées seulement : aucun compte existant
 * n'est modifié, un mot de passe temporaire déjà envoyé n'expire pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('temporary_password_expires_at')->nullable()->after('password_changed_at');
            $table->string('invitation_status', 20)->nullable()->after('temporary_password_expires_at');
            $table->timestamp('invitation_sent_at')->nullable()->after('invitation_status');
            $table->string('invitation_error', 40)->nullable()->after('invitation_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['temporary_password_expires_at', 'invitation_status', 'invitation_sent_at', 'invitation_error']);
        });
    }
};
