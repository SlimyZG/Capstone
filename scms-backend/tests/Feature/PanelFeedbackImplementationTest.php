<?php

namespace Tests\Feature;

use App\Models\AcademicUnit;
use App\Models\ClassList;
use App\Models\Concern;
use App\Models\ConcernRouting;
use App\Models\Department;
use App\Models\PriorityTerm;
use App\Models\PriorityTermAuditLog;
use App\Models\Program;
use App\Models\User;
use App\Services\LocalSentimentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PanelFeedbackImplementationTest extends TestCase
{
    use RefreshDatabase;

    private AcademicUnit $ccsUnit;
    private AcademicUnit $engineeringUnit;
    private Program $bsitProgram;
    private Program $bsceProgram;
    private Department $pcoDept;
    private Department $edpDept;
    private Department $saoDept;
    private User $ccsDean;
    private User $engDean;
    private User $pcoStaff;
    private User $edpStaff;
    private User $saoUser;
    private User $existingStudent;
    private Concern $existingConcern;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ccsUnit = AcademicUnit::create(['name' => 'Computer Studies']);
        $this->engineeringUnit = AcademicUnit::create(['name' => 'Engineering']);

        $this->bsitProgram = Program::create([
            'academic_unit_id' => $this->ccsUnit->id,
            'code' => 'BSIT',
            'name' => 'Bachelor of Science in Information Technology',
            'is_active' => true,
        ]);

        $this->bsceProgram = Program::create([
            'academic_unit_id' => $this->engineeringUnit->id,
            'code' => 'BSCE',
            'name' => 'Bachelor of Science in Civil Engineering',
            'is_active' => true,
        ]);

        $this->pcoDept = Department::create(['name' => 'PCO']);
        $this->edpDept = Department::create(['name' => 'EDP']);
        $this->saoDept = Department::create(['name' => 'SAO']);

        $this->ccsDean = User::create([
            'name' => 'CCS Dean',
            'email' => 'dean.ccs@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'dean',
            'academic_unit_id' => $this->ccsUnit->id,
        ]);

        $this->engDean = User::create([
            'name' => 'Engineering Dean',
            'email' => 'dean.eng@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'dean',
            'academic_unit_id' => $this->engineeringUnit->id,
        ]);

        $this->pcoStaff = User::create([
            'name' => 'PCO Staff',
            'email' => 'staff.pco@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'dept_staff',
            'dept_id' => $this->pcoDept->id,
        ]);

        $this->edpStaff = User::create([
            'name' => 'EDP Staff',
            'email' => 'staff.edp@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'dept_staff',
            'dept_id' => $this->edpDept->id,
        ]);

        $this->saoUser = User::create([
            'name' => 'SAO Officer',
            'email' => 'sao@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'sao',
            'dept_id' => $this->saoDept->id,
        ]);

        ClassList::create([
            'student_id_number' => '20261001',
            'academic_unit_id' => $this->ccsUnit->id,
            'program_id' => $this->bsitProgram->id,
            'last_name' => 'DELA CRUZ',
            'first_name' => 'JUAN',
            'middle_initial' => 'M',
            'course' => 'BSIT',
            'year_level' => 3,
            'academic_term' => '1st Semester, A.Y. 2026-2027',
        ]);

        ClassList::create([
            'student_id_number' => '20261002',
            'academic_unit_id' => $this->ccsUnit->id,
            'program_id' => $this->bsitProgram->id,
            'last_name' => 'SANTOS',
            'first_name' => 'MARIA',
            'middle_initial' => 'A',
            'course' => 'BSIT',
            'year_level' => 2,
            'academic_term' => '1st Semester, A.Y. 2026-2027',
        ]);

        $this->existingStudent = User::create([
            'name' => 'Juan M. Dela Cruz',
            'email' => 'juan.existing@uclm.edu.ph',
            'student_id_number' => '20261001',
            'password' => Hash::make('ExistingSecret123!'),
            'role' => 'student',
            'academic_unit_id' => $this->ccsUnit->id,
            'program_id' => $this->bsitProgram->id,
        ]);

        $this->existingConcern = Concern::create([
            'student_id' => $this->existingStudent->id,
            'academic_unit_id' => $this->ccsUnit->id,
            'dept_id' => $this->saoDept->id,
            'target_type' => 'department',
            'workflow_type' => 'non_academic',
            'title' => 'Existing Concern For Override And Preservation',
            'description' => 'Existing concern description preserved across panel updates.',
            'category' => 'sao',
            'status' => 'pending',
            'priority' => 'medium',
            'ai_priority' => 'medium',
            'ai_priority_explanation' => 'Baseline medium priority.',
            'submitted_at' => now(),
            'last_updated' => now(),
        ]);

        ConcernRouting::create([
            'concern_id' => $this->existingConcern->concern_id,
            'action' => 'submitted_non_academic',
            'performed_by' => $this->existingStudent->id,
            'notes' => 'Submitted prior to panel updates.',
        ]);
    }

    /**
     * Test 1: Program dropdown uses configured program records.
     */
    public function test_01_program_dropdown_uses_configured_program_records(): void
    {
        $publicRes = $this->getJson('/api/programs?academic_unit_id=' . $this->ccsUnit->id);
        $publicRes->assertOk()
            ->assertJsonCount(1, 'programs')
            ->assertJsonPath('programs.0.code', 'BSIT')
            ->assertJsonPath('programs.0.name', 'Bachelor of Science in Information Technology');

        $deanRes = $this->actingAs($this->ccsDean, 'sanctum')->getJson('/api/dean/class-list');
        $deanRes->assertOk()
            ->assertJsonCount(1, 'programs')
            ->assertJsonPath('programs.0.code', 'BSIT');
    }

    /**
     * Test 2: BSIT is associated with the correct academic unit (Computer Studies).
     */
    public function test_02_bsit_is_associated_with_correct_academic_unit(): void
    {
        $bsit = Program::with('academicUnit')->where('code', 'BSIT')->first();
        $this->assertNotNull($bsit);
        $this->assertSame($this->ccsUnit->id, $bsit->academic_unit_id);
        $this->assertSame('Computer Studies', $bsit->academicUnit->name);

        // Registering BSIT student links user.program_id to BSIT automatically
        $res = $this->postJson('/api/register', [
            'name' => 'Maria A. Santos',
            'student_id_number' => '20261002',
            'academic_unit_id' => $this->ccsUnit->id,
            'program_id' => $this->bsitProgram->id,
            'email' => 'maria.santos@uclm.edu.ph',
            'password' => 'StudentPass123!',
            'password_confirmation' => 'StudentPass123!',
        ]);

        $res->assertCreated()
            ->assertJsonPath('user.program_id', $this->bsitProgram->id)
            ->assertJsonPath('user.program.code', 'BSIT');
    }

    /**
     * Test 3: Invalid program/academic-unit combinations are rejected.
     */
    public function test_03_invalid_program_and_academic_unit_combinations_are_rejected(): void
    {
        // BSCE (Engineering) submitted with Computer Studies academic_unit_id on verify
        $this->postJson('/api/register/verify-student-id', [
            'student_id_number' => '20261002',
            'academic_unit_id' => $this->ccsUnit->id,
            'program_id' => $this->bsceProgram->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['program_id']);

        // BSCE (Engineering) submitted with Computer Studies academic_unit_id on register
        $this->postJson('/api/register', [
            'name' => 'Maria A. Santos',
            'student_id_number' => '20261002',
            'academic_unit_id' => $this->ccsUnit->id,
            'program_id' => $this->bsceProgram->id,
            'email' => 'maria.invalid@uclm.edu.ph',
            'password' => 'StudentPass123!',
            'password_confirmation' => 'StudentPass123!',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['program_id']);

        // CCS Dean attempting to add a student with Engineering's BSCE program_id
        $this->actingAs($this->ccsDean, 'sanctum')
            ->postJson('/api/dean/class-list', [
                'student_id_number' => '20269988',
                'program_id' => $this->bsceProgram->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['program_id']);
    }

    /**
     * Test 4: Sentiment analysis correctly interprets safety-related context (including electrical shock,
     * damaged outlet without injury, already repaired electrical issue, and ambiguous low-confidence input).
     */
    public function test_04_sentiment_analysis_correctly_interprets_safety_related_context(): void
    {
        $service = new LocalSentimentService();

        // 4a. Reported electrical shock injury (including colloquial "electrical hurt")
        $injuryResult = $service->analyzeConcern(
            'Electrical hurt in Room 302',
            'A student got shocked and suffered an electrical shock injury from a sparking outlet in Room 302 during class.',
            'non_academic'
        );
        $this->assertSame('critical', $injuryResult['priority_suggestion']);
        $this->assertLessThan(-0.4, $injuryResult['sentiment_score']);
        $this->assertContains($injuryResult['sentiment_label'], ['negative', 'urgent']);
        $this->assertSame('Non-Academic Concerns', $injuryResult['issue_category']);
        $this->assertSame('Safety and Security', $injuryResult['issue_subcategory']);
        $this->assertGreaterThanOrEqual(0.75, $injuryResult['classification_confidence']);

        // 4b. Damaged electrical outlet without a reported injury -> High (not automatic Critical)
        $damagedOutletResult = $service->analyzeConcern(
            'Damaged electrical outlet in Room 205',
            'There is a damaged electrical outlet near the back row of Room 205. No one was injured, but it needs maintenance inspection soon.',
            'non_academic'
        );
        $this->assertSame('high', $damagedOutletResult['priority_suggestion']);
        $this->assertNotSame('critical', $damagedOutletResult['priority_suggestion']);

        // 4c. Already repaired electrical issue -> Low priority & non-negative/calm sentiment
        $repairedResult = $service->analyzeConcern(
            'Electrical outlet follow-up',
            'Thank you, the electrical outlet in Room 205 has already been repaired yesterday and is now safe. Just confirming for records.',
            'non_academic'
        );
        $this->assertSame('low', $repairedResult['priority_suggestion']);
        $this->assertGreaterThanOrEqual(0.0, $repairedResult['sentiment_score']);
        $this->assertContains($repairedResult['sentiment_label'], ['neutral', 'positive']);

        // 4d. Ambiguous/vague short input retains honest moderate/low confidence (not artificially inflated)
        $ambiguousResult = $service->analyzeConcern('electrical', 'concern', 'non_academic');
        $this->assertLessThanOrEqual(0.60, $ambiguousResult['classification_confidence']);
    }

    /**
     * Test 5: Negated safety expressions do not trigger false Critical classifications.
     */
    public function test_05_negated_safety_expressions_do_not_trigger_false_critical_classifications(): void
    {
        $service = new LocalSentimentService();

        $negatedResult = $service->analyzeConcern(
            'Classroom power flicker report',
            'The lights flickered briefly in Room 401. Nobody was injured and no one got hurt. There is no fire or hazard, just requesting a routine check.',
            'non_academic'
        );

        $this->assertNotSame('critical', $negatedResult['priority_suggestion']);
        $this->assertNotSame('urgent', $negatedResult['sentiment_label']);
    }

    /**
     * Test 6: Dean can manage (add, edit, activate, deactivate) priority terms within their academic unit.
     */
    public function test_06_dean_can_manage_priority_terms_within_academic_unit(): void
    {
        // Create
        $createRes = $this->actingAs($this->ccsDean, 'sanctum')
            ->postJson('/api/dean/priority-terms', [
                'term' => 'capstone defense outage',
                'issue_category' => 'Academic Concerns',
                'recommended_priority' => 'high',
                'description' => 'Disruptions affecting scheduled capstone defenses.',
            ]);

        $createRes->assertCreated()
            ->assertJsonPath('term.scope_type', 'academic_unit')
            ->assertJsonPath('term.academic_unit_id', $this->ccsUnit->id)
            ->assertJsonPath('term.recommended_priority', 'high')
            ->assertJsonPath('term.is_active', true);

        $termId = $createRes->json('term.id');

        // Edit
        $this->actingAs($this->ccsDean, 'sanctum')
            ->putJson("/api/dean/priority-terms/{$termId}", [
                'term' => 'capstone defense outage',
                'issue_category' => 'Academic Concerns',
                'recommended_priority' => 'critical',
                'description' => 'Updated explanation for defense outages.',
            ])
            ->assertOk()
            ->assertJsonPath('term.recommended_priority', 'critical');

        // Deactivate & Reactivate
        $this->actingAs($this->ccsDean, 'sanctum')
            ->patchJson("/api/dean/priority-terms/{$termId}/toggle")
            ->assertOk()
            ->assertJsonPath('term.is_active', false);

        $this->actingAs($this->ccsDean, 'sanctum')
            ->patchJson("/api/dean/priority-terms/{$termId}/toggle")
            ->assertOk()
            ->assertJsonPath('term.is_active', true);

        // Audit logs recorded for all 4 actions
        $this->assertSame(4, PriorityTermAuditLog::where('priority_term_id', $termId)->count());
    }

    /**
     * Test 7: Department Staff can manage priority terms within their assigned department.
     */
    public function test_07_dept_staff_can_manage_priority_terms_within_assigned_department(): void
    {
        $createRes = $this->actingAs($this->pcoStaff, 'sanctum')
            ->postJson('/api/dept-staff/priority-terms', [
                'term' => 'generator fuel leak',
                'issue_category' => 'Non-Academic Concerns',
                'recommended_priority' => 'high',
                'description' => 'Maintenance alert for campus generator.',
            ]);

        $createRes->assertCreated()
            ->assertJsonPath('term.scope_type', 'department')
            ->assertJsonPath('term.dept_id', $this->pcoDept->id)
            ->assertJsonPath('term.is_active', true);

        $termId = $createRes->json('term.id');

        $this->actingAs($this->pcoStaff, 'sanctum')
            ->putJson("/api/dept-staff/priority-terms/{$termId}", [
                'term' => 'generator fuel leak',
                'issue_category' => 'Non-Academic Concerns',
                'recommended_priority' => 'critical',
                'description' => 'Updated PCO guidance.',
            ])
            ->assertOk()
            ->assertJsonPath('term.recommended_priority', 'critical');

        $this->actingAs($this->pcoStaff, 'sanctum')
            ->patchJson("/api/dept-staff/priority-terms/{$termId}/toggle")
            ->assertOk()
            ->assertJsonPath('term.is_active', false);

        $this->assertSame(3, PriorityTermAuditLog::where('priority_term_id', $termId)->count());
    }

    /**
     * Test 8: Department Staff cannot edit or toggle another department's terms.
     */
    public function test_08_dept_staff_cannot_edit_other_departments_terms(): void
    {
        $pcoTerm = PriorityTerm::create([
            'term' => 'breaker panel overheating',
            'normalized_term' => 'breaker panel overheating',
            'issue_category' => 'Non-Academic Concerns',
            'recommended_priority' => 'high',
            'scope_type' => 'department',
            'dept_id' => $this->pcoDept->id,
            'is_active' => true,
            'created_by' => $this->pcoStaff->id,
            'updated_by' => $this->pcoStaff->id,
        ]);

        // EDP staff cannot see, update, or toggle PCO's term
        $listRes = $this->actingAs($this->edpStaff, 'sanctum')->getJson('/api/dept-staff/priority-terms')->assertOk();
        $this->assertNotContains($pcoTerm->id, collect($listRes->json('terms'))->pluck('id')->all());

        $this->actingAs($this->edpStaff, 'sanctum')
            ->putJson("/api/dept-staff/priority-terms/{$pcoTerm->id}", [
                'term' => 'tampered term',
                'recommended_priority' => 'low',
            ])
            ->assertForbidden();

        $this->actingAs($this->edpStaff, 'sanctum')
            ->patchJson("/api/dept-staff/priority-terms/{$pcoTerm->id}/toggle")
            ->assertForbidden();
    }

    /**
     * Test 9: Dean cannot edit or toggle another academic unit's terms.
     */
    public function test_09_dean_cannot_edit_another_academic_units_terms(): void
    {
        $ccsTerm = PriorityTerm::create([
            'term' => 'compiler lab crash',
            'normalized_term' => 'compiler lab crash',
            'issue_category' => 'Academic Concerns',
            'recommended_priority' => 'high',
            'scope_type' => 'academic_unit',
            'academic_unit_id' => $this->ccsUnit->id,
            'is_active' => true,
            'created_by' => $this->ccsDean->id,
            'updated_by' => $this->ccsDean->id,
        ]);

        $listRes = $this->actingAs($this->engDean, 'sanctum')->getJson('/api/dean/priority-terms')->assertOk();
        $this->assertNotContains($ccsTerm->id, collect($listRes->json('terms'))->pluck('id')->all());

        $this->actingAs($this->engDean, 'sanctum')
            ->putJson("/api/dean/priority-terms/{$ccsTerm->id}", [
                'term' => 'tampered unit term',
                'recommended_priority' => 'low',
            ])
            ->assertForbidden();

        $this->actingAs($this->engDean, 'sanctum')
            ->patchJson("/api/dean/priority-terms/{$ccsTerm->id}/toggle")
            ->assertForbidden();
    }

    /**
     * Test 10: Priority terms influence AI recommendations without bypassing contextual analysis.
     */
    public function test_10_priority_terms_influence_ai_recommendations_without_bypassing_context(): void
    {
        $service = new LocalSentimentService();

        $scopedTerms = [
            [
                'term' => 'thesis server timeout',
                'normalized_term' => 'thesis server timeout',
                'issue_category' => null,
                'recommended_priority' => 'critical',
                'description' => 'Thesis repository timeout during defense week.',
            ],
        ];

        // 10a. Unnegated match WITHOUT corroborating mass/safety severity elevates to High (NOT keyword-only Critical!)
        $elevated = $service->analyzeConcern(
            'Thesis server timeout notice',
            'I experienced a thesis server timeout while uploading my draft chapter.',
            'academic',
            $scopedTerms
        );
        $this->assertSame('high', $elevated['priority_suggestion']);
        $this->assertStringContainsString('thesis server timeout', strtolower($elevated['priority_explanation']));

        // 10b. Corroborated by high-impact context ("multiple students", "cannot access") reaches Critical
        $corroborated = $service->analyzeConcern(
            'Thesis server timeout affecting class',
            'Multiple students cannot access the repository due to a thesis server timeout.',
            'academic',
            $scopedTerms
        );
        $this->assertSame('critical', $corroborated['priority_suggestion']);

        // 10c. Negated or already-resolved mention does NOT escalate priority
        $negated = $service->analyzeConcern(
            'Thesis upload confirmation',
            'There was no thesis server timeout today and the upload issue has already been resolved.',
            'academic',
            $scopedTerms
        );
        $this->assertSame('low', $negated['priority_suggestion']);
    }

    /**
     * Test 11: Existing SAO and Dean priority override permissions remain intact.
     */
    public function test_11_existing_sao_and_dean_priority_override_permissions_remain_intact(): void
    {
        // SAO can override priority on its assigned concern
        $this->actingAs($this->saoUser, 'sanctum')
            ->postJson("/api/sao/concerns/{$this->existingConcern->concern_id}/priority-override", [
                'priority' => 'high',
                'reason' => 'Escalated by SAO based on verified student welfare risk.',
            ])
            ->assertOk()
            ->assertJsonPath('concern.priority', 'high')
            ->assertJsonPath('concern.is_priority_overridden', true);

        // Dean can override priority on an escalated concern in their academic unit
        $academicConcern = Concern::create([
            'student_id' => $this->existingStudent->id,
            'academic_unit_id' => $this->ccsUnit->id,
            'target_type' => 'academic',
            'workflow_type' => 'academic',
            'title' => 'Escalated CCS Academic Concern',
            'description' => 'Lab schedule conflict affecting BSIT section.',
            'category' => 'academic_units',
            'status' => 'escalated',
            'priority' => 'medium',
            'ai_priority' => 'medium',
            'submitted_at' => now(),
            'last_updated' => now(),
        ]);

        $this->actingAs($this->ccsDean, 'sanctum')
            ->postJson("/api/dean/concerns/{$academicConcern->concern_id}/priority-override", [
                'priority' => 'critical',
                'reason' => 'Dean verified urgent impact on graduating BSIT students.',
            ])
            ->assertOk()
            ->assertJsonPath('concern.priority', 'critical')
            ->assertJsonPath('concern.is_priority_overridden', true);
    }

    /**
     * Test 12: Priority is exposed to authorized concern detail endpoints and rendered at top of authorized UI pages.
     */
    public function test_12_priority_is_displayed_at_top_of_authorized_concern_detail_pages(): void
    {
        // Backend authorized detail endpoints return priority
        $this->actingAs($this->saoUser, 'sanctum')
            ->getJson("/api/sao/concerns/{$this->existingConcern->concern_id}")
            ->assertOk()
            ->assertJsonPath('concern.priority', 'medium');

        // Frontend concern detail pages place PriorityBadge in the header with data-testid="concern-header-priority"
        $frontendBase = base_path('../scms-frontend/src/pages');
        foreach (['DeptStaffConcernDetails.jsx', 'DeanConcernDetails.jsx', 'SaoConcernDetails.jsx'] as $pageFile) {
            $content = file_get_contents($frontendBase . DIRECTORY_SEPARATOR . $pageFile);
            $this->assertNotFalse($content, "Expected {$pageFile} to exist.");
            $this->assertStringContainsString('data-testid="concern-header-priority"', $content);
            // Ensure PriorityBadge is rendered once (top header only, no duplicate in lower metadata card)
            $this->assertSame(1, substr_count($content, '<PriorityBadge'), "{$pageFile} should render PriorityBadge once in the top header.");
        }
    }

    /**
     * Test 13: Student privacy restrictions remain intact.
     */
    public function test_13_student_privacy_restrictions_remain_intact(): void
    {
        // Students cannot access Dean or Dept Staff priority terminology endpoints
        $this->actingAs($this->existingStudent, 'sanctum')
            ->getJson('/api/dean/priority-terms')
            ->assertForbidden();

        $this->actingAs($this->existingStudent, 'sanctum')
            ->getJson('/api/dept-staff/priority-terms')
            ->assertForbidden();

        // Student concern detail endpoint hides internal AI priority reasoning & override fields
        $studentConcernRes = $this->actingAs($this->existingStudent, 'sanctum')
            ->getJson("/api/concerns/{$this->existingConcern->concern_id}")
            ->assertOk();

        $concernData = $studentConcernRes->json('concern');
        $this->assertArrayNotHasKey('ai_priority', $concernData);
        $this->assertArrayNotHasKey('ai_priority_explanation', $concernData);
        $this->assertArrayNotHasKey('priority_override_reason', $concernData);
        $this->assertArrayNotHasKey('classification_explanation', $concernData);
    }

    /**
     * Test 14: Existing accounts, concerns, and historical relationships remain unchanged after additive migrations.
     */
    public function test_14_existing_accounts_concerns_and_historical_relationships_remain_unchanged(): void
    {
        $this->assertTrue(Schema::hasTable('programs'));
        $this->assertTrue(Schema::hasTable('priority_terms'));
        $this->assertTrue(Schema::hasTable('priority_term_audit_logs'));
        $this->assertTrue(Schema::hasColumn('class_lists', 'program_id'));
        $this->assertTrue(Schema::hasColumn('users', 'program_id'));

        $student = User::find($this->existingStudent->id);
        $this->assertNotNull($student);
        $this->assertTrue(Hash::check('ExistingSecret123!', $student->password));
        $this->assertSame('20261001', $student->student_id_number);

        $concern = Concern::with(['student', 'routingHistory'])->find($this->existingConcern->concern_id);
        $this->assertNotNull($concern);
        $this->assertSame($this->existingStudent->id, $concern->student_id);
        $this->assertCount(1, $concern->routingHistory);
    }
}
