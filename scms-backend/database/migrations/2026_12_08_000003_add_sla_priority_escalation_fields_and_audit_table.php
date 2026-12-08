<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Additive, non-destructive migration adding SLA-based effective priority
     * escalation columns to `concerns` (preserving `priority` and `ai_priority`
     * untouched) and creating the idempotent `concern_priority_escalations`
     * audit history table.
     */
    public function up(): void
    {
        if (Schema::hasTable('concerns')) {
            Schema::table('concerns', function (Blueprint $table) {
                if (!Schema::hasColumn('concerns', 'effective_priority')) {
                    $table->string('effective_priority', 20)->nullable()->after('priority');
                }
                if (!Schema::hasColumn('concerns', 'is_sla_priority_escalated')) {
                    $table->boolean('is_sla_priority_escalated')->default(false)->after('effective_priority');
                }
                if (!Schema::hasColumn('concerns', 'is_critical_sla_escalated')) {
                    $table->boolean('is_critical_sla_escalated')->default(false)->after('is_sla_priority_escalated');
                }
                if (!Schema::hasColumn('concerns', 'sla_priority_escalated_at')) {
                    $table->timestamp('sla_priority_escalated_at')->nullable()->after('is_critical_sla_escalated');
                }
                if (!Schema::hasColumn('concerns', 'sla_priority_escalation_reason')) {
                    $table->string('sla_priority_escalation_reason', 500)->nullable()->after('sla_priority_escalated_at');
                }
                if (!Schema::hasColumn('concerns', 'sla_priority_overdue_hours')) {
                    $table->decimal('sla_priority_overdue_hours', 8, 2)->nullable()->after('sla_priority_escalation_reason');
                }
                if (!Schema::hasColumn('concerns', 'sla_priority_escalation_stage')) {
                    $table->string('sla_priority_escalation_stage', 50)->nullable()->after('sla_priority_overdue_hours');
                }
            });
        }

        if (!Schema::hasTable('concern_priority_escalations')) {
            Schema::create('concern_priority_escalations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('concern_id');
                $table->dateTime('clock_cycle_started_at');
                $table->string('escalation_stage', 50);
                $table->string('original_priority', 20);
                $table->string('previous_effective_priority', 20);
                $table->string('new_effective_priority', 20);
                $table->boolean('is_critical_sla_escalated')->default(false);
                $table->boolean('is_automatic')->default(true);
                $table->decimal('overdue_hours', 8, 2);
                $table->dateTime('sla_deadline_at');
                $table->string('reason', 500);
                $table->dateTime('escalated_at');
                $table->timestamp('created_at')->nullable();

                $table->foreign('concern_id')
                    ->references('concern_id')
                    ->on('concerns')
                    ->cascadeOnDelete();

                $table->unique(
                    ['concern_id', 'clock_cycle_started_at', 'escalation_stage'],
                    'cpe_idempotent_stage_uq'
                );
                $table->index(['concern_id', 'escalated_at'], 'cpe_concern_escalated_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('concern_priority_escalations');

        if (Schema::hasTable('concerns')) {
            Schema::table('concerns', function (Blueprint $table) {
                $cols = array_values(array_filter([
                    'effective_priority',
                    'is_sla_priority_escalated',
                    'is_critical_sla_escalated',
                    'sla_priority_escalated_at',
                    'sla_priority_escalation_reason',
                    'sla_priority_overdue_hours',
                    'sla_priority_escalation_stage',
                ], fn (string $c) => Schema::hasColumn('concerns', $c)));

                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
