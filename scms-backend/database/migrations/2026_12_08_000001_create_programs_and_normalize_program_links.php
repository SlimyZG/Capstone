<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Additive, non-destructive normalization migration:
     * 1. Creates the `programs` lookup table associated with `academic_units`.
     * 2. Adds nullable `program_id` foreign keys to `class_lists` and `users`
     *    without dropping or modifying existing columns, user IDs, passwords,
     *    or class-list records.
     * 3. Seeds the authoritative BSIT program for Computer Studies (if present)
     *    and safely backfills `program_id` for matching BSIT records.
     */
    public function up(): void
    {
        if (!Schema::hasTable('programs')) {
            Schema::create('programs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('academic_unit_id')
                    ->constrained('academic_units')
                    ->cascadeOnDelete();
                $table->string('code', 32)->unique();
                $table->string('name', 150);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['academic_unit_id', 'is_active'], 'programs_unit_active_idx');
            });
        }

        if (Schema::hasTable('class_lists') && !Schema::hasColumn('class_lists', 'program_id')) {
            Schema::table('class_lists', function (Blueprint $table) {
                $table->foreignId('program_id')
                    ->nullable()
                    ->after('academic_unit_id')
                    ->constrained('programs')
                    ->nullOnDelete();
            });
        }

        if (Schema::hasTable('users') && !Schema::hasColumn('users', 'program_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreignId('program_id')
                    ->nullable()
                    ->after('academic_unit_id')
                    ->constrained('programs')
                    ->nullOnDelete();
            });
        }

        // Safe, idempotent backfill for BSIT under Computer Studies (preserves all existing columns/values)
        $ccsUnit = DB::table('academic_units')
            ->whereRaw('LOWER(name) LIKE ?', ['%computer studies%'])
            ->orderBy('id')
            ->first();

        if ($ccsUnit) {
            $bsitProgram = DB::table('programs')->where('code', 'BSIT')->first();
            if (!$bsitProgram) {
                $now = now();
                $bsitId = DB::table('programs')->insertGetId([
                    'academic_unit_id' => $ccsUnit->id,
                    'code' => 'BSIT',
                    'name' => 'Bachelor of Science in Information Technology',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $bsitId = $bsitProgram->id;
            }

            // Backfill class_lists.program_id only where course = BSIT and program_id is currently NULL
            if (Schema::hasColumn('class_lists', 'course') && Schema::hasColumn('class_lists', 'program_id')) {
                DB::table('class_lists')
                    ->whereNull('program_id')
                    ->where('academic_unit_id', $ccsUnit->id)
                    ->whereRaw('UPPER(TRIM(course)) = ?', ['BSIT'])
                    ->update(['program_id' => $bsitId]);
            }

            // Backfill users.program_id for already-registered students whose class_lists record has BSIT
            if (Schema::hasColumn('users', 'program_id') && Schema::hasColumn('class_lists', 'program_id')) {
                $matchingStudentIds = DB::table('class_lists')
                    ->where('program_id', $bsitId)
                    ->pluck('student_id_number')
                    ->all();

                if (!empty($matchingStudentIds)) {
                    DB::table('users')
                        ->where('role', 'student')
                        ->whereNull('program_id')
                        ->where('academic_unit_id', $ccsUnit->id)
                        ->whereIn('student_id_number', $matchingStudentIds)
                        ->update(['program_id' => $bsitId]);
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'program_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropConstrainedForeignId('program_id');
            });
        }

        if (Schema::hasTable('class_lists') && Schema::hasColumn('class_lists', 'program_id')) {
            Schema::table('class_lists', function (Blueprint $table) {
                $table->dropConstrainedForeignId('program_id');
            });
        }

        Schema::dropIfExists('programs');
    }
};
