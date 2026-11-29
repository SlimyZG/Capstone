<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Additive, non-destructive migration that extends `class_lists` with
     * student roster metadata (last_name, first_name, middle_initial, course,
     * year_level, academic_term) while keeping all existing rows and legacy
     * ID-only records valid.
     */
    public function up(): void
    {
        Schema::table('class_lists', function (Blueprint $table) {
            if (!Schema::hasColumn('class_lists', 'last_name')) {
                $table->string('last_name')->nullable()->after('academic_unit_id');
            }
            if (!Schema::hasColumn('class_lists', 'first_name')) {
                $table->string('first_name')->nullable()->after('last_name');
            }
            if (!Schema::hasColumn('class_lists', 'middle_initial')) {
                $table->string('middle_initial', 20)->nullable()->after('first_name');
            }
            if (!Schema::hasColumn('class_lists', 'course')) {
                $table->string('course', 50)->nullable()->after('middle_initial');
            }
            if (!Schema::hasColumn('class_lists', 'year_level')) {
                $table->unsignedTinyInteger('year_level')->nullable()->after('course');
            }
            if (!Schema::hasColumn('class_lists', 'academic_term')) {
                $table->string('academic_term', 100)->nullable()->after('year_level');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('class_lists', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['last_name', 'first_name', 'middle_initial', 'course', 'year_level', 'academic_term'],
                fn (string $col) => Schema::hasColumn('class_lists', $col)
            ));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
