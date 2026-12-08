<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Creates normalized priority terminology and audit log tables scoped to
     * either an Academic Unit (managed by Dean) or an Operational Department
     * (managed by Department Staff).
     */
    public function up(): void
    {
        if (!Schema::hasTable('priority_terms')) {
            Schema::create('priority_terms', function (Blueprint $table) {
                $table->id();
                $table->string('term', 120);
                $table->string('normalized_term', 120);
                $table->string('issue_category', 100)->nullable();
                $table->string('recommended_priority', 20); // low | medium | high | critical
                $table->text('description')->nullable();
                $table->string('scope_type', 32); // academic_unit | department
                $table->foreignId('academic_unit_id')
                    ->nullable()
                    ->constrained('academic_units')
                    ->cascadeOnDelete();
                $table->foreignId('dept_id')
                    ->nullable()
                    ->constrained('departments')
                    ->cascadeOnDelete();
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->foreignId('updated_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->timestamps();

                $table->index(['scope_type', 'academic_unit_id', 'is_active'], 'pt_unit_scope_active_idx');
                $table->index(['scope_type', 'dept_id', 'is_active'], 'pt_dept_scope_active_idx');
                $table->index('normalized_term', 'pt_normalized_term_idx');
            });
        }

        if (!Schema::hasTable('priority_term_audit_logs')) {
            Schema::create('priority_term_audit_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('priority_term_id')
                    ->constrained('priority_terms')
                    ->cascadeOnDelete();
                $table->string('action', 40); // created | updated | activated | deactivated
                $table->foreignId('performed_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->string('performed_by_name', 150)->nullable();
                $table->string('performed_by_role', 40)->nullable();
                $table->json('old_values')->nullable();
                $table->json('new_values')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['priority_term_id', 'created_at'], 'pt_audit_term_created_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('priority_term_audit_logs');
        Schema::dropIfExists('priority_terms');
    }
};
