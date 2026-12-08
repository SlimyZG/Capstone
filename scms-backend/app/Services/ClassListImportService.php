<?php

namespace App\Services;

use App\Models\AcademicUnit;
use App\Models\ClassList;
use App\Models\User;
use DOMDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class ClassListImportService
{
    /**
     * Parse and preview a class list file (.xlsx, .csv, or .txt) without modifying the database.
     *
     * @param  string       $filePath
     * @param  string       $extension
     * @param  int          $academicUnitId
     * @param  string|null  $academicTerm
     * @param  string|null  $allowedCourse
     * @return array<string, mixed>
     */
    public function preview(
        string $filePath,
        string $extension,
        int $academicUnitId,
        ?string $academicTerm = null,
        ?string $allowedCourse = null
    ): array {
        $ext = strtolower(trim($extension, '. '));
        $parsed = $ext === 'xlsx'
            ? $this->parseXlsx($filePath)
            : $this->parseCsvOrTxt($filePath);

        $unit = AcademicUnit::find($academicUnitId);
        $isComputerStudiesUnit = $unit && (
            stripos($unit->name, 'Computer Studies') !== false
            || strcasecmp((string) ($unit->code ?? ''), 'CCS') === 0
        );

        // Default course filter to BSIT when importing the BSIT workbook into Computer Studies
        $effectiveAllowedCourse = $allowedCourse !== null && trim($allowedCourse) !== ''
            ? strtoupper(trim($allowedCourse))
            : null;

        $validNewRecords = [];
        $existingMatchingRecords = [];
        $wouldUpdateRecords = [];
        $duplicateRecords = [];
        $invalidRecords = [];
        $needsReviewRecords = [];
        $alreadyRegisteredCount = 0;

        // Pre-seed needs_review with any isolated review rows from a dedicated "Needs Review" worksheet
        foreach ($parsed['needs_review_sheet_rows'] as $reviewRow) {
            $needsReviewRecords[] = $reviewRow;
            $invalidRecords[] = $reviewRow;
        }

        $seenIdsInFile = [];

        // Fetch existing class list records and registered student users for comparison
        $existingClassLists = ClassList::all()->keyBy('student_id_number');
        $registeredStudents = User::where('role', 'student')
            ->whereNotNull('student_id_number')
            ->get(['id', 'name', 'email', 'student_id_number', 'academic_unit_id'])
            ->keyBy('student_id_number');

        $normalizedTerm = $academicTerm !== null && trim($academicTerm) !== ''
            ? trim($academicTerm)
            : null;

        foreach ($parsed['rows'] as $row) {
            $rowNumber = $row['row_number'];
            $rawId = trim((string) ($row['student_id_number'] ?? ''));
            $cleanId = preg_replace('/\.0+$/', '', $rawId);
            $lastName = $this->cleanText($row['last_name'] ?? null);
            $firstName = $this->cleanText($row['first_name'] ?? null);
            $middleInitial = $this->cleanMiddleInitial($row['middle_initial'] ?? null);
            $course = $this->cleanCourse($row['course'] ?? null);
            $yearLevel = $this->cleanYearLevel($row['year_level'] ?? null);

            $fullName = $this->buildFullName($firstName, $middleInitial, $lastName);
            $formalName = $this->buildFormalName($firstName, $middleInitial, $lastName);

            // 1. Validate 8-digit Student ID
            if (!preg_match('/^\d{8}$/', $cleanId)) {
                $entry = [
                    'row_number'        => $rowNumber,
                    'student_id_number' => $rawId,
                    'last_name'         => $lastName,
                    'first_name'        => $firstName,
                    'middle_initial'    => $middleInitial,
                    'full_name'         => $fullName,
                    'formal_name'       => $formalName,
                    'course'            => $course,
                    'year_level'        => $yearLevel,
                    'reason'            => 'Student ID does not match the required 8-digit numeric format.',
                ];
                $invalidRecords[] = $entry;
                $needsReviewRecords[] = $entry;
                continue;
            }

            // 2. Validate Course scope if course column is populated
            if ($effectiveAllowedCourse !== null && $course !== null && strcasecmp($course, $effectiveAllowedCourse) !== 0) {
                $entry = [
                    'row_number'        => $rowNumber,
                    'student_id_number' => $cleanId,
                    'last_name'         => $lastName,
                    'first_name'        => $firstName,
                    'middle_initial'    => $middleInitial,
                    'full_name'         => $fullName,
                    'formal_name'       => $formalName,
                    'course'            => $course,
                    'year_level'        => $yearLevel,
                    'reason'            => "Course '{$course}' does not match the selected '{$effectiveAllowedCourse}' filter.",
                ];
                $invalidRecords[] = $entry;
                $needsReviewRecords[] = $entry;
                continue;
            }

            if ($isComputerStudiesUnit && $course !== null && !in_array(strtoupper($course), ['BSIT', 'BSCS', 'ACT', 'CCS'], true)) {
                $entry = [
                    'row_number'        => $rowNumber,
                    'student_id_number' => $cleanId,
                    'last_name'         => $lastName,
                    'first_name'        => $firstName,
                    'middle_initial'    => $middleInitial,
                    'full_name'         => $fullName,
                    'formal_name'       => $formalName,
                    'course'            => $course,
                    'year_level'        => $yearLevel,
                    'reason'            => "Course '{$course}' does not belong to Computer Studies.",
                ];
                $invalidRecords[] = $entry;
                $needsReviewRecords[] = $entry;
                continue;
            }

            // 3. Check duplicate Student ID within the uploaded file itself
            if (isset($seenIdsInFile[$cleanId])) {
                $duplicateRecords[] = [
                    'row_number'        => $rowNumber,
                    'first_seen_row'    => $seenIdsInFile[$cleanId],
                    'student_id_number' => $cleanId,
                    'last_name'         => $lastName,
                    'first_name'        => $firstName,
                    'middle_initial'    => $middleInitial,
                    'full_name'         => $fullName,
                    'formal_name'       => $formalName,
                    'course'            => $course,
                    'year_level'        => $yearLevel,
                    'reason'            => "Duplicate Student ID in file (already appeared on row {$seenIdsInFile[$cleanId]}).",
                ];
                continue;
            }
            $seenIdsInFile[$cleanId] = $rowNumber;

            $registeredUser = $registeredStudents->get($cleanId);
            if ($registeredUser) {
                $alreadyRegisteredCount++;
            }

            /** @var ClassList|null $existing */
            $existing = $existingClassLists->get($cleanId);

            if ($existing) {
                // If already enrolled under a different academic unit, never overwrite; isolate for manual review
                if ((int) $existing->academic_unit_id !== $academicUnitId) {
                    $entry = [
                        'row_number'        => $rowNumber,
                        'student_id_number' => $cleanId,
                        'last_name'         => $lastName,
                        'first_name'        => $firstName,
                        'middle_initial'    => $middleInitial,
                        'full_name'         => $fullName,
                        'formal_name'       => $formalName,
                        'course'            => $course,
                        'year_level'        => $yearLevel,
                        'reason'            => 'Student ID is already registered in the class list of another Academic Unit.',
                    ];
                    $invalidRecords[] = $entry;
                    $needsReviewRecords[] = $entry;
                    continue;
                }

                $wouldUpdate = $this->checkWouldUpdate($existing, [
                    'last_name'      => $lastName,
                    'first_name'     => $firstName,
                    'middle_initial' => $middleInitial,
                    'course'         => $course,
                    'year_level'     => $yearLevel,
                    'academic_term'  => $normalizedTerm,
                ]);

                $matchRecord = [
                    'class_list_id'     => $existing->id,
                    'row_number'        => $rowNumber,
                    'student_id_number' => $cleanId,
                    'last_name'         => $lastName ?? $existing->last_name,
                    'first_name'        => $firstName ?? $existing->first_name,
                    'middle_initial'    => $middleInitial ?? $existing->middle_initial,
                    'full_name'         => $fullName ?? $existing->full_name,
                    'formal_name'       => $formalName ?? $existing->formal_name,
                    'course'            => $course ?? $existing->course,
                    'year_level'        => $yearLevel ?? $existing->year_level,
                    'academic_term'     => $normalizedTerm ?? $existing->academic_term,
                    'is_registered'     => $registeredUser !== null,
                    'registered_user_id'=> $registeredUser?->id,
                    'would_update'      => $wouldUpdate,
                ];

                $existingMatchingRecords[] = $matchRecord;
                if ($wouldUpdate) {
                    $wouldUpdateRecords[] = $matchRecord;
                }
                continue;
            }

            $validNewRecords[] = [
                'row_number'         => $rowNumber,
                'student_id_number'  => $cleanId,
                'last_name'          => $lastName,
                'first_name'         => $firstName,
                'middle_initial'     => $middleInitial,
                'full_name'          => $fullName,
                'formal_name'        => $formalName,
                'course'             => $course,
                'year_level'         => $yearLevel,
                'academic_term'      => $normalizedTerm,
                'is_registered'      => $registeredUser !== null,
                'registered_user_id' => $registeredUser?->id,
            ];
        }

        return [
            'file_format'                         => $ext,
            'is_multi_column_roster'              => $parsed['is_multi_column_roster'],
            'academic_unit_id'                    => $academicUnitId,
            'academic_unit_name'                  => $unit?->name,
            'academic_term'                       => $normalizedTerm,
            'requires_term_confirmation'          => true,
            'source_notes'                        => $parsed['source_notes'],
            'total_rows_scanned'                  => count($parsed['rows']) + count($parsed['needs_review_sheet_rows']),
            'valid_new_count'                     => count($validNewRecords),
            'existing_matching_count'             => count($existingMatchingRecords),
            'would_update_count'                  => count($wouldUpdateRecords),
            'already_registered_matches_count'    => $alreadyRegisteredCount,
            'duplicate_count'                     => count($duplicateRecords),
            'invalid_count'                       => count($invalidRecords),
            'needs_review_count'                  => count($needsReviewRecords),
            'valid_new_records'                   => $validNewRecords,
            'existing_matching_records'           => $existingMatchingRecords,
            'would_update_records'                => $wouldUpdateRecords,
            'duplicate_records'                   => $duplicateRecords,
            'invalid_records'                     => $invalidRecords,
            'needs_review_records'                => $needsReviewRecords,
        ];
    }

    /**
     * Execute a transactional, non-destructive import of a class list file.
     *
     * Rules:
     * - Requires explicit academic_term and confirm_term=true for multi-column/XLSX rosters (or when confirm_term is enforced).
     * - Never deletes, truncates, or resets existing class_lists, users, concerns, messages, or notifications.
     * - Never auto-creates user accounts.
     * - Updates only roster metadata on existing matching class_lists records while preserving their primary key ID.
     *
     * @param  string       $filePath
     * @param  string       $extension
     * @param  int          $academicUnitId
     * @param  string|null  $academicTerm
     * @param  bool         $confirmTerm
     * @param  string|null  $allowedCourse
     * @param  bool         $requireTermConfirmation
     * @return array<string, mixed>
     */
    public function import(
        string $filePath,
        string $extension,
        int $academicUnitId,
        ?string $academicTerm = null,
        bool $confirmTerm = false,
        ?string $allowedCourse = null,
        bool $requireTermConfirmation = true
    ): array {
        $preview = $this->preview($filePath, $extension, $academicUnitId, $academicTerm, $allowedCourse);

        $normalizedTerm = $academicTerm !== null ? trim($academicTerm) : '';
        if ($requireTermConfirmation) {
            $errors = [];
            if ($normalizedTerm === '') {
                $errors['academic_term'] = [
                    'Academic term confirmation is required before importing the class list roster. Please specify and confirm the active academic term.',
                ];
            }
            if (!$confirmTerm) {
                $errors['confirm_term'] = [
                    'You must explicitly confirm the active academic term before importing the class list roster.',
                ];
            }
            if (!empty($errors)) {
                throw ValidationException::withMessages($errors);
            }
        }

        $addedCount = 0;
        $updatedCount = 0;
        $unchangedExistingCount = 0;

        DB::transaction(function () use (
            $preview,
            $academicUnitId,
            $normalizedTerm,
            &$addedCount,
            &$updatedCount,
            &$unchangedExistingCount
        ) {
            $unitProgramsByCode = \App\Models\Program::where('academic_unit_id', $academicUnitId)
                ->where('is_active', true)
                ->get()
                ->keyBy(fn ($p) => strtoupper(trim((string) $p->code)));

            // 1. Insert valid new class-list records (never creates User accounts)
            foreach ($preview['valid_new_records'] as $newRow) {
                $courseCode = $newRow['course'] ? strtoupper(trim((string) $newRow['course'])) : null;
                $matchedProgram = $courseCode ? $unitProgramsByCode->get($courseCode) : null;

                ClassList::create([
                    'student_id_number' => $newRow['student_id_number'],
                    'academic_unit_id'  => $academicUnitId,
                    'program_id'        => $matchedProgram?->id,
                    'last_name'         => $newRow['last_name'],
                    'first_name'        => $newRow['first_name'],
                    'middle_initial'    => $newRow['middle_initial'],
                    'course'            => $newRow['course'],
                    'year_level'        => $newRow['year_level'],
                    'academic_term'     => $normalizedTerm !== '' ? $normalizedTerm : ($newRow['academic_term'] ?? null),
                ]);
                $addedCount++;
            }

            // 2. Safely enrich existing matching class-list records in the same academic unit without changing their ID
            foreach ($preview['existing_matching_records'] as $matchRow) {
                $existing = ClassList::where('id', $matchRow['class_list_id'])
                    ->where('academic_unit_id', $academicUnitId)
                    ->first();

                if (!$existing) {
                    continue;
                }

                $updates = [];
                if ($matchRow['last_name'] !== null && $matchRow['last_name'] !== $existing->last_name) {
                    $updates['last_name'] = $matchRow['last_name'];
                }
                if ($matchRow['first_name'] !== null && $matchRow['first_name'] !== $existing->first_name) {
                    $updates['first_name'] = $matchRow['first_name'];
                }
                if ($matchRow['middle_initial'] !== null && $matchRow['middle_initial'] !== $existing->middle_initial) {
                    $updates['middle_initial'] = $matchRow['middle_initial'];
                }
                if ($matchRow['course'] !== null && $matchRow['course'] !== $existing->course) {
                    $updates['course'] = $matchRow['course'];
                }
                $courseCode = $matchRow['course'] ? strtoupper(trim((string) $matchRow['course'])) : null;
                $matchedProgram = $courseCode ? $unitProgramsByCode->get($courseCode) : null;
                if ($matchedProgram && (int) $existing->program_id !== (int) $matchedProgram->id) {
                    $updates['program_id'] = $matchedProgram->id;
                }
                if ($matchRow['year_level'] !== null && (int) $matchRow['year_level'] !== (int) $existing->year_level) {
                    $updates['year_level'] = (int) $matchRow['year_level'];
                }
                if ($normalizedTerm !== '' && $normalizedTerm !== $existing->academic_term) {
                    $updates['academic_term'] = $normalizedTerm;
                }

                if (!empty($updates)) {
                    $existing->update($updates);
                    $updatedCount++;
                } else {
                    $unchangedExistingCount++;
                }
            }
        });

        return [
            'message'                          => 'File processed successfully.',
            'academic_term'                    => $normalizedTerm !== '' ? $normalizedTerm : null,
            'added'                            => $addedCount,
            'added_count'                      => $addedCount,
            'updated'                          => $updatedCount,
            'updated_count'                    => $updatedCount,
            'unchanged_existing'               => $unchangedExistingCount,
            'existing_matching_count'          => $preview['existing_matching_count'],
            'already_registered_matches_count' => $preview['already_registered_matches_count'],
            'duplicates'                       => $preview['duplicate_count'] + $unchangedExistingCount,
            'duplicate_in_file_count'          => $preview['duplicate_count'],
            'invalid'                          => $preview['invalid_count'],
            'needs_review_count'               => $preview['needs_review_count'],
            'needs_review_records'             => $preview['needs_review_records'],
        ];
    }

    /**
     * Parse an OpenXML .xlsx workbook using built-in PHP ZipArchive and DOMDocument.
     *
     * @param  string  $filePath
     * @return array{
     *     is_multi_column_roster: bool,
     *     source_notes: array<int, string>,
     *     rows: array<int, array<string, mixed>>,
     *     needs_review_sheet_rows: array<int, array<string, mixed>>
     * }
     */
    private function parseXlsx(string $filePath): array
    {
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw ValidationException::withMessages([
                'file' => ['Unable to open the uploaded Excel (.xlsx) workbook.'],
            ]);
        }

        $sharedStrings = [];
        $ssRaw = $zip->getFromName('xl/sharedStrings.xml');
        if ($ssRaw !== false) {
            $dom = new DOMDocument();
            @$dom->loadXML($ssRaw);
            foreach ($dom->getElementsByTagName('si') as $si) {
                $str = '';
                foreach ($si->getElementsByTagName('t') as $t) {
                    $str .= $t->nodeValue;
                }
                $sharedStrings[] = $str;
            }
        }

        // Map sheet names to worksheet XML paths via xl/workbook.xml and xl/_rels/workbook.xml.rels
        $relsMap = [];
        $relsRaw = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($relsRaw !== false) {
            $dom = new DOMDocument();
            @$dom->loadXML($relsRaw);
            foreach ($dom->getElementsByTagName('Relationship') as $rel) {
                $id = $rel->getAttribute('Id');
                $target = ltrim($rel->getAttribute('Target'), '/');
                if (!str_starts_with($target, 'xl/')) {
                    $target = 'xl/' . $target;
                }
                $relsMap[$id] = $target;
            }
        }

        $sheets = [];
        $wbRaw = $zip->getFromName('xl/workbook.xml');
        if ($wbRaw !== false) {
            $dom = new DOMDocument();
            @$dom->loadXML($wbRaw);
            $idx = 1;
            foreach ($dom->getElementsByTagName('sheet') as $sheet) {
                $name = $sheet->getAttribute('name');
                $rId = $sheet->getAttribute('r:id')
                    ?: $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                $path = $relsMap[$rId] ?? "xl/worksheets/sheet{$idx}.xml";
                $sheets[] = [
                    'name' => $name,
                    'path' => $path,
                ];
                $idx++;
            }
        }

        if (empty($sheets)) {
            $sheets[] = ['name' => 'Sheet1', 'path' => 'xl/worksheets/sheet1.xml'];
        }

        $sourceNotes = [];
        $uploadSheetPath = null;
        $needsReviewSheetPath = null;

        foreach ($sheets as $s) {
            $lower = strtolower($s['name']);
            if (str_contains($lower, 'read me') || str_contains($lower, 'readme')) {
                $readmeRows = $this->extractWorksheetRows($zip, $s['path'], $sharedStrings);
                foreach ($readmeRows as $cells) {
                    $line = trim(implode(': ', array_filter($cells, fn ($v) => $v !== '')));
                    if ($line !== '') {
                        $sourceNotes[] = $line;
                    }
                }
            } elseif (str_contains($lower, 'needs review') || str_contains($lower, 'review')) {
                $needsReviewSheetPath = $s['path'];
            } elseif ($uploadSheetPath === null) {
                $uploadSheetPath = $s['path'];
            }
        }

        if ($uploadSheetPath === null) {
            $uploadSheetPath = $sheets[0]['path'];
        }

        $rawUploadRows = $this->extractWorksheetRows($zip, $uploadSheetPath, $sharedStrings);
        $parsedUpload = $this->extractStructuredRosterRows($rawUploadRows);

        $needsReviewSheetRows = [];
        if ($needsReviewSheetPath !== null) {
            $rawReviewRows = $this->extractWorksheetRows($zip, $needsReviewSheetPath, $sharedStrings);
            $needsReviewSheetRows = $this->extractNeedsReviewSheetRows($rawReviewRows);
        }

        $zip->close();

        return [
            'is_multi_column_roster'  => $parsedUpload['is_multi_column'],
            'source_notes'            => $sourceNotes,
            'rows'                    => $parsedUpload['rows'],
            'needs_review_sheet_rows' => $needsReviewSheetRows,
        ];
    }

    /**
     * Extract all rows from a worksheet XML entry as [rowIndex => ['A' => val, 'B' => val, ...]].
     *
     * @param  ZipArchive          $zip
     * @param  string              $worksheetPath
     * @param  array<int, string>  $sharedStrings
     * @return array<int, array<string, string>>
     */
    private function extractWorksheetRows(ZipArchive $zip, string $worksheetPath, array $sharedStrings): array
    {
        $xml = $zip->getFromName($worksheetPath);
        if ($xml === false) {
            return [];
        }

        $dom = new DOMDocument();
        @$dom->loadXML($xml);
        $rows = [];

        foreach ($dom->getElementsByTagName('row') as $rNode) {
            $rIdx = (int) $rNode->getAttribute('r');
            $cells = [];
            $colIndex = 0;
            foreach ($rNode->getElementsByTagName('c') as $cNode) {
                $ref = $cNode->getAttribute('r');
                $colLetter = preg_replace('/[0-9]+/', '', $ref);
                if ($colLetter === '') {
                    $colLetter = chr(65 + $colIndex);
                }
                $type = $cNode->getAttribute('t');
                $val = '';
                if ($type === 's') {
                    $vNodes = $cNode->getElementsByTagName('v');
                    if ($vNodes->length > 0) {
                        $val = $sharedStrings[(int) $vNodes->item(0)->nodeValue] ?? '';
                    }
                } elseif ($type === 'inlineStr') {
                    foreach ($cNode->getElementsByTagName('t') as $t) {
                        $val .= $t->nodeValue;
                    }
                } else {
                    $vNodes = $cNode->getElementsByTagName('v');
                    if ($vNodes->length > 0) {
                        $val = $vNodes->item(0)->nodeValue;
                    }
                }
                $cells[$colLetter] = trim((string) $val);
                $colIndex++;
            }
            $rows[$rIdx] = $cells;
        }

        return $rows;
    }

    /**
     * Parse a .csv or .txt file (supporting both single-column ID lists and multi-column rosters).
     *
     * @param  string  $filePath
     * @return array{
     *     is_multi_column_roster: bool,
     *     source_notes: array<int, string>,
     *     rows: array<int, array<string, mixed>>,
     *     needs_review_sheet_rows: array<int, array<string, mixed>>
     * }
     */
    private function parseCsvOrTxt(string $filePath): array
    {
        $contents = (string) file_get_contents($filePath);
        // Strip UTF-8 BOM if present
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);
        $lines = preg_split('/\r\n|\r|\n/', $contents) ?: [];

        $indexedRows = [];
        $rowNum = 1;
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                $rowNum++;
                continue;
            }
            $csvCells = str_getcsv($trimmed);
            $colMap = [];
            foreach ($csvCells as $i => $val) {
                $colLetter = chr(65 + min(25, $i));
                $colMap[$colLetter] = trim((string) $val);
            }
            $indexedRows[$rowNum] = $colMap;
            $rowNum++;
        }

        $parsed = $this->extractStructuredRosterRows($indexedRows);

        return [
            'is_multi_column_roster'  => $parsed['is_multi_column'],
            'source_notes'            => [],
            'rows'                    => $parsed['rows'],
            'needs_review_sheet_rows' => [],
        ];
    }

    /**
     * Detect whether the rows contain a header row (e.g. "Student ID", "Last Name", "First Name"...)
     * or bare rows, and extract normalized student records.
     *
     * @param  array<int, array<string, string>>  $rawRows
     * @return array{is_multi_column: bool, rows: array<int, array<string, mixed>>}
     */
    private function extractStructuredRosterRows(array $rawRows): array
    {
        $headerRowIdx = null;
        $colMapping = [
            'student_id_number' => 'A',
            'last_name'         => null,
            'first_name'        => null,
            'middle_initial'    => null,
            'course'            => null,
            'year_level'        => null,
        ];
        $isMultiColumn = false;

        foreach ($rawRows as $rIdx => $cells) {
            $nonEmpty = array_filter($cells, fn ($v) => $v !== '');
            if (empty($nonEmpty)) {
                continue;
            }

            // Detect header row by looking for "Student ID" or "Last Name" / "First Name"
            $matchedHeaderCols = 0;
            $candidateMapping = $colMapping;
            foreach ($cells as $col => $text) {
                $norm = strtolower(trim($text));
                if (in_array($norm, ['student id', 'student_id', 'student_id_number', 'id number', 'id no', 'idno'], true)) {
                    $candidateMapping['student_id_number'] = $col;
                    $matchedHeaderCols++;
                } elseif (in_array($norm, ['last name', 'last_name', 'lastname', 'surname', 'family name'], true)) {
                    $candidateMapping['last_name'] = $col;
                    $matchedHeaderCols++;
                } elseif (in_array($norm, ['first name', 'first_name', 'firstname', 'given name'], true)) {
                    $candidateMapping['first_name'] = $col;
                    $matchedHeaderCols++;
                } elseif (in_array($norm, ['middle initial', 'middle_initial', 'mi', 'm.i.', 'middle name'], true)) {
                    $candidateMapping['middle_initial'] = $col;
                    $matchedHeaderCols++;
                } elseif (in_array($norm, ['course', 'course_abbr', 'program', 'degree'], true)) {
                    $candidateMapping['course'] = $col;
                    $matchedHeaderCols++;
                } elseif (in_array($norm, ['year level', 'year_level', 'year', 'yr', 'yr level'], true)) {
                    $candidateMapping['year_level'] = $col;
                    $matchedHeaderCols++;
                }
            }

            if ($matchedHeaderCols >= 2 || ($matchedHeaderCols === 1 && strtolower(trim($cells[$candidateMapping['student_id_number']] ?? '')) === 'student id')) {
                $headerRowIdx = $rIdx;
                $colMapping = $candidateMapping;
                $isMultiColumn = $matchedHeaderCols >= 2;
                break;
            }
        }

        // If no explicit header row was found, check if rows have 5-6 columns in standard order (A=ID, B=Last, C=First, D=MI, E=Course, F=Year)
        if ($headerRowIdx === null) {
            foreach ($rawRows as $cells) {
                $nonEmpty = array_filter($cells, fn ($v) => $v !== '');
                if (count($nonEmpty) >= 5) {
                    $isMultiColumn = true;
                    $colMapping = [
                        'student_id_number' => 'A',
                        'last_name'         => 'B',
                        'first_name'        => 'C',
                        'middle_initial'    => 'D',
                        'course'            => 'E',
                        'year_level'        => 'F',
                    ];
                    break;
                }
            }
        }

        $extracted = [];
        foreach ($rawRows as $rIdx => $cells) {
            if ($headerRowIdx !== null && $rIdx <= $headerRowIdx) {
                continue;
            }

            $nonEmpty = array_filter($cells, fn ($v) => $v !== '');
            if (empty($nonEmpty)) {
                continue;
            }

            $idCol = $colMapping['student_id_number'] ?? 'A';
            $studentId = $cells[$idCol] ?? '';

            $extracted[] = [
                'row_number'        => $rIdx,
                'student_id_number' => $studentId,
                'last_name'         => $colMapping['last_name'] ? ($cells[$colMapping['last_name']] ?? null) : null,
                'first_name'        => $colMapping['first_name'] ? ($cells[$colMapping['first_name']] ?? null) : null,
                'middle_initial'    => $colMapping['middle_initial'] ? ($cells[$colMapping['middle_initial']] ?? null) : null,
                'course'            => $colMapping['course'] ? ($cells[$colMapping['course']] ?? null) : null,
                'year_level'        => $colMapping['year_level'] ? ($cells[$colMapping['year_level']] ?? null) : null,
            ];
        }

        return [
            'is_multi_column' => $isMultiColumn,
            'rows'            => $extracted,
        ];
    }

    /**
     * Extract isolated records from the "Needs Review" sheet in BSIT_Class_List_Filtered.xlsx.
     *
     * @param  array<int, array<string, string>>  $rawReviewRows
     * @return array<int, array<string, mixed>>
     */
    private function extractNeedsReviewSheetRows(array $rawReviewRows): array
    {
        $headerRowIdx = null;
        foreach ($rawReviewRows as $rIdx => $cells) {
            $joined = strtolower(implode(' | ', $cells));
            if (
                (str_contains($joined, 'source row') && str_contains($joined, 'student id'))
                || (str_contains($joined, 'last name') && str_contains($joined, 'first name'))
            ) {
                $headerRowIdx = $rIdx;
                break;
            }
        }

        if ($headerRowIdx === null) {
            return [];
        }

        $reviewRecords = [];
        foreach ($rawReviewRows as $rIdx => $cells) {
            if ($rIdx <= $headerRowIdx) {
                continue;
            }
            $nonEmpty = array_filter($cells, fn ($v) => $v !== '');
            if (empty($nonEmpty)) {
                continue;
            }

            $sourceRow = $cells['A'] ?? (string) $rIdx;
            $rawId = preg_replace('/\.0+$/', '', $cells['B'] ?? '');
            if ($rawId === '' && empty($cells['C'] ?? '') && empty($cells['D'] ?? '')) {
                continue;
            }
            $lastName = $this->cleanText($cells['C'] ?? null);
            $firstName = $this->cleanText($cells['D'] ?? null);
            $middleInitial = $this->cleanMiddleInitial($cells['E'] ?? null);
            $course = $this->cleanCourse($cells['F'] ?? null);
            $yearLevel = $this->cleanYearLevel($cells['G'] ?? null);
            $reason = $this->cleanText($cells['H'] ?? null)
                ?: 'Student ID does not match the required 8-digit format; confirm with the source office.';

            $reviewRecords[] = [
                'row_number'        => is_numeric($sourceRow) ? (int) $sourceRow : $rIdx,
                'student_id_number' => $rawId,
                'last_name'         => $lastName,
                'first_name'        => $firstName,
                'middle_initial'    => $middleInitial,
                'full_name'         => $this->buildFullName($firstName, $middleInitial, $lastName),
                'formal_name'       => $this->buildFormalName($firstName, $middleInitial, $lastName),
                'course'            => $course,
                'year_level'        => $yearLevel,
                'reason'            => $reason,
                'review_issue'      => $reason,
                'from_review_sheet' => true,
            ];
        }

        return $reviewRecords;
    }

    private function checkWouldUpdate(ClassList $existing, array $incoming): bool
    {
        if ($incoming['last_name'] !== null && $incoming['last_name'] !== $existing->last_name) {
            return true;
        }
        if ($incoming['first_name'] !== null && $incoming['first_name'] !== $existing->first_name) {
            return true;
        }
        if ($incoming['middle_initial'] !== null && $incoming['middle_initial'] !== $existing->middle_initial) {
            return true;
        }
        if ($incoming['course'] !== null && $incoming['course'] !== $existing->course) {
            return true;
        }
        if ($incoming['year_level'] !== null && (int) $incoming['year_level'] !== (int) $existing->year_level) {
            return true;
        }
        if ($incoming['academic_term'] !== null && $incoming['academic_term'] !== $existing->academic_term) {
            return true;
        }

        return false;
    }

    private function cleanText(?string $val): ?string
    {
        if ($val === null) {
            return null;
        }
        $t = trim(preg_replace('/\s+/', ' ', $val));
        return $t !== '' ? $t : null;
    }

    private function cleanMiddleInitial(?string $val): ?string
    {
        if ($val === null) {
            return null;
        }
        $t = trim($val, " \t\n\r\0\x0B.");
        return $t !== '' ? substr($t, 0, 20) : null;
    }

    private function cleanCourse(?string $val): ?string
    {
        if ($val === null) {
            return null;
        }
        $t = strtoupper(trim($val));
        return $t !== '' ? substr($t, 0, 50) : null;
    }

    private function cleanYearLevel(?string $val): ?int
    {
        if ($val === null || trim($val) === '') {
            return null;
        }
        $clean = preg_replace('/\.0+$/', '', trim($val));
        if (is_numeric($clean)) {
            $yr = (int) $clean;
            return ($yr >= 1 && $yr <= 10) ? $yr : null;
        }
        return null;
    }

    private function buildFullName(?string $first, ?string $mi, ?string $last): ?string
    {
        if (($first === null || $first === '') && ($last === null || $last === '')) {
            return null;
        }
        $parts = [];
        if ($first !== null && $first !== '') {
            $parts[] = $first;
        }
        if ($mi !== null && $mi !== '') {
            $parts[] = rtrim($mi, '.') . '.';
        }
        if ($last !== null && $last !== '') {
            $parts[] = $last;
        }
        return implode(' ', $parts);
    }

    private function buildFormalName(?string $first, ?string $mi, ?string $last): ?string
    {
        if (($first === null || $first === '') && ($last === null || $last === '')) {
            return null;
        }
        if ($last !== null && $last !== '' && $first !== null && $first !== '') {
            $suffix = ($mi !== null && $mi !== '') ? (' ' . rtrim($mi, '.') . '.') : '';
            return "{$last}, {$first}{$suffix}";
        }
        return $last ?: $first;
    }
}
