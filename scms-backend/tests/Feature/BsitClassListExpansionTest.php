<?php

namespace Tests\Feature;

use App\Models\AcademicUnit;
use App\Models\ClassList;
use App\Models\Concern;
use App\Models\ConcernRouting;
use App\Models\Department;
use App\Models\Message;
use App\Models\User;
use App\Services\ClassListImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class BsitClassListExpansionTest extends TestCase
{
    use RefreshDatabase;

    private AcademicUnit $ccsUnit;
    private AcademicUnit $marineUnit;
    private Department $registrarDept;
    private User $ccsDean;
    private User $marineDean;
    private User $existingBsitStudent;
    private User $existingNonBsitStudent;
    private string $existingBsitPasswordHash;
    private string $existingNonBsitPasswordHash;
    private ClassList $existingBsitClassList;
    private ClassList $existingNonBsitClassList;
    private Concern $existingConcern;
    private Message $existingMessage;
    private string $existingNotificationId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ccsUnit = AcademicUnit::create([
            'name' => 'Computer Studies',
            'code' => 'CCS',
        ]);

        $this->marineUnit = AcademicUnit::create([
            'name' => 'Marine Transportation',
            'code' => 'CMT',
        ]);

        $this->registrarDept = Department::create([
            'name' => 'Registrar Office',
            'code' => 'REG',
        ]);

        $this->ccsDean = User::create([
            'name' => 'CCS Dean',
            'email' => 'dean.ccs@uclm.edu.ph',
            'password' => Hash::make('DeanPassword123!'),
            'role' => 'dean',
            'academic_unit_id' => $this->ccsUnit->id,
        ]);

        $this->marineDean = User::create([
            'name' => 'Marine Dean',
            'email' => 'dean.marine@uclm.edu.ph',
            'password' => Hash::make('DeanPassword123!'),
            'role' => 'dean',
            'academic_unit_id' => $this->marineUnit->id,
        ]);

        // Existing BSIT student ID that also appears in BSIT_Class_List_Filtered.xlsx (row 5: 27207646, ROMANO, HANA B, BSIT, Year 1)
        $this->existingBsitClassList = ClassList::create([
            'student_id_number' => '27207646',
            'academic_unit_id' => $this->ccsUnit->id,
        ]);

        // Existing student outside the BSIT roster
        $this->existingNonBsitClassList = ClassList::create([
            'student_id_number' => '20249999',
            'academic_unit_id' => $this->marineUnit->id,
        ]);

        $this->existingBsitPasswordHash = Hash::make('ExistingBsitSecret123!');
        $this->existingBsitStudent = User::create([
            'name' => 'Hana B. Romano (Existing Account)',
            'email' => 'hana.existing@uclm.edu.ph',
            'student_id_number' => '27207646',
            'password' => $this->existingBsitPasswordHash,
            'role' => 'student',
            'academic_unit_id' => $this->ccsUnit->id,
        ]);
        // Force exact password hash so we can assert byte-for-byte preservation
        DB::table('users')
            ->where('id', $this->existingBsitStudent->id)
            ->update(['password' => $this->existingBsitPasswordHash]);
        $this->existingBsitStudent->refresh();

        $this->existingNonBsitPasswordHash = Hash::make('ExistingMarineSecret123!');
        $this->existingNonBsitStudent = User::create([
            'name' => 'Marine Student Outside BSIT',
            'email' => 'marine.existing@uclm.edu.ph',
            'student_id_number' => '20249999',
            'password' => $this->existingNonBsitPasswordHash,
            'role' => 'student',
            'academic_unit_id' => $this->marineUnit->id,
        ]);
        DB::table('users')
            ->where('id', $this->existingNonBsitStudent->id)
            ->update(['password' => $this->existingNonBsitPasswordHash]);
        $this->existingNonBsitStudent->refresh();

        $this->existingConcern = Concern::create([
            'student_id' => $this->existingBsitStudent->id,
            'academic_unit_id' => $this->ccsUnit->id,
            'target_type' => 'academic',
            'dept_id' => $this->registrarDept->id,
            'title' => 'Existing Student Concern Before BSIT Import',
            'description' => 'This concern must remain linked to the original student after migration and BSIT import.',
            'category' => 'Academic',
            'status' => 'Submitted',
            'priority' => 'Medium',
            'submitted_at' => now(),
            'last_updated' => now(),
        ]);

        ConcernRouting::create([
            'concern_id' => $this->existingConcern->concern_id,
            'action' => 'Submitted',
            'performed_by' => $this->existingBsitStudent->id,
            'notes' => 'Initial submission recorded prior to BSIT class list expansion.',
        ]);

        $this->existingMessage = Message::create([
            'concern_id' => $this->existingConcern->concern_id,
            'sender_id' => $this->existingBsitStudent->id,
            'body' => 'Existing student message that must remain intact.',
            'is_internal' => false,
        ]);

        $this->existingNotificationId = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $this->existingNotificationId,
            'type' => 'App\\Notifications\\ConcernStatusNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $this->existingBsitStudent->id,
            'data' => json_encode([
                'concern_id' => $this->existingConcern->concern_id,
                'title' => $this->existingConcern->title,
                'message' => 'Your concern has been received.',
            ]),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Helper to build an UploadedFile pointing to a copy of the real BSIT workbook
     * or a synthetic multi-sheet XLSX if run in an environment without the private file.
     */
    private function getBsitWorkbookUploadedFile(): UploadedFile
    {
        $realWorkbookPath = storage_path('app/private/class-list-import/BSIT_Class_List_Filtered.xlsx');
        $this->assertFileExists($realWorkbookPath, 'The private BSIT workbook must exist locally for verification.');

        $tempCopy = tempnam(sys_get_temp_dir(), 'bsit_roster_') . '.xlsx';
        copy($realWorkbookPath, $tempCopy);

        return new UploadedFile(
            $tempCopy,
            'BSIT_Class_List_Filtered.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }

    /**
     * Test 1: Existing student accounts remain unchanged after schema migration.
     */
    public function test_1_existing_student_accounts_remain_unchanged_after_schema_migration(): void
    {
        $this->assertTrue(Schema::hasColumns('class_lists', [
            'student_id_number',
            'academic_unit_id',
            'last_name',
            'first_name',
            'middle_initial',
            'course',
            'year_level',
            'academic_term',
        ]));

        $student = User::find($this->existingBsitStudent->id);
        $this->assertNotNull($student);
        $this->assertSame('Hana B. Romano (Existing Account)', $student->name);
        $this->assertSame('hana.existing@uclm.edu.ph', $student->email);
        $this->assertSame('27207646', $student->student_id_number);
        $this->assertSame('student', $student->role);
        $this->assertSame($this->ccsUnit->id, $student->academic_unit_id);
    }

    /**
     * Test 2: Existing user IDs and passwords remain unchanged after BSIT roster import.
     */
    public function test_2_existing_user_ids_and_passwords_remain_unchanged(): void
    {
        $originalBsitUserId = $this->existingBsitStudent->id;
        $originalNonBsitUserId = $this->existingNonBsitStudent->id;

        $file = $this->getBsitWorkbookUploadedFile();

        $response = $this->actingAs($this->ccsDean, 'sanctum')->postJson('/api/dean/class-list/upload', [
            'file' => $file,
            'academic_term' => '1st Semester, A.Y. 2026-2027',
            'confirm_term' => true,
        ]);

        $response->assertOk();

        $bsitAfter = User::where('student_id_number', '27207646')->first();
        $nonBsitAfter = User::where('student_id_number', '20249999')->first();

        $this->assertNotNull($bsitAfter);
        $this->assertNotNull($nonBsitAfter);
        $this->assertSame($originalBsitUserId, $bsitAfter->id);
        $this->assertSame($originalNonBsitUserId, $nonBsitAfter->id);
        $this->assertSame($this->existingBsitPasswordHash, $bsitAfter->password);
        $this->assertSame($this->existingNonBsitPasswordHash, $nonBsitAfter->password);
        $this->assertTrue(Hash::check('ExistingBsitSecret123!', $bsitAfter->password));
        $this->assertTrue(Hash::check('ExistingMarineSecret123!', $nonBsitAfter->password));
    }

    /**
     * Test 3: Existing concerns remain connected to their original students.
     */
    public function test_3_existing_concerns_remain_connected_to_their_original_students(): void
    {
        $file = $this->getBsitWorkbookUploadedFile();

        $this->actingAs($this->ccsDean, 'sanctum')->postJson('/api/dean/class-list/upload', [
            'file' => $file,
            'academic_term' => '1st Semester, A.Y. 2026-2027',
            'confirm_term' => true,
        ])->assertOk();

        $concern = Concern::with(['student', 'routingHistory'])->find($this->existingConcern->concern_id);
        $this->assertNotNull($concern);
        $this->assertSame($this->existingBsitStudent->id, $concern->student_id);
        $this->assertSame('27207646', $concern->student->student_id_number);
        $this->assertSame('Existing Student Concern Before BSIT Import', $concern->title);
        $this->assertCount(1, $concern->routingHistory);
    }

    /**
     * Test 4: Existing student messages and notifications remain intact.
     */
    public function test_4_existing_student_messages_and_notifications_remain_intact(): void
    {
        $file = $this->getBsitWorkbookUploadedFile();

        $this->actingAs($this->ccsDean, 'sanctum')->postJson('/api/dean/class-list/upload', [
            'file' => $file,
            'academic_term' => '1st Semester, A.Y. 2026-2027',
            'confirm_term' => true,
        ])->assertOk();

        $message = Message::find($this->existingMessage->id);
        $this->assertNotNull($message);
        $this->assertSame($this->existingConcern->concern_id, $message->concern_id);
        $this->assertSame($this->existingBsitStudent->id, $message->sender_id);
        $this->assertSame('Existing student message that must remain intact.', $message->body);

        $notification = DB::table('notifications')->where('id', $this->existingNotificationId)->first();
        $this->assertNotNull($notification);
        $this->assertSame($this->existingBsitStudent->id, (int) $notification->notifiable_id);
    }

    /**
     * Test 5: Existing class-list records are preserved.
     */
    public function test_5_existing_class_list_records_are_preserved(): void
    {
        $originalBsitClassListId = $this->existingBsitClassList->id;
        $originalNonBsitClassListId = $this->existingNonBsitClassList->id;

        $file = $this->getBsitWorkbookUploadedFile();

        $response = $this->actingAs($this->ccsDean, 'sanctum')->postJson('/api/dean/class-list/upload', [
            'file' => $file,
            'academic_term' => '1st Semester, A.Y. 2026-2027',
            'confirm_term' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('added_count', 1334)
            ->assertJsonPath('existing_matching_count', 1)
            ->assertJsonPath('updated_count', 1);

        // Existing BSIT class_lists row kept its primary key id and gained the new roster metadata
        $preservedBsitRow = ClassList::find($originalBsitClassListId);
        $this->assertNotNull($preservedBsitRow);
        $this->assertSame('27207646', $preservedBsitRow->student_id_number);
        $this->assertSame('ROMANO', $preservedBsitRow->last_name);
        $this->assertSame('HANA', $preservedBsitRow->first_name);
        $this->assertSame('B', $preservedBsitRow->middle_initial);
        $this->assertSame('BSIT', $preservedBsitRow->course);
        $this->assertSame(1, $preservedBsitRow->year_level);
        $this->assertSame('1st Semester, A.Y. 2026-2027', $preservedBsitRow->academic_term);

        // Existing non-BSIT class_lists row in Marine Transportation is untouched
        $preservedNonBsitRow = ClassList::find($originalNonBsitClassListId);
        $this->assertNotNull($preservedNonBsitRow);
        $this->assertSame('20249999', $preservedNonBsitRow->student_id_number);
        $this->assertNull($preservedNonBsitRow->course);
    }

    /**
     * Test 6: Matching BSIT records do not create duplicate accounts or duplicate class_lists rows.
     */
    public function test_6_matching_bsit_records_do_not_create_duplicate_accounts(): void
    {
        $userCountBefore = User::count();
        $file = $this->getBsitWorkbookUploadedFile();

        $this->actingAs($this->ccsDean, 'sanctum')->postJson('/api/dean/class-list/upload', [
            'file' => $file,
            'academic_term' => '1st Semester, A.Y. 2026-2027',
            'confirm_term' => true,
        ])->assertOk();

        // Zero user accounts are auto-created by class-list import
        $this->assertSame($userCountBefore, User::count());
        $this->assertSame(1, User::where('student_id_number', '27207646')->count());
        $this->assertSame(1, ClassList::where('student_id_number', '27207646')->count());
        $this->assertSame(1335, ClassList::where('academic_unit_id', $this->ccsUnit->id)->count());
    }

    /**
     * Test 7: New BSIT students can register after successful ID verification.
     */
    public function test_7_new_bsit_students_can_register_after_successful_id_verification(): void
    {
        $file = $this->getBsitWorkbookUploadedFile();

        $this->actingAs($this->ccsDean, 'sanctum')->postJson('/api/dean/class-list/upload', [
            'file' => $file,
            'academic_term' => '1st Semester, A.Y. 2026-2027',
            'confirm_term' => true,
        ])->assertOk();

        // Reset auth guard to simulate an unauthenticated prospective student on /register
        $this->app['auth']->forgetGuards();

        // Row 6 of BSIT Upload List: 25259524 | ABALOS | CHRISTIAN ANDRE | N | BSIT | 3
        $verifyResponse = $this->postJson('/api/register/verify-student-id', [
            'student_id_number' => '25259524',
            'academic_unit_id' => $this->ccsUnit->id,
        ]);

        $verifyResponse->assertOk()
            ->assertJsonPath('verified', true)
            ->assertJsonPath('roster.student_id_number', '25259524')
            ->assertJsonPath('roster.last_name', 'ABALOS')
            ->assertJsonPath('roster.first_name', 'CHRISTIAN ANDRE')
            ->assertJsonPath('roster.middle_initial', 'N')
            ->assertJsonPath('roster.full_name', 'CHRISTIAN ANDRE N. ABALOS')
            ->assertJsonPath('roster.formal_name', 'ABALOS, CHRISTIAN ANDRE N.')
            ->assertJsonPath('roster.course', 'BSIT')
            ->assertJsonPath('roster.year_level', 3)
            ->assertJsonPath('roster.academic_term', '1st Semester, A.Y. 2026-2027');

        // Student completes registration (even if name is omitted, it defaults to verified roster full_name)
        $registerResponse = $this->postJson('/api/register', [
            'name' => '',
            'student_id_number' => '25259524',
            'academic_unit_id' => $this->ccsUnit->id,
            'email' => 'christian.abalos@uclm.edu.ph',
            'password' => 'NewStudentPass123!',
            'password_confirmation' => 'NewStudentPass123!',
        ]);

        $registerResponse->assertCreated()
            ->assertJsonPath('user.student_id_number', '25259524')
            ->assertJsonPath('user.name', 'CHRISTIAN ANDRE N. ABALOS')
            ->assertJsonPath('roster.course', 'BSIT')
            ->assertJsonPath('roster.year_level', 3);
    }

    /**
     * Test 8: Students cannot retrieve another student's roster information.
     */
    public function test_8_students_cannot_retrieve_another_students_roster_information(): void
    {
        ClassList::create([
            'student_id_number' => '25259524',
            'academic_unit_id' => $this->ccsUnit->id,
            'last_name' => 'ABALOS',
            'first_name' => 'CHRISTIAN ANDRE',
            'middle_initial' => 'N',
            'course' => 'BSIT',
            'year_level' => 3,
            'academic_term' => '1st Semester, A.Y. 2026-2027',
        ]);

        // 8a. An authenticated student cannot call /api/dean/class-list
        $this->actingAs($this->existingBsitStudent, 'sanctum')
            ->getJson('/api/dean/class-list')
            ->assertForbidden();

        // 8b. An authenticated student cannot probe /api/register/verify-student-id to look up another student's ID
        $this->actingAs($this->existingBsitStudent, 'sanctum')
            ->postJson('/api/register/verify-student-id', [
                'student_id_number' => '25259524',
                'academic_unit_id' => $this->ccsUnit->id,
            ])
            ->assertForbidden();

        // 8c. A Dean from another academic unit (Marine Transportation) cannot view CCS class list records
        $marineListResponse = $this->actingAs($this->marineDean, 'sanctum')
            ->getJson('/api/dean/class-list')
            ->assertOk();
        $marineIds = collect($marineListResponse->json('class_list'))->pluck('student_id_number')->all();
        $this->assertNotContains('25259524', $marineIds);

        // 8d. Unauthenticated lookup with wrong academic_unit_id or already-registered Student ID is rejected
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/register/verify-student-id', [
            'student_id_number' => '25259524',
            'academic_unit_id' => $this->marineUnit->id,
        ])->assertStatus(422);

        $this->postJson('/api/register/verify-student-id', [
            'student_id_number' => '27207646', // Already registered
            'academic_unit_id' => $this->ccsUnit->id,
        ])->assertStatus(422);
    }

    /**
     * Test 9: Dean can view unregistered student names (full name, course, year level, academic term, registration status).
     */
    public function test_9_dean_can_view_unregistered_student_names(): void
    {
        ClassList::create([
            'student_id_number' => '25259524',
            'academic_unit_id' => $this->ccsUnit->id,
            'last_name' => 'ABALOS',
            'first_name' => 'CHRISTIAN ANDRE',
            'middle_initial' => 'N',
            'course' => 'BSIT',
            'year_level' => 3,
            'academic_term' => '1st Semester, A.Y. 2026-2027',
        ]);

        $response = $this->actingAs($this->ccsDean, 'sanctum')
            ->getJson('/api/dean/class-list');

        $response->assertOk();

        $unregisteredEntry = collect($response->json('class_list'))
            ->firstWhere('student_id_number', '25259524');

        $this->assertNotNull($unregisteredEntry);
        $this->assertFalse($unregisteredEntry['is_registered']);
        $this->assertSame('ABALOS, CHRISTIAN ANDRE N.', $unregisteredEntry['name']);
        $this->assertSame('CHRISTIAN ANDRE N. ABALOS', $unregisteredEntry['full_name']);
        $this->assertSame('ABALOS, CHRISTIAN ANDRE N.', $unregisteredEntry['formal_name']);
        $this->assertSame('BSIT', $unregisteredEntry['course']);
        $this->assertSame(3, $unregisteredEntry['year_level']);
        $this->assertSame('1st Semester, A.Y. 2026-2027', $unregisteredEntry['academic_term']);
    }

    /**
     * Test 10: Invalid Student IDs are excluded from import and isolated in Needs Review.
     */
    public function test_10_invalid_student_ids_are_excluded_from_import(): void
    {
        $file = $this->getBsitWorkbookUploadedFile();

        $previewResponse = $this->actingAs($this->ccsDean, 'sanctum')
            ->postJson('/api/dean/class-list/preview', [
                'file' => $file,
                'academic_term' => '1st Semester, A.Y. 2026-2027',
            ]);

        $previewResponse->assertOk()
            ->assertJsonPath('preview.valid_new_count', 1334)
            ->assertJsonPath('preview.existing_matching_count', 1)
            ->assertJsonPath('preview.needs_review_count', 1)
            ->assertJsonPath('preview.needs_review_records.0.student_id_number', '6326789')
            ->assertJsonPath('preview.needs_review_records.0.last_name', 'CABRERA')
            ->assertJsonPath('preview.needs_review_records.0.first_name', 'ALLAN KEVIN');

        // Execute import and verify 7-digit ID 6326789 is NOT inserted into class_lists
        $uploadFile = $this->getBsitWorkbookUploadedFile();
        $this->actingAs($this->ccsDean, 'sanctum')
            ->postJson('/api/dean/class-list/upload', [
                'file' => $uploadFile,
                'academic_term' => '1st Semester, A.Y. 2026-2027',
                'confirm_term' => true,
            ])
            ->assertOk()
            ->assertJsonPath('needs_review_count', 1);

        $this->assertDatabaseMissing('class_lists', [
            'student_id_number' => '6326789',
        ]);
    }

    /**
     * Test 11: Import cannot proceed without academic-term confirmation.
     */
    public function test_11_import_cannot_proceed_without_academic_term_confirmation(): void
    {
        $countBefore = ClassList::count();
        $file1 = $this->getBsitWorkbookUploadedFile();

        // Missing academic_term and confirm_term
        $this->actingAs($this->ccsDean, 'sanctum')
            ->postJson('/api/dean/class-list/upload', [
                'file' => $file1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['academic_term', 'confirm_term']);

        // Academic term provided, but confirm_term is false
        $file2 = $this->getBsitWorkbookUploadedFile();
        $this->actingAs($this->ccsDean, 'sanctum')
            ->postJson('/api/dean/class-list/upload', [
                'file' => $file2,
                'academic_term' => '1st Semester, A.Y. 2026-2027',
                'confirm_term' => false,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirm_term']);

        $this->assertSame($countBefore, ClassList::count());
    }

    /**
     * Test 12: Existing students outside the BSIT roster can still log in.
     */
    public function test_12_existing_students_outside_the_bsit_roster_can_still_log_in(): void
    {
        $file = $this->getBsitWorkbookUploadedFile();

        $this->actingAs($this->ccsDean, 'sanctum')
            ->postJson('/api/dean/class-list/upload', [
                'file' => $file,
                'academic_term' => '1st Semester, A.Y. 2026-2027',
                'confirm_term' => true,
            ])
            ->assertOk();

        $this->app['auth']->forgetGuards();

        // Login with 8-digit Student ID
        $loginById = $this->postJson('/api/login', [
            'login' => '20249999',
            'password' => 'ExistingMarineSecret123!',
        ]);

        $loginById->assertOk()
            ->assertJsonPath('user.id', $this->existingNonBsitStudent->id)
            ->assertJsonPath('user.student_id_number', '20249999');

        // Login with Email
        $loginByEmail = $this->postJson('/api/login', [
            'login' => 'marine.existing@uclm.edu.ph',
            'password' => 'ExistingMarineSecret123!',
        ]);

        $loginByEmail->assertOk()
            ->assertJsonPath('user.id', $this->existingNonBsitStudent->id);
    }
}
