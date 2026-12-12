<?php

use App\Models\Student;
use Database\Seeders\SturgeonStudentSeeder;
use Illuminate\Support\Facades\DB;

test('sturgeon seeder tops up existing section to 10 girls and 10 boys and enrolls them in section subjects', function () {
    $syId = DB::table('school_year')->insertGetId([
        'sy_label' => '2026-2027',
        'start_date' => '2026-05-15',
        'end_date' => '2027-05-15',
        'is_active' => true,
        'is_deleted' => false,
    ], 'sy_id');

    $sectId = DB::table('section')->insertGetId([
        'sect_name' => 'Sturgeon',
        'gr_level' => 'Grade 11',
        'is_deleted' => false,
    ], 'sect_id');

    $mathId = DB::table('subject')->insertGetId([
        'subj_code' => 'GENMATH11',
        'subj_name' => 'General Mathematics',
        'gr_level' => 'Grade 11',
        'is_deleted' => false,
    ], 'subj_id');

    $compId = DB::table('subject')->insertGetId([
        'subj_code' => 'CREATIVECOMP11',
        'subj_name' => 'Creative Composition',
        'gr_level' => 'Grade 11',
        'is_deleted' => false,
    ], 'subj_id');

    $deletedSubjId = DB::table('subject')->insertGetId([
        'subj_code' => 'DELETED11',
        'subj_name' => 'Deleted Subject',
        'gr_level' => 'Grade 11',
        'is_deleted' => true,
    ], 'subj_id');

    $roomId = DB::table('room')->insertGetId([
        'room_no' => '101',
        'is_deleted' => false,
    ], 'room_id');

    $teacherId = DB::table('teacher')->insertGetId([
        'tch_fname' => 'Test',
        'tch_lname' => 'Teacher',
        'tch_email' => 'teacher@example.com',
        'tch_pw' => bcrypt('password'),
        'is_deleted' => false,
    ], 'tch_id');

    DB::table('class_schedule')->insert([
        'tch_id' => $teacherId,
        'subj_id' => $mathId,
        'sect_id' => $sectId,
        'room_id' => $roomId,
        'sy_id' => $syId,
        'day_of_week' => 'Monday',
        'start_time' => '08:00:00',
        'end_time' => '09:00:00',
    ]);

    // Seed 3 existing girls and 5 existing boys to mirror production Sturgeon state.
    foreach (range(1, 3) as $index) {
        $student = Student::query()->create([
            'lrn' => '20269990000'.$index,
            'rfid_uid' => 'EXG0000'.$index,
            'stu_fname' => 'ExistingGirl'.$index,
            'stu_lname' => 'Sample',
            'gender' => 'female',
            'status' => 'active',
            'is_deleted' => false,
        ]);

        DB::table('student_section')->insert([
            'stu_id' => $student->stu_id,
            'sect_id' => $sectId,
            'sy_id' => $syId,
        ]);

        DB::table('student_subject')->insert([
            ['stu_id' => $student->stu_id, 'subj_id' => $compId, 'sy_id' => $syId],
            ['stu_id' => $student->stu_id, 'subj_id' => $deletedSubjId, 'sy_id' => $syId],
        ]);
    }

    foreach (range(1, 5) as $index) {
        $student = Student::query()->create([
            'lrn' => '20268880000'.$index,
            'rfid_uid' => 'EXB0000'.$index,
            'stu_fname' => 'ExistingBoy'.$index,
            'stu_lname' => 'Sample',
            'gender' => 'male',
            'status' => 'active',
            'is_deleted' => false,
        ]);

        DB::table('student_section')->insert([
            'stu_id' => $student->stu_id,
            'sect_id' => $sectId,
            'sy_id' => $syId,
        ]);
    }

    $this->seed(SturgeonStudentSeeder::class);

    $enrolled = DB::table('student as s')
        ->join('student_section as ss', 'ss.stu_id', '=', 's.stu_id')
        ->where('ss.sect_id', $sectId)
        ->where('ss.sy_id', $syId)
        ->where('s.is_deleted', false)
        ->where('s.status', 'active')
        ->get(['s.stu_id', 's.gender', 's.lrn', 's.rfid_uid']);

    expect($enrolled)->toHaveCount(20)
        ->and($enrolled->where('gender', 'female'))->toHaveCount(10)
        ->and($enrolled->where('gender', 'male'))->toHaveCount(10)
        ->and($enrolled->pluck('lrn')->unique())->toHaveCount(20)
        ->and($enrolled->pluck('rfid_uid')->unique())->toHaveCount(20);

    // All 12 newly seeded students should be enrolled in both active Sturgeon subjects (not the deleted one).
    $newStudentIds = Student::query()
        ->where('lrn', '>=', '202600000018')
        ->where('lrn', '<=', '202600000037')
        ->pluck('stu_id');

    expect($newStudentIds)->toHaveCount(12);

    foreach ($newStudentIds as $studentId) {
        $subjectIds = DB::table('student_subject')
            ->where('stu_id', $studentId)
            ->where('sy_id', $syId)
            ->orderBy('subj_id')
            ->pluck('subj_id')
            ->all();

        expect($subjectIds)->toBe([$mathId, $compId]);
    }

    // Re-running the seeder is idempotent and does not add duplicates.
    $this->seed(SturgeonStudentSeeder::class);

    expect(Student::query()->where('is_deleted', false)->count())->toBe(20);
});

test('sturgeon seeder seeds 10 girls and 10 boys when sturgeon is empty', function () {
    $syId = DB::table('school_year')->insertGetId([
        'sy_label' => '2026-2027',
        'start_date' => '2026-05-15',
        'end_date' => '2027-05-15',
        'is_active' => true,
        'is_deleted' => false,
    ], 'sy_id');

    $sectId = DB::table('section')->insertGetId([
        'sect_name' => 'Sturgeon',
        'gr_level' => 'Grade 11',
        'is_deleted' => false,
    ], 'sect_id');

    $this->seed(SturgeonStudentSeeder::class);

    $girls = DB::table('student as s')
        ->join('student_section as ss', 'ss.stu_id', '=', 's.stu_id')
        ->where('ss.sect_id', $sectId)
        ->where('ss.sy_id', $syId)
        ->where('s.gender', 'female')
        ->count();

    $boys = DB::table('student as s')
        ->join('student_section as ss', 'ss.stu_id', '=', 's.stu_id')
        ->where('ss.sect_id', $sectId)
        ->where('ss.sy_id', $syId)
        ->where('s.gender', 'male')
        ->count();

    expect($girls)->toBe(10)
        ->and($boys)->toBe(10);
});

test('sturgeon seeder throws when sturgeon section does not exist', function () {
    DB::table('school_year')->insert([
        'sy_label' => '2026-2027',
        'start_date' => '2026-05-15',
        'end_date' => '2027-05-15',
        'is_active' => true,
        'is_deleted' => false,
    ]);

    expect(fn () => $this->seed(SturgeonStudentSeeder::class))
        ->toThrow(RuntimeException::class, 'Active section "Sturgeon" was not found.');
});
