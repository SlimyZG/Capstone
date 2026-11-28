<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeConcernAiJob;
use App\Models\AcademicUnit;
use App\Models\Concern;
use App\Models\Department;
use App\Models\User;
use App\Services\GeminiSentimentService;
use App\Services\LocalSentimentService;
use App\Services\RecurrenceDetectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class ConcernSubmissionPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private AcademicUnit $unitCcs;
    private Department $deptCashier;
    private Department $deptAccounting;
    private User $student;
    private User $accountingStaff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->unitCcs = AcademicUnit::create(['name' => 'College of Computer Studies']);
        $this->deptCashier = Department::create(['name' => 'Cashier']);
        $this->deptAccounting = Department::create(['name' => "Student's Accounting"]);

        $this->student = User::create([
            'name'              => 'Perf Audit Student',
            'email'             => 'perf.audit.student@test.local',
            'student_id_number' => '20269901',
            'password'          => Hash::make('password123'),
            'role'              => 'student',
            'academic_unit_id'  => $this->unitCcs->id,
        ]);

        $this->accountingStaff = User::create([
            'name'      => 'Accounting Staff',
            'email'     => 'accounting.staff@test.local',
            'password'  => Hash::make('password123'),
            'role'      => 'dept_staff',
            'dept_id'   => $this->deptAccounting->id,
            'is_active' => true,
        ]);
    }

    public function test_submission_returns_sanitized_stage_timings_and_server_timing_header_without_leaking_secrets_or_pii(): void
    {
        config([
            'services.gemini.enabled'        => true,
            'services.gemini.api_key'        => 'super-secret-perf-key-do-not-expose',
            'services.gemini.model'          => 'gemini-3.8-flash',
            'services.gemini.thinking_level' => 'low',
        ]);

        $capturedPayload = null;
        Http::fake(function ($request) use (&$capturedPayload) {
            $capturedPayload = $request->data();
            return Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'sentiment_label'            => 'neutral',
                            'sentiment_score'            => -0.1,
                            'issue_category'             => 'Non-Academic Concerns',
                            'issue_subcategory'          => 'Cashier / Payment',
                            'classification_explanation' => 'Cashier receipt verification request.',
                            'classification_confidence'  => 0.96,
                            'priority_suggestion'        => 'high',
                            'priority_explanation'       => 'Approaching exam permit deadline.',
                            'summary'                    => 'The student reports not receiving an official receipt after paying 8,500 pesos at Cashier Window 2 on November 18. They request payment verification and receipt issuance before the Friday exam permit deadline.',
                        ]),
                    ]]],
                ]],
                'usageMetadata' => [
                    'promptTokenCount'     => 410,
                    'candidatesTokenCount' => 185,
                    'thoughtsTokenCount'   => 0,
                    'totalTokenCount'      => 595,
                ],
            ], 200);
        });

        $response = $this->actingAs($this->student, 'sanctum')->postJson('/api/concerns', [
            'title'         => '[SYNTHETIC PERF] Delayed Official Receipt for Tuition Payment',
            'description'   => 'I paid my tuition fee of 8,500 pesos on November 18, 2026, at Cashier Window 2 and submitted my deposit slip, but have not received my official receipt before the Friday examination permit deadline.',
            'workflow_type' => 'non_academic',
            'dept_id'       => $this->deptCashier->id,
        ]);

        $response->assertStatus(201);
        $response->assertHeader('Server-Timing');

        // 1. Verify generationConfig optimizations (thinkingLevel=low, responseSchema, maxOutputTokens)
        $this->assertNotNull($capturedPayload);
        $genConfig = $capturedPayload['generationConfig'] ?? [];
        $this->assertSame('application/json', $genConfig['responseMimeType'] ?? null);
        $this->assertSame('low', $genConfig['thinkingConfig']['thinkingLevel'] ?? null);
        $this->assertArrayHasKey('responseSchema', $genConfig);
        $this->assertArrayHasKey('maxOutputTokens', $genConfig);

        // 2. Verify only 1 Gemini request was sent during submission (no redundant recurrence similarity Gemini call)
        Http::assertSentCount(1);

        // 3. Verify sanitized performance_metrics payload
        $metrics = $response->json('performance_metrics');
        $this->assertIsArray($metrics);
        $this->assertSame('sync_gemini', $metrics['ai_mode']);
        $this->assertSame('gemini-3.8-flash', $metrics['model']);
        $this->assertTrue($metrics['gemini_attempted']);
        $this->assertTrue($metrics['gemini_succeeded']);
        $this->assertArrayHasKey('validation_and_routing_ms', $metrics['stage_timings_ms']);
        $this->assertArrayHasKey('db_create_ms', $metrics['stage_timings_ms']);
        $this->assertArrayHasKey('local_analysis_ms', $metrics['stage_timings_ms']);
        $this->assertArrayHasKey('gemini_api_ms', $metrics['stage_timings_ms']);
        $this->assertArrayHasKey('db_finalize_ms', $metrics['stage_timings_ms']);
        $this->assertArrayHasKey('total_request_ms', $metrics['stage_timings_ms']);

        // 4. Verify zero secret/PII leakage in performance_metrics
        $serializedMetrics = (string) json_encode($metrics);
        $this->assertStringNotContainsString('super-secret-perf-key-do-not-expose', $serializedMetrics);
        $this->assertStringNotContainsString('Perf Audit Student', $serializedMetrics);
        $this->assertStringNotContainsString('20269901', $serializedMetrics);
        $this->assertStringNotContainsString('8,500 pesos', $serializedMetrics);

        // 5. Verify atomic submission lock was released in finally block
        $this->assertSame(0, DB::table('cache_locks')->count());
    }

    public function test_case_a_concern_created_and_gemini_throws_fatal_error_still_returns_201_with_saved_summary(): void
    {
        $geminiMock = Mockery::mock(GeminiSentimentService::class);
        $geminiMock->shouldReceive('isAvailable')->andReturn(true);
        $geminiMock->shouldReceive('analyzeConcern')->andThrow(new \Error('Simulated fatal Gemini transport error'));
        $this->app->instance(GeminiSentimentService::class, $geminiMock);

        $response = $this->actingAs($this->student, 'sanctum')->postJson('/api/concerns', [
            'title'         => 'Tuition Ledger Assessment Discrepancy',
            'description'   => 'My student accounting ledger shows an unposted assessment balance of 4,200 pesos after my November 20 installment payment. Please review and update my accounting ledger before final exams.',
            'workflow_type' => 'non_academic',
            'dept_id'       => $this->deptAccounting->id,
        ]);

        // Must return 201 Created, NEVER 500 "Submission failed"
        $response->assertStatus(201);
        $response->assertJsonPath('message', 'Concern submitted successfully.');
        $response->assertJsonPath('ai_fallback_used', true);

        $concernId = (int) $response->json('concern.concern_id');
        $saved = Concern::findOrFail($concernId);

        // Two-phase save ensures the local baseline summary, category, and priority are already persisted!
        $this->assertSame('pending', $saved->status);
        $this->assertSame('complete', $saved->ai_status);
        $this->assertNotEmpty($saved->ai_summary);
        $this->assertNotEmpty($saved->issue_category);
        $this->assertNotEmpty($saved->priority);
        $this->assertSame('local_fallback', $response->json('concern.ai_metadata.source'));
    }

    public function test_case_a_both_ai_engines_failing_still_returns_201_and_exposes_unavailable_status_to_authorized_staff(): void
    {
        $localMock = Mockery::mock(LocalSentimentService::class);
        $localMock->shouldReceive('analyzeConcern')->andThrow(new \RuntimeException('Simulated local analyzer failure'));
        $this->app->instance(LocalSentimentService::class, $localMock);

        $geminiMock = Mockery::mock(GeminiSentimentService::class);
        $geminiMock->shouldReceive('isAvailable')->andReturn(true);
        $geminiMock->shouldReceive('analyzeConcern')->andThrow(new \RuntimeException('Simulated Gemini failure'));
        $this->app->instance(GeminiSentimentService::class, $geminiMock);

        $response = $this->actingAs($this->student, 'sanctum')->postJson('/api/concerns', [
            'title'         => 'Student Accounting Promissory Note Inquiry',
            'description'   => 'Requesting guidance on promissory note validation for my remaining tuition balance at Student Accounting.',
            'workflow_type' => 'non_academic',
            'dept_id'       => $this->deptAccounting->id,
        ]);

        // Even if both AI services throw exceptions, concern creation succeeds with HTTP 201
        $response->assertStatus(201);
        $concernId = (int) $response->json('concern.concern_id');

        $saved = Concern::findOrFail($concernId);
        $this->assertSame('failed', $saved->ai_status);
        $this->assertNull($saved->ai_summary);

        // Authorized staff sees that AI analysis is unavailable
        $staffShow = $this->actingAs($this->accountingStaff, 'sanctum')
            ->getJson("/api/dept-staff/concerns/{$concernId}");
        $staffShow->assertOk();
        $staffShow->assertJsonPath('concern.ai_metadata.status', 'failed');
        $staffShow->assertJsonPath('concern.ai_metadata.label', 'Analysis Failed');
        $staffShow->assertJsonPath('concern.ai_metadata.summary_available', false);
    }

    public function test_case_a_student_retry_does_not_create_duplicate_concerns_and_self_heals_missing_summary(): void
    {
        // Simulate a concern that was created moments ago with missing ai_summary (like REQ-0064)
        $interruptedConcern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unitCcs->id,
            'dept_id'          => $this->deptAccounting->id,
            'target_type'      => 'department',
            'title'            => 'Unposted Tuition Payment in Student Accounting',
            'description'      => 'I paid 6,000 pesos on November 22, 2026, but my Student Accounting balance has not updated. Please verify my payment record.',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'pending',
            'ai_summary'       => null,
            'ai_status'        => 'pending',
            'submitted_at'     => now()->subSeconds(15),
            'last_updated'     => now()->subSeconds(15),
        ]);

        $initialCount = Concern::count();

        // Student clicks Submit again (retry) with the exact same concern payload
        $retryResponse = $this->actingAs($this->student, 'sanctum')->postJson('/api/concerns', [
            'title'         => 'Unposted Tuition Payment in Student Accounting',
            'description'   => 'I paid 6,000 pesos on November 22, 2026, but my Student Accounting balance has not updated. Please verify my payment record.',
            'workflow_type' => 'non_academic',
            'dept_id'       => $this->deptAccounting->id,
        ]);

        $retryResponse->assertStatus(201);
        $retryResponse->assertJsonPath('deduplicated', true);
        $retryResponse->assertJsonPath('concern.concern_id', $interruptedConcern->concern_id);

        // No duplicate concern row was created
        $this->assertSame($initialCount, Concern::count());

        // And the previously missing ai_summary on the interrupted concern was automatically self-healed!
        $healed = $interruptedConcern->fresh();
        $this->assertSame('complete', $healed->ai_status);
        $this->assertNotEmpty($healed->ai_summary);

        // Verify that a genuinely different concern submitted by the same student within the 90-second window is NOT blocked
        $distinctResponse = $this->actingAs($this->student, 'sanctum')->postJson('/api/concerns', [
            'title'         => 'Request for Promissory Note Clearance Form',
            'description'   => 'I would like to request a promissory note form for my second installment examination permit.',
            'workflow_type' => 'non_academic',
            'dept_id'       => $this->deptAccounting->id,
        ]);

        $distinctResponse->assertStatus(201);
        $this->assertNull($distinctResponse->json('deduplicated'));
        $this->assertNotSame($interruptedConcern->concern_id, $distinctResponse->json('concern.concern_id'));
        $this->assertSame($initialCount + 1, Concern::count());
    }

    public function test_case_b_genuine_concern_creation_failure_returns_422_and_does_not_claim_success(): void
    {
        $initialCount = Concern::count();

        // Missing required dept_id for non_academic concern
        $response = $this->actingAs($this->student, 'sanctum')->postJson('/api/concerns', [
            'title'         => 'Incomplete Non-Academic Submission',
            'description'   => 'Submitting without selecting an operational department.',
            'workflow_type' => 'non_academic',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['dept_id']);
        $this->assertSame($initialCount, Concern::count());
    }

    public function test_async_submission_mode_saves_baseline_immediately_and_enriches_via_background_job_safely(): void
    {
        config([
            'services.gemini.enabled'          => true,
            'services.gemini.api_key'          => 'synthetic-async-test-key',
            'services.gemini.model'            => 'gemini-3.8-flash',
            'services.gemini.async_submission' => true,
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'sentiment_label'            => 'negative',
                            'sentiment_score'            => -0.45,
                            'issue_category'             => 'Academic Concerns',
                            'issue_subcategory'          => 'Classroom Issues',
                            'classification_explanation' => 'Classroom projector equipment failure.',
                            'classification_confidence'  => 0.95,
                            'priority_suggestion'        => 'medium',
                            'priority_explanation'       => 'Disrupts classroom lecture presentation.',
                            'summary'                    => 'The student reports that the projector in Room 205 repeatedly shuts down during laboratory classes. They request an inspection and repair before the upcoming presentation.',
                        ]),
                    ]]],
                ]],
                'usageMetadata' => ['totalTokenCount' => 310],
            ], 200),
        ]);

        $response = $this->actingAs($this->student, 'sanctum')->postJson('/api/concerns', [
            'title'         => '[SYNTHETIC ASYNC] Projector shutting down in Room 205',
            'description'   => 'During our laboratory class in Room 205, the projector repeatedly shuts down after ten minutes. We request an inspection and repair before our next presentation.',
            'workflow_type' => 'academic',
        ]);

        $response->assertStatus(201);
        $this->assertSame('async_deferred', $response->json('performance_metrics.ai_mode'));

        $concernId = (int) $response->json('concern.concern_id');
        $fresh = Concern::findOrFail($concernId);

        // dispatchAfterResponse executes before response completes in test runner, upgrading the summary
        $this->assertSame('complete', $fresh->ai_status);
        $this->assertStringContainsString('projector in Room 205', (string) $fresh->ai_summary);

        $log = DB::table('sentiment_logs')->where('concern_id', $concernId)->orderByDesc('id')->first();
        $this->assertNotNull($log);
        $this->assertSame(310, (int) $log->api_tokens_used);
    }

    public function test_async_job_preserves_local_baseline_if_gemini_fails(): void
    {
        config([
            'services.gemini.enabled' => true,
            'services.gemini.api_key' => 'synthetic-async-fail-key',
            'services.gemini.model'   => 'gemini-3.8-flash',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['code' => 503, 'status' => 'UNAVAILABLE'],
            ], 503),
        ]);

        $concern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unitCcs->id,
            'target_type'      => 'department',
            'title'            => 'Broken ceiling fan in Room 204',
            'description'      => 'The ceiling fan in Room 204 stopped working this morning and the room is very hot. Please repair.',
            'category'         => 'academic_units',
            'workflow_type'    => 'academic',
            'status'           => 'pending',
            'ai_summary'       => 'The student reports a non-functioning ceiling fan in Room 204. They request an inspection and repair.',
            'ai_status'        => 'processing',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        $job = new AnalyzeConcernAiJob((int) $concern->concern_id);
        $job->handle(
            app(GeminiSentimentService::class),
            app(LocalSentimentService::class),
            app(RecurrenceDetectionService::class)
        );

        $fresh = $concern->fresh();
        $this->assertSame('complete', $fresh->ai_status);
        $this->assertNotEmpty($fresh->ai_summary);
    }
}
