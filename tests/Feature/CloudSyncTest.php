<?php

use App\Models\Admin;
use App\Models\Building;
use App\Models\Class_Schedule;
use App\Models\OfflineDbChange;
use App\Models\OfflineRfidScan;
use App\Models\Room;
use App\Models\School_Year;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\CloudSyncService;
use App\Support\OfflineSyncTracker;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'rfid.device_token' => 'esp32-room-a',
        'rfid.cloud_url' => 'https://ioclass-cloud.test',
    ]);
});

test('rfid scan queues offline scans when offline queue is enabled and skips when disabled or replayed', function () {
    config(['rfid.offline_queue_enabled' => true]);

    $teacher = Teacher::create([
        'tch_rfid_uid' => 'TEACH100',
        'tch_fname' => 'Elena',
        'tch_lname' => 'Cruz',
        'tch_email' => 'elena.cruz@example.com',
        'tch_pw' => 'password123',
        'is_deleted' => false,
    ]);

    $section = Section::create([
        'sect_name' => 'Grade 11 - Sturgeon',
        'gr_level' => '11',
        'is_deleted' => false,
    ]);

    $subject = Subject::create([
        'subj_code' => 'SCI11',
        'subj_name' => 'Science',
        'is_deleted' => false,
    ]);

    $room = Room::create([
        'room_no' => '201',
        'building' => 'Main',
        'is_deleted' => false,
    ]);

    $schoolYear = School_Year::where('is_active', true)->first()
        ?? School_Year::create(['sy_label' => '2026-2027', 'is_active' => true]);

    $now = Carbon::now();

    Class_Schedule::create([
        'tch_id' => $teacher->tch_id,
        'subj_id' => $subject->subj_id,
        'sect_id' => $section->sect_id,
        'room_id' => $room->room_id,
        'sy_id' => $schoolYear->sy_id,
        'day_of_week' => $now->format('l'),
        'start_time' => '00:00:00',
        'end_time' => '23:59:59',
    ]);

    $student = Student::create([
        'rfid_uid' => 'STU100',
        'stu_fname' => 'Juan',
        'stu_lname' => 'Dela Cruz',
        'status' => 'active',
        'is_deleted' => false,
    ]);

    DB::table('student_section')->insert([
        'stu_id' => $student->stu_id,
        'sect_id' => $section->sect_id,
        'sy_id' => $schoolYear->sy_id,
    ]);

    $this->withHeaders(['X-Device-Token' => 'esp32-room-a'])
        ->postJson(route('api.rfid.scan'), [
            'rfid_uid' => 'TEACH100',
            'scanned_at' => $now->toIso8601String(),
        ])
        ->assertSuccessful();

    $this->withHeaders(['X-Device-Token' => 'esp32-room-a'])
        ->postJson(route('api.rfid.scan'), [
            'rfid_uid' => 'STU100',
            'scanned_at' => $now->copy()->addSeconds(5)->toIso8601String(),
        ])
        ->assertSuccessful();

    expect(OfflineRfidScan::count())->toBe(2);

    $queued = OfflineRfidScan::orderBy('id')->get();
    expect($queued[0]->rfid_uid)->toBe('TEACH100')
        ->and($queued[0]->scan_type)->toBe('teacher')
        ->and($queued[0]->action)->toBe('session_started')
        ->and($queued[0]->device_token)->toBe('esp32-room-a')
        ->and($queued[0]->synced_at)->toBeNull();

    expect($queued[1]->rfid_uid)->toBe('STU100')
        ->and($queued[1]->scan_type)->toBe('student')
        ->and($queued[1]->action)->toBe('attendance');

    // Replayed sync requests must not re-queue
    $this->withHeaders([
        'X-Device-Token' => 'esp32-room-a',
        'X-Cloud-Sync' => '1',
    ])
        ->postJson(route('api.rfid.scan'), [
            'rfid_uid' => 'TEACH100',
            'scanned_at' => $now->copy()->addMinutes(10)->toIso8601String(),
        ])
        ->assertSuccessful();

    expect(OfflineRfidScan::count())->toBe(2);

    // Disabled queue must not record
    config(['rfid.offline_queue_enabled' => false]);
    $this->withHeaders(['X-Device-Token' => 'esp32-room-a'])
        ->postJson(route('api.rfid.scan'), [
            'rfid_uid' => 'TEACH100',
            'scanned_at' => $now->copy()->addMinutes(20)->toIso8601String(),
        ])
        ->assertSuccessful();

    expect(OfflineRfidScan::count())->toBe(2);
});

test('cloud push replays pending offline scans in chronological order and marks them synced', function () {
    $first = OfflineRfidScan::create([
        'rfid_uid' => 'TEACH100',
        'device_token' => 'esp32-room-a',
        'scan_type' => 'teacher',
        'action' => 'session_started',
        'scanned_at' => '2026-12-09 08:00:00',
    ]);

    $second = OfflineRfidScan::create([
        'rfid_uid' => 'STU100',
        'device_token' => 'esp32-room-a',
        'scan_type' => 'student',
        'action' => 'attendance',
        'scanned_at' => '2026-12-09 08:02:00',
    ]);

    Http::fake([
        'https://ioclass-cloud.test/api/rfid/ping' => Http::response(['ok' => true], 200),
        'https://ioclass-cloud.test/api/rfid/scan' => Http::response(['success' => true], 200),
    ]);

    $this->artisan('cloud:push')->assertSuccessful();

    expect($first->fresh()->synced_at)->not->toBeNull()
        ->and($second->fresh()->synced_at)->not->toBeNull()
        ->and($first->fresh()->attempts)->toBe(1)
        ->and($first->fresh()->last_error)->toBeNull();

    Http::assertSentInOrder([
        fn ($request) => $request->url() === 'https://ioclass-cloud.test/api/rfid/ping',
        fn ($request) => $request->url() === 'https://ioclass-cloud.test/api/rfid/scan'
            && $request['rfid_uid'] === 'TEACH100'
            && $request->hasHeader('X-Device-Token', 'esp32-room-a')
            && $request->hasHeader('X-Cloud-Sync', '1'),
        fn ($request) => $request->url() === 'https://ioclass-cloud.test/api/rfid/scan'
            && $request['rfid_uid'] === 'STU100',
    ]);
});

test('cloud push leaves scans unsynced when cloud server is unreachable', function () {
    $scan = OfflineRfidScan::create([
        'rfid_uid' => 'STU200',
        'device_token' => 'esp32-room-a',
        'scan_type' => 'student',
        'action' => 'attendance',
        'scanned_at' => '2026-12-09 08:05:00',
    ]);

    Http::fake([
        'https://ioclass-cloud.test/api/rfid/ping' => Http::response([], 503),
    ]);

    $this->artisan('cloud:push')->assertFailed();

    expect($scan->fresh()->synced_at)->toBeNull()
        ->and($scan->fresh()->attempts)->toBe(0);
});

test('cloud pull copies reference records from source connection preserving primary keys', function () {
    config([
        'database.connections.supabase_test' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ],
    ]);

    Artisan::call('migrate', ['--database' => 'supabase_test', '--force' => true]);

    DB::connection('supabase_test')->table('school_year')->insert([
        'sy_id' => 42,
        'sy_label' => '2026-2027',
        'is_active' => true,
        'is_deleted' => false,
    ]);

    DB::connection('supabase_test')->table('section')->insert([
        'sect_id' => 11,
        'sect_name' => 'Sturgeon',
        'gr_level' => '11',
        'is_deleted' => false,
    ]);

    DB::connection('supabase_test')->table('student')->insert([
        'stu_id' => 99,
        'rfid_uid' => 'CLOUD99',
        'stu_fname' => 'Maria',
        'stu_lname' => 'Clara',
        'status' => 'active',
        'is_deleted' => false,
    ]);

    $result = app(CloudSyncService::class)->pullFromSupabase('supabase_test', config('database.default'));

    expect($result['total_rows'])->toBeGreaterThanOrEqual(3);

    expect(DB::table('school_year')->where('sy_id', 42)->value('sy_label'))->toBe('2026-2027')
        ->and(DB::table('section')->where('sect_id', 11)->value('sect_name'))->toBe('Sturgeon')
        ->and(DB::table('student')->where('stu_id', 99)->value('rfid_uid'))->toBe('CLOUD99');
});

test('guests cannot access cloud sync endpoints', function () {
    $this->getJson(route('cloud-sync.status'))->assertUnauthorized();
    $this->postJson(route('cloud-sync.push'))->assertUnauthorized();
});

test('authenticated admin can check status and push pending offline scans via web endpoint', function () {
    config(['rfid.offline_queue_enabled' => true]);
    $admin = Admin::factory()->create();

    $scan = OfflineRfidScan::create([
        'rfid_uid' => 'STU300',
        'device_token' => 'esp32-room-a',
        'scan_type' => 'student',
        'action' => 'attendance',
        'scanned_at' => '2026-12-10 09:00:00',
    ]);

    $this->actingAs($admin, 'admin')
        ->getJson(route('cloud-sync.status'))
        ->assertOk()
        ->assertJson([
            'enabled' => true,
            'pendingCount' => 1,
        ]);

    Http::fake([
        'https://ioclass-cloud.test/api/rfid/ping' => Http::response(['ok' => true], 200),
        'https://ioclass-cloud.test/api/rfid/scan' => Http::response(['success' => true], 200),
    ]);

    $this->actingAs($admin, 'admin')
        ->postJson(route('cloud-sync.push'))
        ->assertOk()
        ->assertJson([
            'online' => true,
            'pending' => 1,
            'synced' => 1,
            'failed' => 0,
            'pendingCount' => 0,
        ]);

    expect($scan->fresh()->synced_at)->not->toBeNull();
});

test('database triggers automatically track inserts, updates, and deletes and sync them in FK order to supabase', function () {
    config([
        'rfid.offline_queue_enabled' => true,
        'database.connections.supabase_test' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],
    ]);

    Artisan::call('migrate', ['--database' => 'supabase_test', '--force' => true]);

    OfflineSyncTracker::enableTracking();

    $building = Building::create([
        'building_name' => 'Science Wing',
        'is_deleted' => false,
    ]);

    $room = Room::create([
        'room_no' => '305',
        'building_id' => $building->building_id,
        'is_deleted' => false,
    ]);

    $sy = School_Year::create([
        'sy_label' => '2026-2027',
        'start_date' => '2026-05-15',
        'end_date' => '2027-05-15',
        'is_active' => true,
        'is_deleted' => false,
    ]);

    $sectionA = Section::create([
        'sect_name' => 'Sturgeon',
        'gr_level' => 'Grade 11',
        'is_deleted' => false,
    ]);

    $sectionB = Section::create([
        'sect_name' => 'Macrele',
        'gr_level' => 'Grade 11',
        'is_deleted' => false,
    ]);

    $subject = Subject::create([
        'subj_code' => 'MATH11',
        'subj_name' => 'General Math',
        'gr_level' => 'Grade 11',
        'is_deleted' => false,
    ]);

    $teacher = Teacher::create([
        'tch_rfid_uid' => 'SYNC_TCH1',
        'tch_fname' => 'Rosa',
        'tch_lname' => 'Mendoza',
        'tch_email' => 'rosa.sync@example.com',
        'tch_pw' => 'password123',
        'is_deleted' => false,
    ]);

    $student = Student::create([
        'lrn' => '202699990001',
        'rfid_uid' => 'SYNC_STU1',
        'stu_fname' => 'Paolo',
        'stu_lname' => 'Reyes',
        'gender' => 'male',
        'status' => 'active',
        'is_deleted' => false,
    ]);

    DB::table('student_section')->insert([
        'stu_id' => $student->stu_id,
        'sect_id' => $sectionA->sect_id,
        'sy_id' => $sy->sy_id,
    ]);

    DB::table('student_subject')->insert([
        'stu_id' => $student->stu_id,
        'subj_id' => $subject->subj_id,
        'sy_id' => $sy->sy_id,
    ]);

    $schedule = Class_Schedule::create([
        'tch_id' => $teacher->tch_id,
        'subj_id' => $subject->subj_id,
        'sect_id' => $sectionA->sect_id,
        'room_id' => $room->room_id,
        'sy_id' => $sy->sy_id,
        'day_of_week' => 'Monday',
        'start_time' => '08:00:00',
        'end_time' => '09:00:00',
    ]);

    DB::table('attendance')->insert([
        'stu_id' => $student->stu_id,
        'subj_id' => null,
        'sect_id' => $sectionA->sect_id,
        'sy_id' => $sy->sy_id,
        'att_date' => '2026-12-10',
        'status' => 'present',
    ]);

    expect(OfflineDbChange::pendingCount())->toBe(12);

    $service = app(CloudSyncService::class);
    $result = $service->pushDatabaseChanges(config('database.default'), 'supabase_test');

    expect($result['online'])->toBeTrue()
        ->and($result['synced'])->toBe(12)
        ->and($result['failed'])->toBe(0)
        ->and(OfflineDbChange::pendingCount())->toBe(0);

    $remote = DB::connection('supabase_test');
    expect($remote->table('class_schedule')->where('schedule_id', $schedule->schedule_id)->value('start_time'))->toBe('08:00:00')
        ->and($remote->table('student_section')->where('stu_id', $student->stu_id)->value('sect_id'))->toBe($sectionA->sect_id)
        ->and($remote->table('student_subject')->where('stu_id', $student->stu_id)->where('subj_id', $subject->subj_id)->exists())->toBeTrue()
        ->and($remote->table('attendance')->where('stu_id', $student->stu_id)->where('att_date', '2026-12-10')->whereNull('subj_id')->value('status'))->toBe('present');

    // Update schedule, transfer student to Section B, update attendance, and delete student_subject
    $schedule->update(['start_time' => '09:00:00', 'end_time' => '10:00:00']);

    DB::table('student_section')
        ->where('stu_id', $student->stu_id)
        ->where('sy_id', $sy->sy_id)
        ->update(['sect_id' => $sectionB->sect_id]);

    DB::table('attendance')
        ->where('stu_id', $student->stu_id)
        ->where('att_date', '2026-12-10')
        ->whereNull('subj_id')
        ->update(['status' => 'absent']);

    DB::table('student_subject')
        ->where('stu_id', $student->stu_id)
        ->where('subj_id', $subject->subj_id)
        ->delete();

    $result2 = $service->pushDatabaseChanges(config('database.default'), 'supabase_test');

    expect($result2['online'])->toBeTrue()
        ->and($result2['failed'])->toBe(0)
        ->and(OfflineDbChange::pendingCount())->toBe(0)
        ->and($remote->table('class_schedule')->where('schedule_id', $schedule->schedule_id)->value('start_time'))->toBe('09:00:00')
        ->and($remote->table('student_section')->where('stu_id', $student->stu_id)->count())->toBe(1)
        ->and($remote->table('student_section')->where('stu_id', $student->stu_id)->value('sect_id'))->toBe($sectionB->sect_id)
        ->and($remote->table('attendance')->where('stu_id', $student->stu_id)->where('att_date', '2026-12-10')->whereNull('subj_id')->value('status'))->toBe('absent')
        ->and($remote->table('student_subject')->where('stu_id', $student->stu_id)->count())->toBe(0);

    // Delete schedule and verify remote delete succeeds
    $schedule->delete();
    $result3 = $service->pushDatabaseChanges(config('database.default'), 'supabase_test');

    expect($result3['synced'])->toBe(1)
        ->and($remote->table('class_schedule')->where('schedule_id', $schedule->schedule_id)->exists())->toBeFalse();
});

test('pullFromSupabase and RFID scan do not create duplicate offline_db_changes entries', function () {
    config([
        'rfid.offline_queue_enabled' => true,
        'database.connections.supabase_test' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ],
    ]);

    Artisan::call('migrate', ['--database' => 'supabase_test', '--force' => true]);

    OfflineSyncTracker::enableTracking();

    DB::connection('supabase_test')->table('section')->insert([
        'sect_id' => 77,
        'sect_name' => 'Pulled Section',
        'gr_level' => 'Grade 11',
        'is_deleted' => false,
    ]);

    app(CloudSyncService::class)->pullFromSupabase('supabase_test', config('database.default'));

    expect(DB::table('section')->where('sect_id', 77)->exists())->toBeTrue()
        ->and(OfflineDbChange::pendingCount())->toBe(0);

    // Prepare schedule/teacher/student with tracking disabled, then enable tracking and scan RFID
    OfflineSyncTracker::withoutTracking(function (): void {
        $sy = School_Year::create(['sy_label' => '2026-2027', 'is_active' => true, 'is_deleted' => false]);
        $subject = Subject::create(['subj_code' => 'ENG11', 'subj_name' => 'English', 'is_deleted' => false]);
        $room = Room::create(['room_no' => '102', 'is_deleted' => false]);
        $teacher = Teacher::create([
            'tch_rfid_uid' => 'SCAN_TCH1',
            'tch_fname' => 'Ana',
            'tch_lname' => 'Lim',
            'tch_email' => 'ana.lim@example.com',
            'tch_pw' => 'password123',
            'is_deleted' => false,
        ]);
        Class_Schedule::create([
            'tch_id' => $teacher->tch_id,
            'subj_id' => $subject->subj_id,
            'sect_id' => 77,
            'room_id' => $room->room_id,
            'sy_id' => $sy->sy_id,
            'day_of_week' => Carbon::now()->format('l'),
            'start_time' => '00:00:00',
            'end_time' => '23:59:59',
        ]);
    });

    $this->withHeaders(['X-Device-Token' => 'esp32-room-a'])
        ->postJson(route('api.rfid.scan'), [
            'rfid_uid' => 'SCAN_TCH1',
            'scanned_at' => Carbon::now()->toIso8601String(),
        ])
        ->assertSuccessful();

    expect(OfflineRfidScan::count())->toBe(1)
        ->and(OfflineDbChange::pendingCount())->toBe(0);
});

test('pushDatabaseChanges leaves changes queued when target supabase host is unreachable', function () {
    config([
        'rfid.offline_queue_enabled' => true,
        'database.connections.unreachable_supabase' => [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 59999,
            'database' => 'postgres',
            'username' => 'postgres',
            'password' => 'secret',
        ],
    ]);

    OfflineSyncTracker::enableTracking();

    Section::create([
        'sect_name' => 'Offline Section',
        'gr_level' => 'Grade 11',
        'is_deleted' => false,
    ]);

    expect(OfflineDbChange::pendingCount())->toBe(1);

    $result = app(CloudSyncService::class)->pushDatabaseChanges(config('database.default'), 'unreachable_supabase');

    expect($result['online'])->toBeFalse()
        ->and($result['synced'])->toBe(0)
        ->and(OfflineDbChange::pendingCount())->toBe(1);
});

test('cloud sync status reports combined pending database changes and offline scans', function () {
    config(['rfid.offline_queue_enabled' => true]);
    $admin = Admin::factory()->create();

    OfflineSyncTracker::enableTracking();

    Section::create([
        'sect_name' => 'Queued Section',
        'gr_level' => 'Grade 11',
        'is_deleted' => false,
    ]);

    OfflineRfidScan::create([
        'rfid_uid' => 'STU999',
        'device_token' => 'esp32-room-a',
        'scan_type' => 'student',
        'action' => 'attendance',
        'scanned_at' => '2026-12-12 09:00:00',
    ]);

    $this->actingAs($admin, 'admin')
        ->getJson(route('cloud-sync.status'))
        ->assertOk()
        ->assertJson([
            'enabled' => true,
            'pendingCount' => 2,
            'pendingScans' => 1,
            'pendingChanges' => 1,
        ]);
});
