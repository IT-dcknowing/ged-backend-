<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Circuits de validation réutilisables (07/12/2026, série 2, point 4) : un circuit est une suite
     * d'étapes ; chaque type documentaire soumis à validation suit un circuit. Le circuit est copié
     * dans le document au moment de la soumission (une modification ultérieure du circuit ne change
     * pas les documents déjà en cours).
     */
    public function up(): void
    {
        Schema::create('validation_circuits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('compagnies')->cascadeOnDelete();
            $table->string('name', 80);
            $table->boolean('is_default')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'name']);
        });

        Schema::create('validation_circuit_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('validation_circuit_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->string('label', 80);
            // perimeter : valideurs du périmètre ; department_manager : responsable du département ;
            // role : un rôle donné (approver_role).
            $table->string('approver_type', 20);
            $table->string('approver_role', 40)->nullable();
        });

        Schema::table('document_types', function (Blueprint $table) {
            $table->foreignId('validation_circuit_id')->nullable()->after('requires_validation')
                ->constrained('validation_circuits')->nullOnDelete();
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->json('validation_steps')->nullable()->after('reject_reason');
            $table->unsignedTinyInteger('validation_step')->nullable()->after('validation_steps');
            // Valideur effectif de l'étape en cours (après repli éventuel sur la Direction).
            $table->string('validation_step_type', 20)->nullable()->after('validation_step');
            $table->string('validation_step_role', 40)->nullable()->after('validation_step_type');
        });

        Schema::table('document_decisions', function (Blueprint $table) {
            $table->unsignedTinyInteger('step')->nullable()->after('action');
            $table->string('step_label', 80)->nullable()->after('step');
        });

        // Circuit par défaut de chaque organisation : une étape, les valideurs du périmètre (le
        // fonctionnement d'avant). Les types soumis à validation et les documents en cours s'y rattachent.
        $now = now();
        $step = ['label' => 'Validation', 'type' => 'perimeter', 'role' => null];

        foreach (DB::table('compagnies')->pluck('id') as $companyId) {
            $circuitId = DB::table('validation_circuits')->insertGetId([
                'company_id' => $companyId,
                'name' => 'Validation standard',
                'is_default' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('validation_circuit_steps')->insert([
                'validation_circuit_id' => $circuitId,
                'position' => 1,
                'label' => $step['label'],
                'approver_type' => $step['type'],
                'approver_role' => null,
            ]);
            DB::table('document_types')->where('company_id', $companyId)->where('requires_validation', true)
                ->update(['validation_circuit_id' => $circuitId]);
            DB::table('documents')->where('company_id', $companyId)->whereIn('status', ['attente', 'verification'])
                ->update([
                    'validation_steps' => json_encode([$step]),
                    'validation_step' => 1,
                    'validation_step_type' => 'perimeter',
                ]);
        }
    }

    public function down(): void
    {
        DB::table('documents')->where('status', 'correction')->update(['status' => 'rejete']);
        Schema::table('document_decisions', function (Blueprint $table) {
            $table->dropColumn(['step', 'step_label']);
        });
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn(['validation_steps', 'validation_step', 'validation_step_type', 'validation_step_role']);
        });
        Schema::table('document_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('validation_circuit_id');
        });
        Schema::dropIfExists('validation_circuit_steps');
        Schema::dropIfExists('validation_circuits');
    }
};
