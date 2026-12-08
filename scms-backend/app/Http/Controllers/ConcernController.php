<?php

namespace App\Http\Controllers;

use App\Models\Concern;
use App\Models\ConcernRouting;
use App\Models\Message;
use Illuminate\Http\Request;

class ConcernController extends Controller
{
    /**
     * Internal AI reasoning, priority override, and CAD workflow fields that must
     * never be returned in student-facing API payloads.
     *
     * @var list<string>
     */
    private const STUDENT_HIDDEN_FIELDS = [
        'priority_override_reason',
        'priority_overridden_by',
        'priority_overridden_at',
        'ai_priority',
        'ai_priority_explanation',
        'effective_priority',
        'is_sla_priority_escalated',
        'is_critical_sla_escalated',
        'sla_priority_escalated_at',
        'sla_priority_escalation_reason',
        'sla_priority_overdue_hours',
        'sla_priority_escalation_stage',
        'priority_escalations',
        'classification_explanation',
        'is_priority_overridden',
        'recurring_incident_id',
        'critical_notified_at',
        'cad_signed_document_path',
        'cad_department_notes',
        'cad_submission_notes',
        'cad_decision_notes',
    ];

    /**
     * Generate an AI-assisted routing recommendation for a non-academic concern.
     * Recommends an operational department from the database based on concern title and description.
     */
    public function recommendRouting(Request $request)
    {
        $requestStartHr = hrtime(true);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string|max:10000',
        ]);

        $dbStartHr = hrtime(true);
        $departments = \App\Models\Department::all();
        $dbMs = round((hrtime(true) - $dbStartHr) / 1e6, 2);

        if ($departments->isEmpty()) {
            return response()->json([
                'recommended_department_id' => null,
                'recommended_department_name' => null,
                'confidence' => 0.0,
                'explanation' => 'No operational departments found in the system. Please select a department manually.',
                'requires_manual_selection' => true,
                'source' => 'fallback',
            ]);
        }

        $recommendation = null;
        $geminiMs = 0.0;
        $localMs = 0.0;
        $geminiMetrics = [];

        // 1. Attempt recommendation via Gemini AI service
        try {
            $geminiStartHr = hrtime(true);
            $geminiService = app(\App\Services\GeminiSentimentService::class);
            $recommendation = $geminiService->recommendOperationalDepartment(
                $validated['title'],
                $validated['description'],
                $departments
            );
            $geminiMs = round((hrtime(true) - $geminiStartHr) / 1e6, 2);
            $geminiMetrics = method_exists($geminiService, 'getLastCallMetrics')
                ? $geminiService->getLastCallMetrics()
                : [];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Gemini routing recommendation error: ' . $e->getMessage());
        }

        // 2. Safe local fallback if Gemini is unavailable, returns null, or fails
        if (!$recommendation) {
            $localStartHr = hrtime(true);
            $localService = app(\App\Services\LocalSentimentService::class);
            $recommendation = $localService->recommendOperationalDepartment(
                $validated['title'],
                $validated['description'],
                $departments
            );
            $localMs = round((hrtime(true) - $localStartHr) / 1e6, 2);
        }

        $totalMs = round((hrtime(true) - $requestStartHr) / 1e6, 2);
        $perfMetrics = [
            'model'            => (string) ($geminiMetrics['model'] ?? config('services.gemini.model', 'gemini-3.8-flash')),
            'source'           => (string) ($recommendation['source'] ?? 'fallback'),
            'gemini_attempted' => (bool) ($geminiMetrics['attempted'] ?? false),
            'gemini_succeeded' => ($recommendation['source'] ?? '') === 'gemini',
            'tokens_used'      => (int) ($geminiMetrics['total_tokens'] ?? 0),
            'stage_timings_ms' => [
                'db_departments_ms' => $dbMs,
                'gemini_api_ms'     => $geminiMs,
                'local_fallback_ms' => $localMs,
                'total_request_ms'  => $totalMs,
            ],
        ];

        \Illuminate\Support\Facades\Log::info('SCMS routing recommendation performance', $perfMetrics);

        $recommendation['performance_metrics'] = $perfMetrics;

        return response()
            ->json($recommendation)
            ->header(
                'Server-Timing',
                sprintf('db;dur=%.2f, gemini;dur=%.2f, local;dur=%.2f, total;dur=%.2f', $dbMs, $geminiMs, $localMs, $totalMs)
            );
    }

    /**
     * Submit a new concern (student only).
     *
     * Workflows supported:
     * - workflow_type='academic': Routed to the student's registered academic unit chairperson / dean.
     * - workflow_type='non_academic': Routed to the selected operational/administrative department staff.
     */
    public function store(Request $request)
    {
        $requestStartHr = hrtime(true);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'workflow_type' => 'required|in:academic,non_academic',
            'category' => 'nullable|in:academic_units,operational_departments',
            'target_type' => 'nullable|in:department,dean',
            'dept_id' => 'required_if:workflow_type,non_academic|nullable|exists:departments,id',
            'is_anonymous' => 'boolean',
            'idempotency_key' => 'nullable|string|max:120',
            'attachments.*' => 'nullable|file|mimes:jpeg,png,jpg,gif,webp,mp4,webm,mov,avi,pdf,doc,docx|max:20480',
        ]);

        $user = $request->user();
        $workflowType = $validated['workflow_type'];

        // Determine routing target based on workflow type
        if ($workflowType === 'academic') {
            // Academic concerns must ALWAYS use the authenticated student's registered academic unit.
            if (empty($user->academic_unit_id)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'academic_unit' => ['You do not have a registered academic unit on file. Academic concerns cannot be submitted without an assigned academic unit.'],
                ]);
            }

            $assignedUnit = \App\Models\AcademicUnit::find((int) $user->academic_unit_id);
            if (!$assignedUnit) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'academic_unit' => ['You do not have a registered academic unit on file. Academic concerns cannot be submitted without an assigned academic unit.'],
                ]);
            }

            // Strictly bind to the authenticated student's registered academic unit
            // Any client-submitted academic_unit_id is intentionally ignored to prevent manipulation
            $academicUnitId = (int) $assignedUnit->id;
            $deptId = null;
            $category = 'academic_units';
            $targetType = 'department';
            $deptOrUnitName = $assignedUnit->name . ' Chairperson & Dean Review';
        } else {
            // For non-academic concerns, link to the student's academic unit to satisfy NOT NULL foreign key constraint
            $academicUnitId = $user->academic_unit_id ?? \App\Models\AcademicUnit::first()?->id ?? 1;
            $deptId = (int) $validated['dept_id'];
            $category = 'operational_departments';
            $targetType = 'department';

            $assignedDept = \App\Models\Department::findOrFail($deptId);
            $deptOrUnitName = $assignedDept->name;
        }

        // Guard against duplicate creation when a student retries after a network hiccup or timeout.
        // Scoped strictly to an exact content fingerprint (student + workflow + target + title + description)
        // so genuinely different concerns submitted within 90 seconds are never blocked.
        $idempotencyKey = isset($validated['idempotency_key']) ? trim((string) $validated['idempotency_key']) : '';
        $contentFingerprint = hash('sha256', implode('|', [
            (int) $user->id,
            $workflowType,
            (int) $academicUnitId,
            (int) ($deptId ?? 0),
            (int) ($validated['is_anonymous'] ?? false),
            trim($validated['title']),
            trim($validated['description']),
        ]));

        $lock = \Illuminate\Support\Facades\Cache::lock("scms:submit_lock:{$contentFingerprint}", 10);
        $lockAcquired = false;
        try {
            $lockAcquired = (bool) $lock->block(3);
        } catch (\Throwable $le) {
            $lockAcquired = false;
        }

        try {
            $existingRetryConcern = null;

            if ($idempotencyKey !== '') {
                $cachedConcernId = \Illuminate\Support\Facades\Cache::get("scms:submit_idempotency:{$user->id}:{$idempotencyKey}");
                if ($cachedConcernId) {
                    $candidate = Concern::where('concern_id', (int) $cachedConcernId)
                        ->where('student_id', $user->id)
                        ->first();
                    // Verify content matches so a reused idempotency key never masks a modified draft
                    if (
                        $candidate
                        && $candidate->workflow_type === $workflowType
                        && (int) ($candidate->dept_id ?? 0) === (int) ($deptId ?? 0)
                        && $candidate->title === $validated['title']
                        && $candidate->description === $validated['description']
                    ) {
                        $existingRetryConcern = $candidate;
                    }
                }
            }

            if (!$existingRetryConcern) {
                $dupQuery = Concern::where('student_id', $user->id)
                    ->where('workflow_type', $workflowType)
                    ->where('academic_unit_id', $academicUnitId)
                    ->where('status', 'pending')
                    ->where('title', $validated['title'])
                    ->where('description', $validated['description'])
                    ->where('submitted_at', '>=', now()->subSeconds(90));

                if ($deptId === null) {
                    $dupQuery->whereNull('dept_id');
                } else {
                    $dupQuery->where('dept_id', $deptId);
                }

                $existingRetryConcern = $dupQuery->orderByDesc('concern_id')->first();
            }

            if ($existingRetryConcern) {
                // If the previously created concern was interrupted before AI baseline saved, self-heal its local baseline
                if (empty(trim((string) $existingRetryConcern->ai_summary))) {
                    try {
                        $healLocal = app(\App\Services\LocalSentimentService::class)
                            ->analyzeConcern((string) $existingRetryConcern->title, (string) $existingRetryConcern->description, $workflowType);
                        $existingRetryConcern->update([
                            'sentiment_score'            => $healLocal['sentiment_score'],
                            'sentiment_label'            => $healLocal['sentiment_label'],
                            'priority'                   => $existingRetryConcern->priority ?: $healLocal['priority_suggestion'],
                            'ai_priority'                => $healLocal['priority_suggestion'],
                            'ai_priority_explanation'    => $healLocal['priority_explanation'],
                            'issue_category'             => $healLocal['issue_category'],
                            'issue_subcategory'          => $healLocal['issue_subcategory'],
                            'classification_explanation' => $healLocal['classification_explanation'],
                            'classification_confidence'  => $healLocal['classification_confidence'],
                            'ai_summary'                 => $healLocal['summary'],
                            'ai_status'                  => 'complete',
                        ]);
                    } catch (\Throwable $he) {
                        \Illuminate\Support\Facades\Log::warning('Self-heal on retry duplicate check failed: ' . $he->getMessage());
                    }
                }

                $freshExisting = $existingRetryConcern->fresh(['academicUnit', 'department', 'student']);
                $freshExisting->makeHidden(self::STUDENT_HIDDEN_FIELDS);
                try {
                    $freshExisting->prediction = app(\App\Services\ResolutionPredictionService::class)->predictForStudent($freshExisting);
                } catch (\Throwable $pe) {
                    $freshExisting->prediction = null;
                }

                return response()->json([
                    'message'      => 'Concern submitted successfully.',
                    'concern'      => $freshExisting,
                    'deduplicated' => true,
                ], 201);
            }

            $validationAndRoutingMs = round((hrtime(true) - $requestStartHr) / 1e6, 2);

            // Phase 1 AI Analysis: Compute deterministic LocalSentimentService baseline FIRST (~6ms)
            // so Concern::create() always persists a complete baseline summary, category, priority, and sentiment
            // before any external Gemini HTTP call is attempted.
            $scopedPriorityTerms = [];
            try {
                $scopedPriorityTerms = \App\Models\PriorityTerm::activeForScope(
                    $academicUnitId ? (int) $academicUnitId : null,
                    $deptId ? (int) $deptId : null
                )->toArray();
            } catch (\Throwable $pte) {
                $scopedPriorityTerms = [];
            }

            $localAnalysisMs = 0.0;
            $localResult = null;
            try {
                $localStartHr = hrtime(true);
                $localService = app(\App\Services\LocalSentimentService::class);
                $localResult = $localService->analyzeConcern($validated['title'], $validated['description'], $workflowType, $scopedPriorityTerms);
                $localAnalysisMs = round((hrtime(true) - $localStartHr) / 1e6, 2);
            } catch (\Throwable $le) {
                \Illuminate\Support\Facades\Log::error('Local baseline analysis failed prior to create: ' . $le->getMessage());
            }

            $dbCreateStartHr = hrtime(true);

            // Note: Concern::create() is NOT wrapped in a try-catch so genuine database creation failures (Case B)
            // properly abort and return an error response without falsely claiming successful submission.
            $concern = Concern::create([
                'student_id'                 => $user->id,
                'academic_unit_id'           => $academicUnitId,
                'dept_id'                    => $deptId,
                'target_type'                => $targetType,
                'title'                      => $validated['title'],
                'description'                => $validated['description'],
                'category'                   => $category,
                'workflow_type'              => $workflowType,
                'status'                     => 'pending',
                'is_anonymous'               => $validated['is_anonymous'] ?? false,
                'sentiment_score'            => $localResult['sentiment_score'] ?? null,
                'sentiment_label'            => $localResult['sentiment_label'] ?? null,
                'priority'                   => $localResult['priority_suggestion'] ?? 'medium',
                'effective_priority'         => $localResult['priority_suggestion'] ?? 'medium',
                'ai_priority'                => $localResult['priority_suggestion'] ?? 'medium',
                'ai_priority_explanation'    => $localResult['priority_explanation'] ?? null,
                'is_priority_overridden'     => false,
                'issue_category'             => $localResult['issue_category'] ?? null,
                'issue_subcategory'          => $localResult['issue_subcategory'] ?? null,
                'classification_explanation' => $localResult['classification_explanation'] ?? null,
                'classification_confidence'  => $localResult['classification_confidence'] ?? null,
                'ai_summary'                 => $localResult['summary'] ?? null,
                'ai_status'                  => !empty($localResult['summary']) ? 'complete' : 'failed',
                'submitted_at'               => now(),
                'last_updated'               => now(),
            ]);

            if ($idempotencyKey !== '') {
                \Illuminate\Support\Facades\Cache::put(
                    "scms:submit_idempotency:{$user->id}:{$idempotencyKey}",
                    (int) $concern->concern_id,
                    600
                );
            }
        } finally {
            if ($lockAcquired) {
                try {
                    $lock->release();
                } catch (\Throwable $_) {
                }
            }
        }

        $attachmentPaths = [];
        if ($request->hasFile('attachments')) {
            try {
                $attachmentsDisk = (string) config('filesystems.attachments_disk', 'local');
                foreach (array_values($request->file('attachments')) as $idx => $file) {
                    $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
                    $origName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
                    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $origName);
                    $safeName = substr(trim($safeName, '_.-') ?: 'attachment', 0, 60);
                    $filename = sprintf('att_%d_%d_%s_%s.%s', $concern->concern_id, $idx, uniqid(), $safeName, $ext);
                    $path = $file->storeAs("attachments/{$concern->concern_id}", $filename, $attachmentsDisk);
                    $attachmentPaths[] = $path;
                }
                $concern->update(['attachments' => $attachmentPaths]);
            } catch (\Throwable $ae) {
                \Illuminate\Support\Facades\Log::warning('Attachment storage failed after concern creation: ' . $ae->getMessage());
            }
        }

        // Create initial routing entry with precise initial action label
        $action = $workflowType === 'academic' ? 'submitted_academic' : 'submitted_non_academic';
        try {
            ConcernRouting::create([
                'concern_id' => $concern->concern_id,
                'action' => $action,
                'performed_by' => $user->id,
                'notes' => "Concern submitted by student and routed to {$deptOrUnitName}.",
            ]);
        } catch (\Throwable $cre) {
            \Illuminate\Support\Facades\Log::warning('ConcernRouting creation warning: ' . $cre->getMessage());
        }

        $dbCreateMs = round((hrtime(true) - $dbCreateStartHr) / 1e6, 2);

        // Phase 2 AI Analysis: Attempt Gemini enhancement inside an isolated \Throwable-safe boundary.
        // Because the LocalSentimentService baseline is already saved on $concern, any Gemini failure or timeout
        // will never leave the concern without an AI summary or cause submission to return an HTTP error.
        $geminiApiMs = 0.0;
        $tokensUsed = 0;
        $aiMode = 'local_only';
        $geminiMetrics = [];
        $asyncSubmissionEnabled = filter_var(config('services.gemini.async_submission', false), FILTER_VALIDATE_BOOLEAN);
        $shouldDeferGemini = false;
        $geminiAttempted = false;
        $geminiFailed = false;

        try {
            $geminiService = app(\App\Services\GeminiSentimentService::class);
            $geminiAvailable = method_exists($geminiService, 'isAvailable') && $geminiService->isAvailable();

            if ($asyncSubmissionEnabled && $geminiAvailable) {
                $shouldDeferGemini = true;
                $aiMode = 'async_deferred';
                $geminiResult = null;
                $concern->update(['ai_status' => 'processing']);
            } else {
                $geminiAttempted = $geminiAvailable;
                $geminiStartHr = hrtime(true);
                $geminiResult  = $geminiService->analyzeConcern($concern->title, $concern->description, $workflowType, $scopedPriorityTerms ?? []);
                $geminiApiMs   = round((hrtime(true) - $geminiStartHr) / 1e6, 2);
                $geminiMetrics = method_exists($geminiService, 'getLastCallMetrics')
                    ? $geminiService->getLastCallMetrics()
                    : [];
                $aiMode = $geminiAvailable ? 'sync_gemini' : 'local_only';
                if ($geminiAvailable && $geminiResult === null) {
                    $geminiFailed = true;
                }
            }

            if (is_array($localResult) || is_array($geminiResult)) {
                $sentimentScore            = $geminiResult['sentiment_score'] ?? ($localResult['sentiment_score'] ?? 0.0);
                $sentimentLabel            = $geminiResult['sentiment_label'] ?? ($localResult['sentiment_label'] ?? 'neutral');
                $aiPriority                = $geminiResult['priority_suggestion'] ?? ($localResult['priority_suggestion'] ?? 'medium');
                $aiPriorityExplanation     = $geminiResult['priority_explanation'] ?? ($localResult['priority_explanation'] ?? null);
                $issueCategory             = $geminiResult['issue_category'] ?? ($localResult['issue_category'] ?? null);
                $issueSubcategory          = isset($geminiResult['issue_category'])
                    ? ($geminiResult['issue_subcategory'] ?? null)
                    : ($localResult['issue_subcategory'] ?? null);
                $classificationExplanation = $geminiResult['classification_explanation'] ?? ($localResult['classification_explanation'] ?? null);
                $classificationConfidence  = $geminiResult['classification_confidence'] ?? ($localResult['classification_confidence'] ?? null);
                $rawGeminiSummary          = isset($geminiResult['summary']) && is_string($geminiResult['summary'])
                    ? trim($geminiResult['summary'])
                    : '';
                $hasGeminiSummary          = $rawGeminiSummary !== ''
                    && !\App\Support\SummaryTextHelper::isVerbatimOrNearCopy($rawGeminiSummary, (string) $concern->description);
                $aiSummary                 = $hasGeminiSummary ? $rawGeminiSummary : ($localResult['summary'] ?? null);
                $tokensUsed                = $hasGeminiSummary ? (int) ($geminiResult['api_tokens_used'] ?? 0) : 0;

                if ($geminiAvailable && !$shouldDeferGemini && !$hasGeminiSummary) {
                    $geminiFailed = true;
                }

                $finalAiStatus = $shouldDeferGemini
                    ? 'processing'
                    : (!empty($aiSummary) ? 'complete' : 'failed');

                $concern->update([
                    'sentiment_score'            => $sentimentScore,
                    'sentiment_label'            => $sentimentLabel,
                    'priority'                   => $aiPriority,
                    'effective_priority'         => $aiPriority,
                    'ai_priority'                => $aiPriority,
                    'ai_priority_explanation'    => $aiPriorityExplanation,
                    'is_priority_overridden'     => false,
                    'issue_category'             => $issueCategory,
                    'issue_subcategory'          => $issueSubcategory,
                    'classification_explanation' => $classificationExplanation,
                    'classification_confidence'  => $classificationConfidence,
                    'ai_summary'                 => $aiSummary,
                    'ai_status'                  => $finalAiStatus,
                ]);

                \Illuminate\Support\Facades\DB::table('sentiment_logs')->insert([
                    'concern_id'          => $concern->concern_id,
                    'raw_text_analyzed'   => "Title: {$concern->title}\nDescription: {$concern->description}",
                    'sentiment_score'     => $sentimentScore,
                    'sentiment_label'     => $sentimentLabel,
                    'priority_suggestion' => $aiPriority,
                    'ai_summary'          => $aiSummary,
                    'api_tokens_used'     => $tokensUsed,
                    'analyzed_at'         => now(),
                    'created_at'          => now(),
                    'updated_at'          => now(),
                ]);
            }
        } catch (\Throwable $e) {
            $geminiFailed = true;
            \Illuminate\Support\Facades\Log::error('Sentiment analysis failed after concern creation: ' . $e->getMessage(), [
                'concern_id' => $concern->concern_id,
                'exception'  => class_basename($e),
            ]);
            // Keep local baseline summary if present; only mark failed if summary is genuinely empty
            $hasBaselineSummary = !empty($concern->ai_summary);
            $concern->update([
                'ai_status' => $hasBaselineSummary ? 'complete' : 'failed',
            ]);
            if ($hasBaselineSummary && is_array($localResult)) {
                try {
                    \Illuminate\Support\Facades\DB::table('sentiment_logs')->insert([
                        'concern_id'          => $concern->concern_id,
                        'raw_text_analyzed'   => "Title: {$concern->title}\nDescription: {$concern->description}",
                        'sentiment_score'     => $localResult['sentiment_score'] ?? 0.0,
                        'sentiment_label'     => $localResult['sentiment_label'] ?? 'neutral',
                        'priority_suggestion' => $localResult['priority_suggestion'] ?? 'medium',
                        'ai_summary'          => $concern->ai_summary,
                        'api_tokens_used'     => 0,
                        'analyzed_at'         => now(),
                        'created_at'          => now(),
                        'updated_at'          => now(),
                    ]);
                } catch (\Throwable $_) {
                }
            }
        }

        $dbFinalizeStartHr = hrtime(true);

        // Notify assigned department staff
        try {
            $staffQuery = \App\Models\User::where('role', 'dept_staff');
            if ($workflowType === 'academic') {
                $staffQuery->where('academic_unit_id', $academicUnitId);
            } else {
                $staffQuery->where('dept_id', $deptId);
            }
            $targetStaff = $staffQuery->get();

            foreach ($targetStaff as $staff) {
                $staff->notify(new \App\Notifications\ConcernWorkflowNotification(
                    $concern->concern_id,
                    'New Concern Received',
                    "A new {$workflowType} concern '{$concern->title}' has been submitted for review.",
                    'submitted',
                    $workflowType,
                    "/dept-staff/concerns/{$concern->concern_id}"
                ));
            }
        } catch (\Throwable $ne) {
            \Illuminate\Support\Facades\Log::warning('Failed sending submission notification: ' . $ne->getMessage());
        }

        // Phase 6: Recurrence Detection and Critical Concern Notifications
        try {
            app(\App\Services\RecurrenceDetectionService::class)->processConcern($concern);
        } catch (\Throwable $re) {
            \Illuminate\Support\Facades\Log::warning('Recurrence detection failed: ' . $re->getMessage());
        }

        $freshConcern = $concern->fresh(['academicUnit', 'department', 'student']);
        if ($freshConcern && $freshConcern->priority === 'critical') {
            try {
                \App\Notifications\ConcernWorkflowNotification::sendCriticalConcernNotification($freshConcern, 'Initial Submission');
            } catch (\Throwable $ce) {
                \Illuminate\Support\Facades\Log::warning('Critical concern notification failed: ' . $ce->getMessage());
            }
        }

        if ($shouldDeferGemini) {
            try {
                \App\Jobs\AnalyzeConcernAiJob::dispatchAfterResponse((int) $concern->concern_id);
            } catch (\Throwable $je) {
                \Illuminate\Support\Facades\Log::warning('Async AI job dispatch warning: ' . $je->getMessage());
            }
        }

        $freshConcern->makeHidden(self::STUDENT_HIDDEN_FIELDS);
        try {
            $freshConcern->prediction = app(\App\Services\ResolutionPredictionService::class)->predictForStudent($freshConcern);
        } catch (\Throwable $pe) {
            $freshConcern->prediction = null;
        }

        $dbFinalizeMs = round((hrtime(true) - $dbFinalizeStartHr) / 1e6, 2);
        $totalRequestMs = round((hrtime(true) - $requestStartHr) / 1e6, 2);

        $performanceMetrics = [
            'concern_id'       => (int) $concern->concern_id,
            'workflow_type'    => $workflowType,
            'ai_mode'          => $aiMode,
            'model'            => (string) ($geminiMetrics['model'] ?? config('services.gemini.model', 'gemini-3.8-flash')),
            'gemini_attempted' => (bool) ($geminiMetrics['attempted'] ?? $geminiAttempted),
            'gemini_succeeded' => $tokensUsed > 0,
            'gemini_fallback'  => $geminiFailed,
            'tokens_used'      => $tokensUsed,
            'stage_timings_ms' => [
                'validation_and_routing_ms' => $validationAndRoutingMs,
                'db_create_ms'              => $dbCreateMs,
                'local_analysis_ms'         => $localAnalysisMs,
                'gemini_api_ms'             => $geminiApiMs,
                'db_finalize_ms'            => $dbFinalizeMs,
                'total_request_ms'          => $totalRequestMs,
            ],
        ];

        \Illuminate\Support\Facades\Log::info('SCMS concern submission performance', $performanceMetrics);

        return response()
            ->json([
                'message'             => 'Concern submitted successfully.',
                'concern'             => $freshConcern,
                'ai_fallback_used'    => $geminiFailed,
                'performance_metrics' => [
                    'ai_mode'          => $aiMode,
                    'model'            => $performanceMetrics['model'],
                    'gemini_attempted' => $performanceMetrics['gemini_attempted'],
                    'gemini_succeeded' => $performanceMetrics['gemini_succeeded'],
                    'gemini_fallback'  => $geminiFailed,
                    'stage_timings_ms' => $performanceMetrics['stage_timings_ms'],
                ],
            ], 201)
            ->header(
                'Server-Timing',
                sprintf(
                    'validation;dur=%.2f, db_create;dur=%.2f, local_ai;dur=%.2f, gemini_ai;dur=%.2f, db_finalize;dur=%.2f, total;dur=%.2f',
                    $validationAndRoutingMs,
                    $dbCreateMs,
                    $localAnalysisMs,
                    $geminiApiMs,
                    $dbFinalizeMs,
                    $totalRequestMs
                )
            );
    }

    /**
     * Get the student's own concerns.
     */
    public function index(Request $request)
    {
        $concerns = Concern::where('student_id', $request->user()->id)
            ->with(['academicUnit', 'department', 'student'])
            ->orderBy('submitted_at', 'desc')
            ->get();

        $concerns->each(function ($c) {
            $c->makeHidden(self::STUDENT_HIDDEN_FIELDS);
        });

        return response()->json([
            'concerns' => $concerns,
        ]);
    }

    /**
     * Update an existing concern (only if pending).
     */
    public function update(Request $request, int $id)
    {
        $user = $request->user();

        $concern = Concern::where('concern_id', $id)
            ->where('student_id', $user->id)
            ->where('status', 'pending')
            ->firstOrFail();

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'workflow_type' => 'nullable|in:academic,non_academic',
            'category' => 'nullable|in:academic_units,operational_departments',
            'target_type' => 'nullable|in:department,dean',
            'academic_unit_id' => 'nullable|exists:academic_units,id',
            'dept_id' => 'nullable|exists:departments,id',
            'is_anonymous' => 'boolean',
        ]);

        $workflowType = $validated['workflow_type'] ?? $concern->workflow_type ?? 'non_academic';

        if ($workflowType === 'academic') {
            if (empty($user->academic_unit_id) || !\App\Models\AcademicUnit::where('id', $user->academic_unit_id)->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'academic_unit' => ['You do not have a registered academic unit on file. Academic concerns cannot be submitted without an assigned academic unit.'],
                ]);
            }
            $academicUnitId = (int) $user->academic_unit_id;
            $deptId = null;
            $category = 'academic_units';
            $targetType = 'department';
        } else {
            $academicUnitId = $concern->academic_unit_id ?? ($user->academic_unit_id ?? \App\Models\AcademicUnit::first()?->id ?? 1);
            $deptId = $validated['dept_id'] ?? $concern->dept_id;
            $category = 'operational_departments';
            $targetType = 'department';
        }

        $concern->update([
            'academic_unit_id' => $academicUnitId,
            'target_type' => $targetType,
            'dept_id' => $deptId,
            'title' => $validated['title'],
            'description' => $validated['description'],
            'category' => $category,
            'workflow_type' => $workflowType,
            'is_anonymous' => $validated['is_anonymous'] ?? false,
            'last_updated' => now(),
        ]);

        ConcernRouting::create([
            'concern_id' => $concern->concern_id,
            'action' => 'edited',
            'performed_by' => $user->id,
            'notes' => 'Concern edited by student.',
        ]);

        // Re-run AI Sentiment Analysis (Two-Phase: Local baseline first, then isolated Gemini enhancement)
        $localResult = null;
        try {
            $localService = app(\App\Services\LocalSentimentService::class);
            $localResult  = $localService->analyzeConcern($concern->title, $concern->description, $workflowType);

            $baselineUpdate = [
                'sentiment_score'            => $localResult['sentiment_score'],
                'sentiment_label'            => $localResult['sentiment_label'],
                'ai_priority'                => $localResult['priority_suggestion'],
                'ai_priority_explanation'    => $localResult['priority_explanation'],
                'issue_category'             => $localResult['issue_category'],
                'issue_subcategory'          => $localResult['issue_subcategory'],
                'classification_explanation' => $localResult['classification_explanation'],
                'classification_confidence'  => $localResult['classification_confidence'],
                'ai_summary'                 => $localResult['summary'],
                'ai_status'                  => !empty($localResult['summary']) ? 'complete' : 'failed',
            ];
            if (!$concern->is_priority_overridden) {
                $baselineUpdate['priority'] = $localResult['priority_suggestion'];
            }
            $concern->update($baselineUpdate);
        } catch (\Throwable $le) {
            \Illuminate\Support\Facades\Log::error('Local baseline analysis failed during edit: ' . $le->getMessage());
        }

        try {
            $geminiService = app(\App\Services\GeminiSentimentService::class);
            $geminiResult  = $geminiService->analyzeConcern($concern->title, $concern->description, $workflowType);

            if (is_array($localResult) || is_array($geminiResult)) {
                $sentimentScore            = $geminiResult['sentiment_score'] ?? ($localResult['sentiment_score'] ?? 0.0);
                $sentimentLabel            = $geminiResult['sentiment_label'] ?? ($localResult['sentiment_label'] ?? 'neutral');
                $aiPriority                = $geminiResult['priority_suggestion'] ?? ($localResult['priority_suggestion'] ?? 'medium');
                $aiPriorityExplanation     = $geminiResult['priority_explanation'] ?? ($localResult['priority_explanation'] ?? null);
                $issueCategory             = $geminiResult['issue_category'] ?? ($localResult['issue_category'] ?? null);
                $issueSubcategory          = isset($geminiResult['issue_category'])
                    ? ($geminiResult['issue_subcategory'] ?? null)
                    : ($localResult['issue_subcategory'] ?? null);
                $classificationExplanation = $geminiResult['classification_explanation'] ?? ($localResult['classification_explanation'] ?? null);
                $classificationConfidence  = $geminiResult['classification_confidence'] ?? ($localResult['classification_confidence'] ?? null);
                $rawGeminiSummary          = isset($geminiResult['summary']) && is_string($geminiResult['summary'])
                    ? trim($geminiResult['summary'])
                    : '';
                $hasGeminiSummary          = $rawGeminiSummary !== ''
                    && !\App\Support\SummaryTextHelper::isVerbatimOrNearCopy($rawGeminiSummary, (string) $concern->description);
                $aiSummary                 = $hasGeminiSummary ? $rawGeminiSummary : ($localResult['summary'] ?? null);
                $tokensUsed                = $hasGeminiSummary ? (int) ($geminiResult['api_tokens_used'] ?? 0) : 0;

                $updateData = [
                    'sentiment_score'            => $sentimentScore,
                    'sentiment_label'            => $sentimentLabel,
                    'ai_priority'                => $aiPriority,
                    'ai_priority_explanation'    => $aiPriorityExplanation,
                    'issue_category'             => $issueCategory,
                    'issue_subcategory'          => $issueSubcategory,
                    'classification_explanation' => $classificationExplanation,
                    'classification_confidence'  => $classificationConfidence,
                    'ai_summary'                 => $aiSummary,
                    'ai_status'                  => !empty($aiSummary) ? 'complete' : 'failed',
                ];

                // Protect effective priority from silent AI reanalysis erasure if it was manually overridden
                if (!$concern->is_priority_overridden) {
                    $updateData['priority'] = $aiPriority;
                }

                $concern->update($updateData);

                \Illuminate\Support\Facades\DB::table('sentiment_logs')->insert([
                    'concern_id'          => $concern->concern_id,
                    'raw_text_analyzed'   => "Title: {$concern->title}\nDescription: {$concern->description}",
                    'sentiment_score'     => $sentimentScore,
                    'sentiment_label'     => $sentimentLabel,
                    'priority_suggestion' => $aiPriority,
                    'ai_summary'          => $aiSummary,
                    'api_tokens_used'     => $tokensUsed,
                    'analyzed_at'         => now(),
                    'created_at'          => now(),
                    'updated_at'          => now(),
                ]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Sentiment analysis failed during edit: ' . $e->getMessage());
        }

        // Phase 6: Re-process recurrence and check critical notifications
        try {
            app(\App\Services\RecurrenceDetectionService::class)->processConcern($concern);
        } catch (\Throwable $re) {
            \Illuminate\Support\Facades\Log::warning('Recurrence detection update failed: ' . $re->getMessage());
        }

        if ($concern->fresh()->priority === 'critical') {
            try {
                \App\Notifications\ConcernWorkflowNotification::sendCriticalConcernNotification($concern->fresh(), 'Student Edit');
            } catch (\Throwable $ce) {
                \Illuminate\Support\Facades\Log::warning('Critical concern notification failed on edit: ' . $ce->getMessage());
            }
        }

        $freshConcern = $concern->fresh(['academicUnit', 'department']);
        $freshConcern->makeHidden(self::STUDENT_HIDDEN_FIELDS);
        $freshConcern->prediction = app(\App\Services\ResolutionPredictionService::class)->predictForStudent($freshConcern);

        return response()->json([
            'message' => 'Concern updated successfully.',
            'concern' => $freshConcern,
        ]);
    }

    /**
     * Get a specific concern's details (student can only view their own).
     */
    public function show(Request $request, int $id)
    {
        $concern = Concern::where('concern_id', $id)
            ->where('student_id', $request->user()->id)
            ->with(['academicUnit', 'department', 'routingHistory.performer', 'messages.sender'])
            ->firstOrFail();

        // Filter out internal messages for students
        $concern->messages = $concern->messages->filter(function ($message) {
            return !$message->is_internal;
        })->values();

        // Filter out internal staff-only SLA audit records for students
        if ($concern->relationLoaded('routingHistory')) {
            $concern->setRelation(
                'routingHistory',
                $concern->routingHistory->filter(function ($entry) {
                    return !in_array($entry->action, \App\Services\ConcernSlaService::INTERNAL_ACTIONS, true);
                })->values()
            );
        }

        $concern->makeHidden(self::STUDENT_HIDDEN_FIELDS);

        $concern->prediction = app(\App\Services\ResolutionPredictionService::class)->predictForStudent($concern);

        return response()->json([
            'concern' => $concern,
        ]);
    }

    /**
     * Send a message on a concern thread (student).
     */
    public function sendMessage(Request $request, int $id)
    {
        $concern = Concern::where('concern_id', $id)
            ->where('student_id', $request->user()->id)
            ->firstOrFail();

        $validated = $request->validate([
            'body' => 'required|string',
        ]);

        $message = Message::create([
            'concern_id' => $concern->concern_id,
            'sender_id' => $request->user()->id,
            'body' => $validated['body'],
            'is_internal' => false,
        ]);

        // Update last_updated timestamp
        $concern->update(['last_updated' => now()]);

        // Dispatch in-app notifications to authorized concern participants
        \App\Notifications\ConcernWorkflowNotification::sendNewMessageNotification(
            $concern,
            $message,
            $request->user()
        );

        return response()->json([
            'message' => 'Message sent successfully.',
            'data' => $message->load('sender'),
        ], 201);
    }

    /**
     * Withdraw a concern (student).
     */
    public function withdraw(Request $request, int $id)
    {
        $concern = Concern::where('concern_id', $id)
            ->where('student_id', $request->user()->id)
            ->firstOrFail();

        if (!in_array($concern->status, ['pending', 'in_progress', 'returned'], true)) {
            return response()->json([
                'message' => "This concern cannot be withdrawn from its current status ('{$concern->status}').",
            ], 422);
        }

        $concern->update([
            'status' => 'withdrawn',
            'last_updated' => now(),
        ]);

        ConcernRouting::create([
            'concern_id' => $concern->concern_id,
            'action' => 'status_changed',
            'performed_by' => $request->user()->id,
            'notes' => 'Concern withdrawn by student.',
        ]);

        $freshConcern = $concern->fresh(['academicUnit', 'department']);
        $freshConcern->makeHidden(self::STUDENT_HIDDEN_FIELDS);

        return response()->json([
            'message' => 'Concern withdrawn successfully.',
            'concern' => $freshConcern,
        ]);
    }

    /**
     * Reopen a withdrawn concern (student).
     */
    public function reopen(Request $request, int $id)
    {
        $concern = Concern::where('concern_id', $id)
            ->where('student_id', $request->user()->id)
            ->where('status', 'withdrawn')
            ->firstOrFail();

        $concern->update([
            'status' => 'pending',
            'effective_priority' => $concern->priority,
            'is_sla_priority_escalated' => false,
            'is_critical_sla_escalated' => false,
            'sla_priority_escalated_at' => null,
            'sla_priority_escalation_reason' => null,
            'sla_priority_overdue_hours' => null,
            'sla_priority_escalation_stage' => null,
            'last_updated' => now(),
        ]);

        ConcernRouting::create([
            'concern_id' => $concern->concern_id,
            'action' => 'status_changed',
            'performed_by' => $request->user()->id,
            'notes' => 'Concern reopened by student.',
        ]);

        $freshConcern = $concern->fresh(['academicUnit', 'department']);
        $freshConcern->makeHidden(self::STUDENT_HIDDEN_FIELDS);

        return response()->json([
            'message' => 'Concern reopened successfully.',
            'concern' => $freshConcern,
        ]);
    }

    /**
     * Stream an attachment belonging to a concern after enforcing strict role-based authorization.
     * Supports private storage ('local' disk) as well as legacy attachments ('public' disk).
     */
    public function showAttachment(Request $request, int $id, int $index)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $concern = Concern::find($id);
        if (!$concern) {
            return response()->json(['message' => 'Concern not found.'], 404);
        }

        if (!$this->isAuthorizedForAttachment($user, $concern)) {
            return response()->json([
                'message' => 'Unauthorized. You do not have permission to access attachments for this concern.',
            ], 403);
        }

        $attachments = is_array($concern->attachments) ? array_values($concern->attachments) : [];
        if ($index < 0 || !array_key_exists($index, $attachments)) {
            return response()->json(['message' => 'Attachment not found.'], 404);
        }

        $entry = $attachments[$index];
        $rawPath = is_string($entry)
            ? $entry
            : (string) ($entry['file_path'] ?? $entry['path'] ?? '');

        if ($rawPath === '' || str_contains($rawPath, '..') || str_contains($rawPath, "\0")) {
            return response()->json(['message' => 'Attachment file not found.'], 404);
        }

        // Normalize legacy "/storage/attachments/..." and private "attachments/..." paths
        $relativePath = ltrim((string) preg_replace('#^/?storage/#i', '', str_replace('\\', '/', $rawPath)), '/');
        if ($relativePath === '' || str_contains($relativePath, '..')) {
            return response()->json(['message' => 'Attachment file not found.'], 404);
        }

        $disk = null;
        $configuredAttachmentDisk = (string) config('filesystems.attachments_disk', 'local');
        $candidateDisks = array_values(array_unique([$configuredAttachmentDisk, 'attachments', 'local', 'public']));
        foreach ($candidateDisks as $candidateDiskName) {
            try {
                $candidateDisk = \Illuminate\Support\Facades\Storage::disk($candidateDiskName);
                if ($candidateDisk->exists($relativePath)) {
                    $disk = $candidateDisk;
                    break;
                }
            } catch (\Throwable $_) {
                continue;
            }
        }

        if (!$disk) {
            return response()->json(['message' => 'Attachment file could not be found in storage.'], 404);
        }

        $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION) ?: '');
        $mimeMap = [
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            'mp4'  => 'video/mp4',
            'webm' => 'video/webm',
            'mov'  => 'video/quicktime',
            'avi'  => 'video/x-msvideo',
            'mkv'  => 'video/x-matroska',
            'pdf'  => 'application/pdf',
            'doc'  => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ];

        $mimeType = $mimeMap[$extension] ?? ($disk->mimeType($relativePath) ?: 'application/octet-stream');
        $basename = basename($relativePath) ?: ('attachment_' . ($index + 1) . ($extension ? ".{$extension}" : ''));

        return $disk->response($relativePath, $basename, [
            'Content-Type'           => $mimeType,
            'Cache-Control'          => 'private, no-cache, no-store, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges'          => 'bytes',
        ], 'inline');
    }

    /**
     * Evaluate whether the authenticated user is authorized to view attachments of the given concern.
     */
    private function isAuthorizedForAttachment(\App\Models\User $user, Concern $concern): bool
    {
        return match ($user->role) {
            'student' => (int) $concern->student_id === (int) $user->id,

            'dept_staff' => InterdepartmentalCoordinationController::canAccessConcernAttachments($user, $concern),

            'dean' => (function () use ($user, $concern): bool {
                if (InterdepartmentalCoordinationController::canAccessConcernAttachments($user, $concern)) {
                    return true;
                }
                if (!$user->academic_unit_id || (int) $concern->academic_unit_id !== (int) $user->academic_unit_id) {
                    return false;
                }
                $isAcademic = $concern->workflow_type === 'academic' || $concern->category === 'academic_units';
                if (!$isAcademic) {
                    return false;
                }
                return $concern->target_type === 'dean'
                    || in_array($concern->status, ['escalated', 'approved', 'returned', 'rejected', 'resolved'], true);
            })(),

            'sao' => InterdepartmentalCoordinationController::canAccessConcernAttachments($user, $concern),

            'admin' => true,

            default => false,
        };
    }
}
