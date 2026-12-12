<?php

namespace Database\Seeders;

use App\Models\Student;
use App\Support\RfidRegistryCache;
use App\Support\RfidUid;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SturgeonStudentSeeder extends Seeder
{
    public const SECTION_NAME = 'Sturgeon';

    public const TARGET_PER_GENDER = 10;

    /**
     * Seed enough active students into Grade 11 - Sturgeon so the section has
     * 10 girls and 10 boys under the currently active school year.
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
        $subjectIds = $this->resolveSectionSubjectIds($sectId, $syId);

        $existing = DB::table('student as s')
            ->join('student_section as ss', 'ss.stu_id', '=', 's.stu_id')
            ->where('ss.sect_id', $sectId)
            ->where('ss.sy_id', $syId)
            ->where('s.is_deleted', false)
            ->where('s.status', 'active')
            ->distinct()
            ->get(['s.stu_id', 's.gender']);

        $existingGirls = $existing
            ->filter(fn (object $row): bool => strtolower((string) $row->gender) === 'female')
            ->count();

        $existingBoys = $existing
            ->filter(fn (object $row): bool => strtolower((string) $row->gender) === 'male')
            ->count();

        $neededGirls = max(0, self::TARGET_PER_GENDER - $existingGirls);
        $neededBoys = max(0, self::TARGET_PER_GENDER - $existingBoys);

        $addedGirls = 0;
        $addedBoys = 0;

        DB::transaction(function () use (
            $sectId,
            $syId,
            $subjectIds,
            $neededGirls,
            $neededBoys,
            &$addedGirls,
            &$addedBoys
        ): void {
            $addedGirls = $this->seedGenderCandidates(
                $this->femaleCandidates(),
                $neededGirls,
                $sectId,
                $syId,
                $subjectIds,
            );

            $addedBoys = $this->seedGenderCandidates(
                $this->maleCandidates(),
                $neededBoys,
                $sectId,
                $syId,
                $subjectIds,
            );
        });

        RfidRegistryCache::forget();

        $totalGirls = $existingGirls + $addedGirls;
        $totalBoys = $existingBoys + $addedBoys;

        $this->command?->info(
            "Sturgeon seeded: added {$addedGirls} girl(s) and {$addedBoys} boy(s) "
            ."(now {$totalGirls} girls, {$totalBoys} boys; ".count($subjectIds).' subject(s) enrolled).'
        );
    }

    /**
     * @param  list<array{lrn: string, rfid_uid: string, stu_fname: string, stu_mname: ?string, stu_lname: string, gender: string}>  $candidates
     * @param  list<int>  $subjectIds
     */
    private function seedGenderCandidates(
        array $candidates,
        int $needed,
        int $sectId,
        int $syId,
        array $subjectIds,
    ): int {
        if ($needed <= 0) {
            return 0;
        }

        $added = 0;
        $now = now();

        foreach ($candidates as $candidate) {
            if ($added >= $needed) {
                break;
            }

            if (Student::query()->where('lrn', $candidate['lrn'])->exists()) {
                continue;
            }

            $normalizedUid = RfidUid::normalize($candidate['rfid_uid']);
            if ($normalizedUid === null || RfidUid::isTaken($normalizedUid)) {
                continue;
            }

            $student = Student::query()->create([
                'lrn' => $candidate['lrn'],
                'rfid_uid' => $normalizedUid,
                'stu_fname' => $candidate['stu_fname'],
                'stu_mname' => $candidate['stu_mname'],
                'stu_lname' => $candidate['stu_lname'],
                'gender' => $candidate['gender'],
                'status' => 'active',
                'is_deleted' => false,
            ]);

            $alreadyInSection = DB::table('student_section')
                ->where('stu_id', $student->stu_id)
                ->where('sect_id', $sectId)
                ->where('sy_id', $syId)
                ->exists();

            if (! $alreadyInSection) {
                DB::table('student_section')->insert([
                    'stu_id' => $student->stu_id,
                    'sect_id' => $sectId,
                    'sy_id' => $syId,
                ]);
            }

            foreach ($subjectIds as $subjId) {
                $alreadyInSubject = DB::table('student_subject')
                    ->where('stu_id', $student->stu_id)
                    ->where('subj_id', $subjId)
                    ->where('sy_id', $syId)
                    ->exists();

                if (! $alreadyInSubject) {
                    DB::table('student_subject')->insert([
                        'stu_id' => $student->stu_id,
                        'subj_id' => $subjId,
                        'sy_id' => $syId,
                        'enrolled_at' => $now,
                    ]);
                }
            }

            $added++;
        }

        return $added;
    }

    /**
     * Collect all active subject IDs associated with the section for the active school year.
     *
     * @return list<int>
     */
    private function resolveSectionSubjectIds(int $sectId, int $syId): array
    {
        $enrolledSubjectIds = DB::table('student_subject as ssub')
            ->join('student_section as ss', function ($join) use ($sectId, $syId): void {
                $join->on('ss.stu_id', '=', 'ssub.stu_id')
                    ->where('ss.sect_id', $sectId)
                    ->where('ss.sy_id', $syId);
            })
            ->join('student as s', 's.stu_id', '=', 'ssub.stu_id')
            ->where('ssub.sy_id', $syId)
            ->where('s.is_deleted', false)
            ->distinct()
            ->pluck('ssub.subj_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $scheduledSubjectIds = DB::table('class_schedule')
            ->where('sect_id', $sectId)
            ->where('sy_id', $syId)
            ->distinct()
            ->pluck('subj_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $candidateIds = array_values(array_unique(array_merge($enrolledSubjectIds, $scheduledSubjectIds)));

        if ($candidateIds === []) {
            return [];
        }

        return DB::table('subject')
            ->whereIn('subj_id', $candidateIds)
            ->where('is_deleted', false)
            ->orderBy('subj_id')
            ->pluck('subj_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @return list<array{lrn: string, rfid_uid: string, stu_fname: string, stu_mname: ?string, stu_lname: string, gender: string}>
     */
    private function femaleCandidates(): array
    {
        return [
            [
                'lrn' => '202600000018',
                'rfid_uid' => 'A11B0101',
                'stu_fname' => 'Althea Mae',
                'stu_mname' => 'Santos',
                'stu_lname' => 'Fernandez',
                'gender' => 'female',
            ],
            [
                'lrn' => '202600000019',
                'rfid_uid' => 'A11B0102',
                'stu_fname' => 'Bianca Rose',
                'stu_mname' => 'Reyes',
                'stu_lname' => 'Soriano',
                'gender' => 'female',
            ],
            [
                'lrn' => '202600000020',
                'rfid_uid' => 'A11B0103',
                'stu_fname' => 'Camille Anne',
                'stu_mname' => 'Flores',
                'stu_lname' => 'Salazar',
                'gender' => 'female',
            ],
            [
                'lrn' => '202600000021',
                'rfid_uid' => 'A11B0104',
                'stu_fname' => 'Danica Claire',
                'stu_mname' => 'Morales',
                'stu_lname' => 'Pascual',
                'gender' => 'female',
            ],
            [
                'lrn' => '202600000022',
                'rfid_uid' => 'A11B0105',
                'stu_fname' => 'Erica Faith',
                'stu_mname' => 'Rivera',
                'stu_lname' => 'Domingo',
                'gender' => 'female',
            ],
            [
                'lrn' => '202600000023',
                'rfid_uid' => 'A11B0106',
                'stu_fname' => 'Fiona Grace',
                'stu_mname' => 'Gomez',
                'stu_lname' => 'Valdez',
                'gender' => 'female',
            ],
            [
                'lrn' => '202600000024',
                'rfid_uid' => 'A11B0107',
                'stu_fname' => 'Hannah Jane',
                'stu_mname' => 'Mercado',
                'stu_lname' => 'Corpuz',
                'gender' => 'female',
            ],
            [
                'lrn' => '202600000025',
                'rfid_uid' => 'A11B0108',
                'stu_fname' => 'Katrina Lynn',
                'stu_mname' => 'Ocampo',
                'stu_lname' => 'Tolentino',
                'gender' => 'female',
            ],
            [
                'lrn' => '202600000026',
                'rfid_uid' => 'A11B0109',
                'stu_fname' => 'Lianne Marie',
                'stu_mname' => 'Velasco',
                'stu_lname' => 'Aguilar',
                'gender' => 'female',
            ],
            [
                'lrn' => '202600000027',
                'rfid_uid' => 'A11B010A',
                'stu_fname' => 'Mikaela Hope',
                'stu_mname' => 'Diaz',
                'stu_lname' => 'Manalo',
                'gender' => 'female',
            ],
        ];
    }

    /**
     * @return list<array{lrn: string, rfid_uid: string, stu_fname: string, stu_mname: ?string, stu_lname: string, gender: string}>
     */
    private function maleCandidates(): array
    {
        return [
            [
                'lrn' => '202600000028',
                'rfid_uid' => 'A11B0201',
                'stu_fname' => 'Adrian Paul',
                'stu_mname' => 'Soriano',
                'stu_lname' => 'Macapagal',
                'gender' => 'male',
            ],
            [
                'lrn' => '202600000029',
                'rfid_uid' => 'A11B0202',
                'stu_fname' => 'Bryce Daniel',
                'stu_mname' => 'Pascual',
                'stu_lname' => 'Evangelista',
                'gender' => 'male',
            ],
            [
                'lrn' => '202600000030',
                'rfid_uid' => 'A11B0203',
                'stu_fname' => 'Caleb Vincent',
                'stu_mname' => 'Domingo',
                'stu_lname' => 'Panganiban',
                'gender' => 'male',
            ],
            [
                'lrn' => '202600000031',
                'rfid_uid' => 'A11B0204',
                'stu_fname' => 'Dylan Marco',
                'stu_mname' => 'Valdez',
                'stu_lname' => 'San Pedro',
                'gender' => 'male',
            ],
            [
                'lrn' => '202600000032',
                'rfid_uid' => 'A11B0205',
                'stu_fname' => 'Elijah Noah',
                'stu_mname' => 'Corpuz',
                'stu_lname' => 'Gutierrez',
                'gender' => 'male',
            ],
            [
                'lrn' => '202600000033',
                'rfid_uid' => 'A11B0206',
                'stu_fname' => 'Francis Jude',
                'stu_mname' => 'Tolentino',
                'stu_lname' => 'Sarmiento',
                'gender' => 'male',
            ],
            [
                'lrn' => '202600000034',
                'rfid_uid' => 'A11B0207',
                'stu_fname' => 'Gavin Luis',
                'stu_mname' => 'Aguilar',
                'stu_lname' => 'De Guzman',
                'gender' => 'male',
            ],
            [
                'lrn' => '202600000035',
                'rfid_uid' => 'A11B0208',
                'stu_fname' => 'Hector Ryan',
                'stu_mname' => 'Manalo',
                'stu_lname' => 'Enriquez',
                'gender' => 'male',
            ],
            [
                'lrn' => '202600000036',
                'rfid_uid' => 'A11B0209',
                'stu_fname' => 'Ian Cedric',
                'stu_mname' => 'Fernandez',
                'stu_lname' => 'Ignacio',
                'gender' => 'male',
            ],
            [
                'lrn' => '202600000037',
                'rfid_uid' => 'A11B020A',
                'stu_fname' => 'Jared Matteo',
                'stu_mname' => 'Salazar',
                'stu_lname' => 'Santiago',
                'gender' => 'male',
            ],
        ];
    }
}
