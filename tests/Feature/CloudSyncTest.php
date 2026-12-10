<?php

use App\Models\Admin;
use App\Models\Class_Schedule;
use App\Models\OfflineRfidScan;
use App\Models\Room;
use App\Models\School_Year;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\CloudSyncService;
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
