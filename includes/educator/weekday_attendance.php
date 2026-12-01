<?php

declare(strict_types=1);

/**
 * @return list<array{value:int,label:string}>
 */
function educator_weekday_options(): array
{
    return [
        ['value' => 1, 'label' => 'Понедельник'],
        ['value' => 2, 'label' => 'Вторник'],
        ['value' => 3, 'label' => 'Среда'],
        ['value' => 4, 'label' => 'Четверг'],
        ['value' => 5, 'label' => 'Пятница'],
        ['value' => 6, 'label' => 'Суббота'],
        ['value' => 7, 'label' => 'Воскресенье'],
    ];
}

function educator_weekday_label(int $isoWeekday): string
{
    foreach (educator_weekday_options() as $option) {
        if ((int) $option['value'] === $isoWeekday) {
            return (string) $option['label'];
        }
    }

    return 'День недели';
}

/**
 * ISO: 1=пн … 7=вс.
 */
function resolve_educator_weekday(?string $requested): int
{
    $value = (int) $requested;
    if ($value >= 1 && $value <= 7) {
        return $value;
    }

    return 6;
}

/**
 * Пропуски за все даты выбранного дня недели + рейтинги студентов.
 *
 * @return array{
 *   weekday: int,
 *   weekday_label: string,
 *   academic_year: string,
 *   period: string,
 *   dates_count: int,
 *   students_count: int,
 *   entries_count: int,
 *   excused: int,
 *   unexcused: int,
 *   sort: string,
 *   rating: list<array<string,mixed>>,
 *   days: list<array{
 *     date: string,
 *     date_label: string,
 *     entries: list<array<string,mixed>>,
 *     excused: int,
 *     unexcused: int
 *   }>
 * }
 */
function build_educator_weekday_attendance_report(
    int $isoWeekday,
    string $academicYear,
    string $period = 'year',
    string $sort = 'days'
): array {
    require_once __DIR__ . '/../attendance.php';

    $isoWeekday = resolve_educator_weekday((string) $isoWeekday);
    $academicYear = normalize_academic_year($academicYear) ?? get_default_academic_year();
    if (!in_array($period, ['1', '2', 'year'], true)) {
        $period = 'year';
    }
    if (!in_array($sort, ['days', 'hours', 'unexcused'], true)) {
        $sort = 'days';
    }

    $mysqlWeekday = $isoWeekday === 7 ? 0 : $isoWeekday - 1; // WEEKDAY(): пн=0 … вс=6
    $params = [$academicYear, $mysqlWeekday];
    $dateFilter = '';

    if ($period === '1' || $period === '2') {
        $bounds = get_attendance_semester_bounds($academicYear, $period);
        if ($bounds !== null) {
            $dateFilter = ' AND ad.attendance_date >= ? AND ad.attendance_date <= ?';
            $params[] = $bounds[0];
            $params[] = $bounds[1];
        }
    }

    $stmt = db()->prepare(
        'SELECT ad.attendance_date,
                g.number AS group_number,
                ae.student_id,
                COALESCE(NULLIF(ae.student_name, \'\'), s.full_name, \'Удалённый студент\') AS full_name,
                ae.excused_lessons,
                ae.unexcused_lessons,
                ae.reason_id,
                ar.name AS reason_name
         FROM attendance_days ad
         INNER JOIN attendance_entries ae ON ae.attendance_day_id = ad.id
         INNER JOIN study_groups g ON g.id = ad.group_id
         LEFT JOIN students s ON s.id = ae.student_id
         LEFT JOIN attendance_reasons ar ON ar.id = ae.reason_id
         WHERE ad.academic_year = ?
           AND WEEKDAY(ad.attendance_date) = ?
           AND (ae.excused_lessons > 0 OR ae.unexcused_lessons > 0)'
        . $dateFilter . '
         ORDER BY ad.attendance_date DESC, g.number ASC, full_name ASC'
    );
    $stmt->execute($params);

    $daysMap = [];
    $entriesCount = 0;
    $excusedTotal = 0;
    $unexcusedTotal = 0;
    $byStudent = [];

    foreach ($stmt->fetchAll() as $row) {
        $date = (string) $row['attendance_date'];
        $excused = (int) $row['excused_lessons'];
        $unexcused = (int) $row['unexcused_lessons'];
        $name = (string) $row['full_name'];
        $groupNumber = (string) $row['group_number'];
        $studentId = (int) ($row['student_id'] ?? 0);
        $studentKey = $studentId > 0 ? 'id:' . $studentId : 'name:' . mb_strtolower($name, 'UTF-8') . '|' . $groupNumber;

        if (!isset($daysMap[$date])) {
            $daysMap[$date] = [
                'date' => $date,
                'date_label' => format_attendance_date($date),
                'entries' => [],
                'excused' => 0,
                'unexcused' => 0,
            ];
        }

        $daysMap[$date]['entries'][] = [
            'group_number' => $groupNumber,
            'full_name' => $name,
            'excused' => $excused,
            'unexcused' => $unexcused,
            'reason_name' => (string) ($row['reason_name'] ?? ''),
        ];
        $daysMap[$date]['excused'] += $excused;
        $daysMap[$date]['unexcused'] += $unexcused;

        if (!isset($byStudent[$studentKey])) {
            $byStudent[$studentKey] = [
                'student_id' => $studentId,
                'full_name' => $name,
                'group_number' => $groupNumber,
                'excused' => 0,
                'unexcused' => 0,
                'hours' => 0,
                'days' => 0,
                'dates' => [],
            ];
        }
        $byStudent[$studentKey]['excused'] += $excused;
        $byStudent[$studentKey]['unexcused'] += $unexcused;
        $byStudent[$studentKey]['hours'] += $excused + $unexcused;
        if (!isset($byStudent[$studentKey]['dates'][$date])) {
            $byStudent[$studentKey]['dates'][$date] = format_attendance_date($date);
            $byStudent[$studentKey]['days']++;
        }

        $entriesCount++;
        $excusedTotal += $excused;
        $unexcusedTotal += $unexcused;
    }

    $rating = [];
    foreach ($byStudent as $row) {
        $dateKeys = array_keys($row['dates']);
        rsort($dateKeys);
        $dateLabels = [];
        foreach ($dateKeys as $dateKey) {
            $dateLabels[] = $row['dates'][$dateKey];
        }
        $row['date_labels'] = $dateLabels;
        $row['dates_text'] = implode(', ', $dateLabels);
        unset($row['dates']);
        $rating[] = $row;
    }

    usort($rating, static function (array $a, array $b) use ($sort): int {
        if ($sort === 'hours') {
            return [$b['hours'], $b['days'], $b['unexcused'], $a['full_name']]
                <=> [$a['hours'], $a['days'], $a['unexcused'], $b['full_name']];
        }
        if ($sort === 'unexcused') {
            return [$b['unexcused'], $b['days'], $b['hours'], $a['full_name']]
                <=> [$a['unexcused'], $a['days'], $a['hours'], $b['full_name']];
        }

        return [$b['days'], $b['hours'], $b['unexcused'], $a['full_name']]
            <=> [$a['days'], $a['hours'], $a['unexcused'], $b['full_name']];
    });

    $rank = 1;
    foreach ($rating as $i => $row) {
        $rating[$i]['rank'] = $rank++;
    }

    return [
        'weekday' => $isoWeekday,
        'weekday_label' => educator_weekday_label($isoWeekday),
        'academic_year' => $academicYear,
        'period' => $period,
        'sort' => $sort,
        'dates_count' => count($daysMap),
        'students_count' => count($byStudent),
        'entries_count' => $entriesCount,
        'excused' => $excusedTotal,
        'unexcused' => $unexcusedTotal,
        'rating' => $rating,
        'days' => array_values($daysMap),
    ];
}
