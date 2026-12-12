<?php

namespace Database\Seeders;

use App\Models\CalendarEvent;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SturgeonDecemberAttendanceSeeder extends Seeder
{
    public const SECTION_NAME = 'Sturgeon';

    public const START_DATE = '2026-12-01';

    public const END_DATE = '2026-12-11';

    /**
     * Seed realistic present and absent daily SF2 attendance records for
     * Grade 11 - Sturgeon covering school days from December 1 to December 11, 2026.
     */
    public function run(): void
    {
        $section = DB::table('section')
            ->where('is_deleted', false)
            ->whereRaw('LOWER(sect_name) = ?', [strtolower(self::SECTION_NAME)])
            ->orderBy('sect_id')
            ->first(['sect_id', 'sect_name', 'gr_level']);

        if ($section === null) {
            throw new RuntimeException('Active section "Sturgeon" was not found.');
        }

        $activeSyId = DB::table('school_year')
            ->where('is_active', true)
            ->where('is_deleted', false)
            ->value('sy_id');

        if ($activeSyId === null) {
            throw new RuntimeException('No active school year was found.');
        }

        $sectId = (int) $section->sect_id;
        $syId = (int) $activeSyId;

        $students = DB::table('student as s')
            ->join('student_section as ss', 'ss.stu_id', '=', 's.stu_id')
            ->where('ss.sect_id', $sectId)
            ->where('ss.sy_id', $syId)
            ->where('s.is_deleted', false)
            ->where('s.status', 'active')
            ->orderBy('s.stu_lname')
            ->orderBy('s.stu_fname')
            ->orderBy('s.stu_id')
            ->get(['s.stu_id', 's.gender']);

        if ($students->isEmpty()) {
            $this->command?->warn('No active students found in Sturgeon for the active school year.');

            return;
        }

        $nonSchoolDays = CalendarEvent::nonSchoolDayDatesInRange(
            self::START_DATE,
            self::END_DATE,
            $syId,
        );

        /** @var list<Carbon> $schoolDates */
        $schoolDates = [];
        $cursor = Carbon::parse(self::START_DATE)->startOfDay();
        $endDate = Carbon::parse(self::END_DATE)->startOfDay();

        while ($cursor->lte($endDate)) {
            $dateStr = $cursor->toDateString();

            if (! $cursor->isWeekend() && ! isset($nonSchoolDays[$dateStr])) {
                $schoolDates[] = $cursor->copy();
            }

            $cursor = $cursor->addDay();
        }

        if ($schoolDates === []) {
            $this->command?->warn('No school days found between '.self::START_DATE.' and '.self::END_DATE.'.');

            return;
        }

        $existingKeys = DB::table('attendance')
            ->where('sect_id', $sectId)
            ->whereBetween('att_date', [self::START_DATE, self::END_DATE])
            ->get(['stu_id', 'att_date'])
            ->mapWithKeys(fn (object $row): array => [
                $row->stu_id.'|'.Carbon::parse((string) $row->att_date)->toDateString() => true,
            ])
            ->all();

        $maleStudents = $students
            ->filter(fn (object $student): bool => strtolower((string) ($student->gender ?? 'male')) !== 'female')
            ->values();

        $femaleStudents = $students
            ->filter(fn (object $student): bool => strtolower((string) ($student->gender ?? '')) === 'female')
            ->values();

        /** @var list<array<string, mixed>> $rowsToInsert */
        $rowsToInsert = [];
        $presentCount = 0;
        $absentCount = 0;

        $groups = [
            ['students' => $maleStudents, 'patterns' => $this->maleAbsentDaysByRank(), 'seedOffset' => 0],
            ['students' => $femaleStudents, 'patterns' => $this->femaleAbsentDaysByRank(), 'seedOffset' => 10],
        ];

        foreach ($groups as $group) {
            $patterns = $group['patterns'];
            $patternCount = count($patterns);

            foreach ($group['students'] as $rank => $student) {
                $absentDays = $patterns[$rank % $patternCount];

                foreach ($schoolDates as $dayIndex => $date) {
                    $dateStr = $date->toDateString();
                    $key = $student->stu_id.'|'.$dateStr;

                    if (isset($existingKeys[$key])) {
                        continue;
                    }

                    $isAbsent = in_array($date->day, $absentDays, true);
                    $status = $isAbsent ? 'absent' : 'present';

                    $offset = ($group['seedOffset'] + $rank) * 3 + $dayIndex;
                    $inMinute = 5 + ($offset % 20);
                    $inSecond = ($offset * 11) % 60;
                    $outMinute = $offset % 20;
                    $outSecond = ($offset * 13) % 60;

                    $rowsToInsert[] = [
                        'stu_id' => (int) $student->stu_id,
                        'session_id' => null,
                        'subj_id' => null,
                        'sect_id' => $sectId,
                        'sy_id' => $syId,
                        'att_date' => $dateStr,
                        'time_in' => $isAbsent ? null : sprintf('%s 07:%02d:%02d', $dateStr, $inMinute, $inSecond),
                        'time_out' => $isAbsent ? null : sprintf('%s 16:%02d:%02d', $dateStr, $outMinute, $outSecond),
                        'status' => $status,
                        'verified_at' => "{$dateStr} 08:15:00",
                    ];

                    $existingKeys[$key] = true;

                    if ($isAbsent) {
                        $absentCount++;
                    } else {
                        $presentCount++;
                    }
                }
            }
        }

        if ($rowsToInsert !== []) {
            DB::transaction(function () use ($rowsToInsert): void {
                foreach (array_chunk($rowsToInsert, 100) as $chunk) {
                    DB::table('attendance')->insert($chunk);
                }
            });
        }

        $totalInserted = count($rowsToInsert);

        $this->command?->info(
            "Sturgeon December SF2 seeded: inserted {$totalInserted} attendance record(s) "
            ."({$presentCount} present, {$absentCount} absent) across ".count($schoolDates).' school day(s) '
            .'from '.self::START_DATE.' to '.self::END_DATE.'.'
        );
    }

    /**
     * Deterministic absent day-of-month lists for the 10 male students (Dec 1-11, 2026).
     *
     * @return list<list<int>>
     */
    private function maleAbsentDaysByRank(): array
    {
        return [
            [],
            [2],
            [4, 10],
            [],
            [7],
            [1, 8],
            [],
            [3, 9, 11],
            [8],
            [11],
        ];
    }

    /**
     * Deterministic absent day-of-month lists for the 10 female students (Dec 1-11, 2026).
     *
     * @return list<list<int>>
     */
    private function femaleAbsentDaysByRank(): array
    {
        return [
            [],
            [3],
            [],
            [1, 9],
            [7],
            [],
            [2, 4],
            [10],
            [4, 8, 11],
            [],
        ];
    }
}
