<?php

namespace App\Http\Controllers;

use App\Models\ClassList;
use App\Models\User;
use App\Services\ClassListImportService;
use Illuminate\Http\Request;

class DeanClassListController extends Controller
{
    /**
     * Get the class list for the authenticated dean's academic unit.
     * Displays the student's full name, course, year level, and academic term
     * even before the student registers an account.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $classList = ClassList::with('program:id,code,name,academic_unit_id')
            ->where('academic_unit_id', $user->academic_unit_id)
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('student_id_number')
            ->get();

        $programs = \App\Models\Program::where('academic_unit_id', $user->academic_unit_id)
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'academic_unit_id', 'code', 'name', 'is_active']);

        $studentIds = $classList->pluck('student_id_number');
        $registeredUsers = User::whereIn('student_id_number', $studentIds)
            ->where('role', 'student')
            ->get()
            ->keyBy('student_id_number');

        $mappedList = $classList->map(function (ClassList $item) use ($registeredUsers) {
            $regUser = $registeredUsers->get($item->student_id_number);
            $rosterFullName = $item->full_name;
            $rosterFormalName = $item->formal_name;

            $displayName = $rosterFormalName
                ?: ($rosterFullName ?: ($regUser ? $regUser->name : 'Pending Registration'));

            return [
                'id'                => $item->id,
                'student_id_number' => $item->student_id_number,
                'program_id'        => $item->program_id,
                'program_code'      => $item->program?->code ?? $item->course,
                'program_name'      => $item->program?->name,
                'last_name'         => $item->last_name,
                'first_name'        => $item->first_name,
                'middle_initial'    => $item->middle_initial,
                'full_name'         => $rosterFullName ?: ($regUser?->name),
                'formal_name'       => $rosterFormalName,
                'name'              => $displayName,
                'course'            => $item->program?->code ?? $item->course,
                'year_level'        => $item->year_level,
                'academic_term'     => $item->academic_term,
                'email'             => $regUser ? $regUser->email : '—',
                'is_registered'     => $regUser !== null,
                'created_at'        => $item->created_at?->toIso8601String(),
                'updated_at'        => $item->updated_at?->toIso8601String(),
            ];
        });

        return response()->json([
            'class_list' => $mappedList,
            'programs'   => $programs,
        ]);
    }

    /**
     * Add a single student to the class list (with optional normalized program and roster metadata).
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'student_id_number' => 'required|string|size:8|regex:/^\d{8}$/|unique:class_lists,student_id_number',
            'program_id'        => 'nullable|integer|exists:programs,id',
            'last_name'         => 'nullable|string|max:120',
            'first_name'        => 'nullable|string|max:120',
            'middle_initial'    => 'nullable|string|max:20',
            'course'            => 'nullable|string|max:50',
            'year_level'        => 'nullable|integer|min:1|max:10',
            'academic_term'     => 'nullable|string|max:100',
        ]);

        $user = $request->user();
        $resolvedProgram = null;

        if (!empty($validated['program_id'])) {
            $resolvedProgram = \App\Models\Program::where('id', (int) $validated['program_id'])
                ->where('is_active', true)
                ->first();

            if (!$resolvedProgram || (int) $resolvedProgram->academic_unit_id !== (int) $user->academic_unit_id) {
                return response()->json([
                    'message' => 'The selected program does not belong to your Academic Unit.',
                    'errors'  => [
                        'program_id' => ['The selected program does not belong to your Academic Unit.'],
                    ],
                ], 422);
            }
        } elseif (!empty($validated['course'])) {
            $courseUpper = strtoupper(trim($validated['course']));
            $resolvedProgram = \App\Models\Program::where('academic_unit_id', $user->academic_unit_id)
                ->whereRaw('UPPER(code) = ?', [$courseUpper])
                ->where('is_active', true)
                ->first();
        }

        $courseCode = $resolvedProgram
            ? $resolvedProgram->code
            : (isset($validated['course']) ? strtoupper(trim($validated['course'])) : null);

        $classList = ClassList::create([
            'student_id_number' => $validated['student_id_number'],
            'academic_unit_id'  => $user->academic_unit_id,
            'program_id'        => $resolvedProgram?->id,
            'last_name'         => isset($validated['last_name']) ? trim($validated['last_name']) : null,
            'first_name'        => isset($validated['first_name']) ? trim($validated['first_name']) : null,
            'middle_initial'    => isset($validated['middle_initial']) ? trim($validated['middle_initial'], " .") : null,
            'course'            => $courseCode,
            'year_level'        => $validated['year_level'] ?? null,
            'academic_term'     => isset($validated['academic_term']) ? trim($validated['academic_term']) : null,
        ]);

        $regUser = User::where('student_id_number', $classList->student_id_number)
            ->where('role', 'student')
            ->first();

        return response()->json([
            'message' => 'Student added to class list successfully.',
            'data'    => [
                'id'                => $classList->id,
                'student_id_number' => $classList->student_id_number,
                'program_id'        => $classList->program_id,
                'program_code'      => $resolvedProgram?->code ?? $classList->course,
                'program_name'      => $resolvedProgram?->name,
                'last_name'         => $classList->last_name,
                'first_name'        => $classList->first_name,
                'middle_initial'    => $classList->middle_initial,
                'full_name'         => $classList->full_name ?: ($regUser?->name),
                'formal_name'       => $classList->formal_name,
                'name'              => $classList->formal_name ?: ($classList->full_name ?: ($regUser ? $regUser->name : 'Pending Registration')),
                'course'            => $classList->course,
                'year_level'        => $classList->year_level,
                'academic_term'     => $classList->academic_term,
                'email'             => $regUser ? $regUser->email : '—',
                'is_registered'     => $regUser !== null,
                'created_at'        => $classList->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * Preview a class list upload (.xlsx, .csv, or .txt) without modifying the database.
     */
    public function previewUpload(Request $request, ClassListImportService $importService)
    {
        $request->validate([
            'file'           => 'required|file|mimes:xlsx,csv,txt|max:5120',
            'academic_term'  => 'nullable|string|max:100',
            'allowed_course' => 'nullable|string|max:50',
        ]);

        $user = $request->user();
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'csv');

        $preview = $importService->preview(
            $file->getRealPath(),
            $ext,
            (int) $user->academic_unit_id,
            $request->input('academic_term'),
            $request->input('allowed_course')
        );

        return response()->json([
            'preview' => $preview,
        ]);
    }

    /**
     * Batch upload students to the class list via an .xlsx, .csv, or .txt file.
     * Supports preview mode (`preview_only=true`) and requires explicit academic term
     * confirmation before importing roster records.
     */
    public function upload(Request $request, ClassListImportService $importService)
    {
        $request->validate([
            'file'           => 'required|file|mimes:xlsx,csv,txt|max:5120',
            'academic_term'  => 'nullable|string|max:100',
            'confirm_term'   => 'nullable',
            'preview_only'   => 'nullable',
            'allowed_course' => 'nullable|string|max:50',
        ]);

        $user = $request->user();
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'csv');

        $previewOnly = filter_var($request->input('preview_only', false), FILTER_VALIDATE_BOOLEAN);
        if ($previewOnly) {
            return $this->previewUpload($request, $importService);
        }

        $confirmTerm = filter_var($request->input('confirm_term', false), FILTER_VALIDATE_BOOLEAN);
        $academicTerm = $request->input('academic_term');

        $result = $importService->import(
            $file->getRealPath(),
            $ext,
            (int) $user->academic_unit_id,
            $academicTerm,
            $confirmTerm,
            $request->input('allowed_course'),
            true
        );

        return response()->json($result);
    }
}
