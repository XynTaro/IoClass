<?php

use App\Models\Teacher;
use Carbon\Carbon;
use Database\Seeders\SturgeonDecemberAttendanceSeeder;
use Database\Seeders\SturgeonStudentSeeder;
use Illuminate\Support\Facades\DB;

test('sturgeon december attendance seeder populates present and absent SF2 records only for dec 1 to 11', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 18:30:00'));

    try {
        $syId = DB::table('school_year')->insertGetId([
            'sy_label' => '2026-2027',
            'start_date' => '2026-05-15',
            'end_date' => '2027-11-15',
            'sem1_start_date' => '2026-08-26',
            'sem1_end_date' => '2026-11-15',
            'sem2_start_date' => '2026-11-22',
            'sem2_end_date' => '2027-03-09',
            'is_active' => true,
            'is_deleted' => false,
        ], 'sy_id');

        $sectId = DB::table('section')->insertGetId([
            'sect_name' => 'Sturgeon',
            'gr_level' => 'Grade 11',
            'is_deleted' => false,
        ], 'sect_id');

        $teacher = Teacher::create([
            'tch_fname' => 'Esmeralda',
            'tch_lname' => 'Ulibas',
            'tch_email' => 'esmeralda.ulibas.sf2@example.com',
            'tch_pw' => 'password123',
            'is_deleted' => false,
            'must_change_password' => false,
        ]);

        DB::table('adviser')->insert([
            'tch_id' => $teacher->tch_id,
            'sect_id' => $sectId,
            'sy_id' => $syId,
            'is_active' => true,
        ]);

        $this->seed(SturgeonStudentSeeder::class);
        $this->seed(SturgeonDecemberAttendanceSeeder::class);

        $records = DB::table('attendance')
            ->where('sect_id', $sectId)
            ->get();

        // 20 students x 9 school days (Dec 1-4 and Dec 7-11; Dec 5-6 are weekend)
        expect($records)->toHaveCount(180)
            ->and($records->where('status', 'present'))->toHaveCount(159)
            ->and($records->where('status', 'absent'))->toHaveCount(21)
            ->and($records->pluck('status')->unique()->sort()->values()->all())->toBe(['absent', 'present'])
            ->and($records->whereIn('att_date', ['2026-12-05', '2026-12-06']))->toHaveCount(0)
            ->and($records->filter(fn (object $r): bool => $r->att_date < '2026-12-01' || $r->att_date > '2026-12-11'))->toHaveCount(0);

        // Verify SF2 report reflects Dec 1-11 attendance and leaves Dec 12+ blank/weekend
        $response = $this->actingAs($teacher, 'teacher')
            ->get(route('teacher.sf2-reports.index', [
                'sy_id' => $syId,
                'month' => 12,
            ]))
            ->assertOk();

        $response->assertInertia(fn ($page) => $page
            ->component('Teacher/SF2-REPORTS/index')
            ->has('rows', 20)
            ->where('summaryByDay.1.present', 18)
            ->where('summaryByDay.1.absent', 2)
            ->where('summaryByDay.4.present', 17)
            ->where('summaryByDay.4.absent', 3)
            ->where('summaryByDay.5.present', 0)
            ->where('summaryByDay.5.absent', 0)
            ->where('summaryByDay.6.present', 0)
            ->where('summaryByDay.6.absent', 0)
            ->where('summaryByDay.11.present', 17)
            ->where('summaryByDay.11.absent', 3)
            ->where('summaryByDay.14.present', 0)
            ->where('summaryByDay.14.absent', 0)
            ->where('rows.0.days.5', 'weekend')
            ->where('rows.0.days.6', 'weekend')
            ->where('rows.0.days.14', null)
        );

        // Re-running the seeder is idempotent and inserts zero duplicate rows
        $this->seed(SturgeonDecemberAttendanceSeeder::class);

        expect(DB::table('attendance')->where('sect_id', $sectId)->count())->toBe(180);
    } finally {
        Carbon::setTestNow();
    }
});

test('sturgeon december attendance seeder skips calendar non-school days', function () {
    $syId = DB::table('school_year')->insertGetId([
        'sy_label' => '2026-2027',
        'start_date' => '2026-05-15',
        'end_date' => '2027-11-15',
        'is_active' => true,
        'is_deleted' => false,
    ], 'sy_id');

    $sectId = DB::table('section')->insertGetId([
        'sect_name' => 'Sturgeon',
        'gr_level' => 'Grade 11',
        'is_deleted' => false,
    ], 'sect_id');

    DB::table('calendar_events')->insert([
        'sy_id' => $syId,
        'title' => 'Feast of the Immaculate Conception',
        'type' => 'holiday',
        'start_date' => '2026-12-08',
        'end_date' => '2026-12-08',
        'is_school_day' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->seed(SturgeonStudentSeeder::class);
    $this->seed(SturgeonDecemberAttendanceSeeder::class);

    // 20 students x 8 remaining school days (Dec 8 skipped)
    expect(DB::table('attendance')->where('sect_id', $sectId)->count())->toBe(160)
        ->and(DB::table('attendance')->where('sect_id', $sectId)->where('att_date', '2026-12-08')->count())->toBe(0);
});
