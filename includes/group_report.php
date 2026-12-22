<?php

declare(strict_types=1);

require_once __DIR__ . '/students.php';
require_once __DIR__ . '/gradebook.php';
require_once __DIR__ . '/glaz.php';
require_once __DIR__ . '/student_activities.php';
require_once __DIR__ . '/student_sanctions.php';
require_once __DIR__ . '/attendance.php';

/**
 * Аналитическая справка по группе на основе карточек студентов.
 * Пересчитывается при каждом открытии (после сохранения карточек).
 */
function build_group_report(array $students, ?int $groupId = null): array
{
    $total = count($students);
    $male = 0;
    $female = 0;
    $genderUnknown = 0;
    $ages = [];
    $minor = 0;
    $adult = 0;
    $ageUnknown = 0;
    $districts = [];
    $withDistrict = 0;
    $lowIncome = 0;
    $familyComplete = 0;
    $familyNoFather = 0;
    $familyNoMother = 0;
    $familyUnknown = 0;
    $largeFamily = 0;
    $dormitory = 0;
    $nonresidentApartment = 0;
    $withoutParentalCare = 0;

    foreach ($students as $student) {
        $gender = (string) ($student['gender'] ?? '');
        if ($gender === 'male') {
            $male++;
        } elseif ($gender === 'female') {
            $female++;
        } else {
            $genderUnknown++;
        }

        $age = student_age_years(isset($student['birth_date']) ? (string) $student['birth_date'] : null);
        if ($age === null) {
            $ageUnknown++;
        } else {
            $ages[] = $age;
            if ($age < 18) {
                $minor++;
            } else {
                $adult++;
            }
        }

        $district = student_geography_label($student);
        if ($district !== '') {
            $withDistrict++;
            $key = mb_strtolower($district);
            if (!isset($districts[$key])) {
                $districts[$key] = ['name' => $district, 'count' => 0];
            }
            $districts[$key]['count']++;
        }

        if (!empty($student['is_low_income'])) {
            $lowIncome++;
        }

        $familyType = (string) ($student['family_type'] ?? '');
        if ($familyType === 'complete') {
            $familyComplete++;
        } elseif ($familyType === 'no_father') {
            $familyNoFather++;
        } elseif ($familyType === 'no_mother') {
            $familyNoMother++;
        } else {
            $familyUnknown++;
        }

        if ((int) ($student['siblings_under_18'] ?? 0) >= 2) {
            $largeFamily++;
        }

        if ((string) ($student['residence_type'] ?? '') === 'dormitory') {
            $dormitory++;
        }

        if (
            !empty($student['is_nonresident'])
            && (string) ($student['residence_type'] ?? '') === 'apartment'
        ) {
            $nonresidentApartment++;
        }

        if (!empty($student['without_parental_care'])) {
            $withoutParentalCare++;
        }
    }

    uasort($districts, static function (array $a, array $b): int {
        if ($a['count'] === $b['count']) {
            return strcmp($a['name'], $b['name']);
        }

        return $b['count'] <=> $a['count'];
    });

    $avgAge = $ages === [] ? null : round(array_sum($ages) / count($ages), 1);
    $minAge = $ages === [] ? null : min($ages);
    $maxAge = $ages === [] ? null : max($ages);

    $report = [
        'total' => $total,
        'male' => $male,
        'female' => $female,
        'gender_unknown' => $genderUnknown,
        'avg_age' => $avgAge,
        'min_age' => $minAge,
        'max_age' => $maxAge,
        'minor' => $minor,
        'adult' => $adult,
        'age_unknown' => $ageUnknown,
        'districts' => array_values($districts),
        'district_unknown' => $total - $withDistrict,
        'low_income' => $lowIncome,
        'family_complete' => $familyComplete,
        'family_no_father' => $familyNoFather,
        'family_no_mother' => $familyNoMother,
        'family_incomplete' => $familyNoFather + $familyNoMother,
        'family_unknown' => $familyUnknown,
        'large_family' => $largeFamily,
        'dormitory' => $dormitory,
        'nonresident_apartment' => $nonresidentApartment,
        'without_parental_care' => $withoutParentalCare,
        'sanctions' => build_group_sanctions_report($students),
        'activities' => build_group_activities_report($students),
    ];

    $report = array_merge($report, build_group_report_academic($students, $groupId));
    $report['attention_students'] = build_group_attention_students(
        $students,
        $groupId,
        $report['debtors'] ?? [],
        $report['sanctions'] ?? [],
        3
    );

    return $report;
}

/**
 * Топ студентов группы, требующих внимания куратора.
 *
 * @param list<array<string, mixed>> $students
 * @param list<array<string, mixed>> $debtors
 * @param list<array<string, mixed>> $sanctions
 * @return list<array{
 *   student_id: int,
 *   full_name: string,
 *   score: int,
 *   debts: int,
 *   unexcused: int,
 *   sanctions: int,
 *   reasons: list<string>
 * }>
 */
function build_group_attention_students(
    array $students,
    ?int $groupId,
    array $debtors,
    array $sanctions,
    int $limit = 3
): array {
    if ($students === [] || $limit < 1) {
        return [];
    }

    $byId = [];
    foreach ($students as $student) {
        $id = (int) ($student['id'] ?? 0);
        if ($id < 1) {
            continue;
        }
        $byId[$id] = [
            'student_id' => $id,
            'full_name' => (string) ($student['full_name'] ?? ''),
            'score' => 0,
            'debts' => 0,
            'unexcused' => 0,
            'sanctions' => 0,
            'reasons' => [],
        ];
    }

    if ($byId === []) {
        return [];
    }

    foreach ($debtors as $debtor) {
        $id = (int) ($debtor['student_id'] ?? 0);
        if (!isset($byId[$id])) {
            continue;
        }
        $debtCount = count($debtor['subjects'] ?? []);
        if ($debtCount <= 0) {
            continue;
        }
        $byId[$id]['debts'] = $debtCount;
        $byId[$id]['score'] += $debtCount * 4;
        $byId[$id]['reasons'][] = 'задолженности: ' . $debtCount;
    }

    if ($groupId !== null && $groupId > 0) {
        $year = '';
        try {
            $period = get_active_gradebook_period();
            $year = (string) ($period['academic_year'] ?? '');
        } catch (Throwable $e) {
            $year = get_default_academic_year();
        }
        if ($year === '') {
            $year = get_default_academic_year();
        }

        $attendance = fetch_group_attendance_student_totals($groupId, $year);
        foreach ($attendance as $studentId => $totals) {
            if (!isset($byId[$studentId])) {
                continue;
            }
            $unexcused = (int) ($totals['unexcused_lessons'] ?? 0);
            if ($unexcused <= 0) {
                continue;
            }
            $byId[$studentId]['unexcused'] = $unexcused;
            $byId[$studentId]['score'] += $unexcused;
            $byId[$studentId]['reasons'][] = 'пропуски без ув. причины: ' . $unexcused;
        }
    }

    foreach ($sanctions as $item) {
        $id = (int) ($item['student_id'] ?? 0);
        if (!isset($byId[$id])) {
            continue;
        }
        $byId[$id]['sanctions'] += 1;
        $byId[$id]['score'] += 5;
    }

    foreach ($byId as &$row) {
        if ((int) $row['sanctions'] > 0) {
            $row['reasons'][] = 'взыскания: ' . (int) $row['sanctions'];
        }
    }
    unset($row);

    $list = array_values(array_filter(
        $byId,
        static fn (array $row): bool => (int) $row['score'] > 0
    ));

    usort($list, static function (array $a, array $b): int {
        if ((int) $a['score'] !== (int) $b['score']) {
            return (int) $b['score'] <=> (int) $a['score'];
        }
        if ((int) $a['debts'] !== (int) $b['debts']) {
            return (int) $b['debts'] <=> (int) $a['debts'];
        }
        if ((int) $a['unexcused'] !== (int) $b['unexcused']) {
            return (int) $b['unexcused'] <=> (int) $a['unexcused'];
        }

        return strcasecmp((string) $a['full_name'], (string) $b['full_name']);
    });

    return array_slice($list, 0, $limit);
}

/**
 * Успеваемость и академические задолженности по группе.
 */
function build_group_report_academic(array $students, ?int $groupId): array
{
    $result = [
        'absolute_percent' => null,
        'quality_percent' => null,
        'assessed_students' => 0,
        'with_twos_count' => 0,
        'only_good_count' => 0,
        'excellent_count' => 0,
        'with_twos' => [],
        'only_good' => [],
        'excellent' => [],
        'academic_period_label' => '',
        'academic_available' => false,
        'debts' => [],
        'debtors' => [],
        'debtors_count' => 0,
        'debts_count' => 0,
    ];

    if ($students === []) {
        return $result;
    }

    $studentIds = [];
    $studentNames = [];
    foreach ($students as $student) {
        $id = (int) $student['id'];
        $studentIds[$id] = true;
        $studentNames[$id] = (string) $student['full_name'];
    }

    $period = get_active_gradebook_period();
    $year = (string) ($period['academic_year'] ?? '');
    $semester = (string) ($period['semester'] ?? '1');
    $result['academic_period_label'] = $year !== ''
        ? ($year . ' · ' . semester_label($semester))
        : '';

    if ($groupId !== null && $groupId > 0 && $year !== '') {
        $subjects = get_group_curriculum_subjects($groupId, $year, $semester);
        $grades = $subjects !== []
            ? get_gradebook_grades_from_journal($groupId, $year, $semester)
            : [];
        require_once __DIR__ . '/individual_schedule.php';
        require_once __DIR__ . '/session_transfer.php';
        $igoIds = get_group_individual_schedule_ids((int) $groupId, $year, $semester);
        $transferIds = get_group_session_transfer_ids((int) $groupId, $year, $semester);
        $lists = build_gradebook_student_lists($students, $subjects, $grades, $igoIds, $transferIds);
        $summary = build_gradebook_summary($students, $subjects, $grades, $igoIds, $transferIds);

        $result['absolute_percent'] = (int) ($summary['assessed_students'] ?? 0) > 0
            ? (float) $summary['absolute_percent']
            : null;
        $result['quality_percent'] = (int) ($summary['assessed_students'] ?? 0) > 0
            ? (float) $summary['quality_percent']
            : null;
        $result['assessed_students'] = (int) ($summary['assessed_students'] ?? 0);
        $result['with_twos'] = $lists['with_twos'];
        $result['only_good'] = $lists['only_good'];
        $result['excellent'] = $lists['excellent'];
        $result['with_twos_count'] = count($lists['with_twos']);
        $result['only_good_count'] = count($lists['only_good']);
        $result['excellent_count'] = count($lists['excellent']);
        $result['academic_available'] = (int) ($summary['assessed_students'] ?? 0) > 0
            || $subjects !== [];
    }

    $debtors = [];
    $debtsFlat = [];
    foreach (get_academic_debts_for_students(array_keys($studentIds)) as $debt) {
        $studentId = (int) ($debt['live_student_id'] ?? $debt['student_id'] ?? 0);
        if (!isset($studentIds[$studentId])) {
            $studentId = (int) ($debt['student_id'] ?? 0);
        }
        if (!isset($studentIds[$studentId])) {
            continue;
        }

        $name = $studentNames[$studentId] !== ''
            ? $studentNames[$studentId]
            : (string) $debt['student_name'];
        $subject = (string) $debt['subject_name'];
        $periodLabel = (string) $debt['period_label'];

        $debtsFlat[] = [
            'student_id' => $studentId,
            'student_name' => $name,
            'subject_name' => $subject,
            'period_label' => $periodLabel,
        ];

        if (!isset($debtors[$studentId])) {
            $debtors[$studentId] = [
                'student_id' => $studentId,
                'student_name' => $name,
                'subjects' => [],
            ];
        }
        $debtors[$studentId]['subjects'][] = [
            'subject_name' => $subject,
            'period_label' => $periodLabel,
        ];
    }

    usort($debtsFlat, static function (array $a, array $b): int {
        $nameCmp = strcasecmp($a['student_name'], $b['student_name']);
        if ($nameCmp !== 0) {
            return $nameCmp;
        }

        return strcmp($a['period_label'], $b['period_label']);
    });

    $debtorList = array_values($debtors);
    usort($debtorList, static fn (array $a, array $b): int => strcasecmp($a['student_name'], $b['student_name']));

    $result['debts'] = $debtsFlat;
    $result['debtors'] = $debtorList;
    $result['debtors_count'] = count($debtorList);
    $result['debts_count'] = count($debtsFlat);

    return $result;
}

function format_group_report_number($value, string $empty = '—'): string
{
    if ($value === null || $value === '') {
        return $empty;
    }

    if (is_float($value)) {
        $formatted = rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');

        return $formatted !== '' ? $formatted : '0';
    }

    return (string) $value;
}
