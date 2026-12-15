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

/** @return 'weekday'|'date'|'student' */
function resolve_educator_absence_search_mode(?string $requested): string
{
    $mode = trim((string) $requested);
    if (in_array($mode, ['weekday', 'date', 'student'], true)) {
        return $mode;
    }

    return 'weekday';
}

function resolve_educator_calendar_date(?string $requested): string
{
    $requested = trim((string) $requested);
    if ($requested !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $requested) === 1) {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $requested);
        if ($dt instanceof DateTimeImmutable && $dt->format('Y-m-d') === $requested) {
            return $requested;
        }
    }

    return (new DateTimeImmutable('today'))->format('Y-m-d');
}

/**
 * Пропуски за одну дату: сводка по группам + детализация.
 *
 * @return array{
 *   date: string,
 *   date_label: string,
 *   weekday_label: string,
 *   groups_count: int,
 *   students_count: int,
 *   excused: int,
 *   unexcused: int,
 *   groups: list<array<string,mixed>>,
 *   entries: list<array<string,mixed>>
 * }
 */
function build_educator_date_absences_report(string $date): array
{
    require_once __DIR__ . '/../attendance.php';

    $date = resolve_educator_calendar_date($date);
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $date) ?: new DateTimeImmutable('today');
    $isoWeekday = (int) $dt->format('N');

    $stmt = db()->prepare(
        'SELECT ad.group_id,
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
         WHERE ad.attendance_date = ?
           AND (ae.excused_lessons > 0 OR ae.unexcused_lessons > 0)
         ORDER BY g.number ASC, full_name ASC'
    );
    $stmt->execute([$date]);

    $groupsMap = [];
    $entries = [];
    $excusedTotal = 0;
    $unexcusedTotal = 0;
    $students = [];

    foreach ($stmt->fetchAll() as $row) {
        $groupId = (int) $row['group_id'];
        $groupNumber = (string) $row['group_number'];
        $excused = (int) $row['excused_lessons'];
        $unexcused = (int) $row['unexcused_lessons'];
        $name = (string) $row['full_name'];
        $studentId = (int) ($row['student_id'] ?? 0);
        $reasonName = trim((string) ($row['reason_name'] ?? ''));
        $studentKey = $studentId > 0
            ? 'id:' . $studentId
            : 'name:' . mb_strtolower($name, 'UTF-8') . '|' . $groupNumber;

        if (!isset($groupsMap[$groupId])) {
            $groupsMap[$groupId] = [
                'group_id' => $groupId,
                'group_number' => $groupNumber,
                'students_count' => 0,
                'excused' => 0,
                'unexcused' => 0,
                'hours' => 0,
                'reasons' => [],
                '_students' => [],
            ];
        }

        $groupsMap[$groupId]['excused'] += $excused;
        $groupsMap[$groupId]['unexcused'] += $unexcused;
        $groupsMap[$groupId]['hours'] += $excused + $unexcused;
        if (!isset($groupsMap[$groupId]['_students'][$studentKey])) {
            $groupsMap[$groupId]['_students'][$studentKey] = true;
            $groupsMap[$groupId]['students_count']++;
        }
        if ($reasonName !== '') {
            if (!isset($groupsMap[$groupId]['reasons'][$reasonName])) {
                $groupsMap[$groupId]['reasons'][$reasonName] = 0;
            }
            $groupsMap[$groupId]['reasons'][$reasonName] += $excused > 0 ? $excused : 0;
        }

        $entries[] = [
            'group_number' => $groupNumber,
            'full_name' => $name,
            'excused' => $excused,
            'unexcused' => $unexcused,
            'reason_name' => $reasonName,
        ];
        $students[$studentKey] = true;
        $excusedTotal += $excused;
        $unexcusedTotal += $unexcused;
    }

    $groups = [];
    foreach ($groupsMap as $group) {
        unset($group['_students']);
        $reasonParts = [];
        foreach ($group['reasons'] as $reason => $count) {
            if ($count > 0) {
                $reasonParts[] = $reason . ' — ' . $count;
            }
        }
        $group['reasons_text'] = $reasonParts !== [] ? implode('; ', $reasonParts) : '—';
        unset($group['reasons']);
        $groups[] = $group;
    }

    usort(
        $groups,
        static fn (array $a, array $b): int => strnatcasecmp(
            (string) $a['group_number'],
            (string) $b['group_number']
        )
    );

    return [
        'date' => $date,
        'date_label' => format_attendance_date($date),
        'weekday_label' => educator_weekday_label($isoWeekday),
        'groups_count' => count($groups),
        'students_count' => count($students),
        'excused' => $excusedTotal,
        'unexcused' => $unexcusedTotal,
        'groups' => $groups,
        'entries' => $entries,
    ];
}

/**
 * Поиск студентов с пропусками по ФИО (для выбора).
 *
 * @return list<array{student_id:int,full_name:string,group_number:string,absences:int}>
 */
function search_educator_students_with_absences(
    string $query,
    string $academicYear,
    string $period = 'year',
    int $limit = 30
): array {
    require_once __DIR__ . '/../attendance.php';

    $query = trim($query);
    if ($query === '' || mb_strlen($query, 'UTF-8') < 2) {
        return [];
    }

    $academicYear = normalize_academic_year($academicYear) ?? get_default_academic_year();
    if (!in_array($period, ['1', '2', 'year'], true)) {
        $period = 'year';
    }

    $params = [$academicYear];
    $dateFilter = '';
    if ($period === '1' || $period === '2') {
        $bounds = get_attendance_semester_bounds($academicYear, $period);
        if ($bounds !== null) {
            $dateFilter = ' AND ad.attendance_date >= ? AND ad.attendance_date <= ?';
            $params[] = $bounds[0];
            $params[] = $bounds[1];
        }
    }

    $like = '%' . mb_strtolower($query, 'UTF-8') . '%';
    $params[] = $like;
    $params[] = $like;
    $limit = max(1, min(50, $limit));

    $stmt = db()->prepare(
        'SELECT ae.student_id,
                COALESCE(NULLIF(ae.student_name, \'\'), s.full_name, \'Удалённый студент\') AS full_name,
                g.number AS group_number,
                COUNT(*) AS absences
         FROM attendance_days ad
         INNER JOIN attendance_entries ae ON ae.attendance_day_id = ad.id
         INNER JOIN study_groups g ON g.id = ad.group_id
         LEFT JOIN students s ON s.id = ae.student_id
         WHERE ad.academic_year = ?
           AND (ae.excused_lessons > 0 OR ae.unexcused_lessons > 0)'
        . $dateFilter . '
           AND (
                LOWER(COALESCE(NULLIF(ae.student_name, \'\'), s.full_name, \'\')) LIKE ?
                OR LOWER(COALESCE(s.full_name, \'\')) LIKE ?
           )
         GROUP BY ae.student_id, full_name, g.number
         ORDER BY absences DESC, full_name ASC
         LIMIT ' . $limit
    );
    $stmt->execute($params);

    $rows = [];
    foreach ($stmt->fetchAll() as $row) {
        $rows[] = [
            'student_id' => (int) ($row['student_id'] ?? 0),
            'full_name' => (string) $row['full_name'],
            'group_number' => (string) $row['group_number'],
            'absences' => (int) $row['absences'],
        ];
    }

    return $rows;
}

/**
 * Все пропуски выбранного студента за период.
 *
 * @return array{
 *   student_id: int,
 *   full_name: string,
 *   group_number: string,
 *   academic_year: string,
 *   period: string,
 *   days_count: int,
 *   excused: int,
 *   unexcused: int,
 *   hours: int,
 *   entries: list<array<string,mixed>>,
 *   found: bool
 * }
 */
function build_educator_student_absences_report(
    int $studentId,
    string $academicYear,
    string $period = 'year'
): array {
    require_once __DIR__ . '/../attendance.php';

    $academicYear = normalize_academic_year($academicYear) ?? get_default_academic_year();
    if (!in_array($period, ['1', '2', 'year'], true)) {
        $period = 'year';
    }

    $empty = [
        'student_id' => $studentId,
        'full_name' => '',
        'group_number' => '',
        'academic_year' => $academicYear,
        'period' => $period,
        'days_count' => 0,
        'excused' => 0,
        'unexcused' => 0,
        'hours' => 0,
        'entries' => [],
        'found' => false,
    ];

    if ($studentId <= 0) {
        return $empty;
    }

    $params = [$academicYear, $studentId];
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
                COALESCE(NULLIF(ae.student_name, \'\'), s.full_name, \'Удалённый студент\') AS full_name,
                ae.excused_lessons,
                ae.unexcused_lessons,
                ar.name AS reason_name
         FROM attendance_days ad
         INNER JOIN attendance_entries ae ON ae.attendance_day_id = ad.id
         INNER JOIN study_groups g ON g.id = ad.group_id
         LEFT JOIN students s ON s.id = ae.student_id
         LEFT JOIN attendance_reasons ar ON ar.id = ae.reason_id
         WHERE ad.academic_year = ?
           AND ae.student_id = ?
           AND (ae.excused_lessons > 0 OR ae.unexcused_lessons > 0)'
        . $dateFilter . '
         ORDER BY ad.attendance_date DESC'
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    if ($rows === []) {
        $nameStmt = db()->prepare(
            'SELECT s.full_name, g.number AS group_number
             FROM students s
             LEFT JOIN study_groups g ON g.id = s.group_id
             WHERE s.id = ?
             LIMIT 1'
        );
        $nameStmt->execute([$studentId]);
        $meta = $nameStmt->fetch();
        if ($meta) {
            $empty['full_name'] = (string) $meta['full_name'];
            $empty['group_number'] = (string) ($meta['group_number'] ?? '');
            $empty['found'] = true;
        }

        return $empty;
    }

    $entries = [];
    $excusedTotal = 0;
    $unexcusedTotal = 0;
    $dates = [];
    $fullName = (string) $rows[0]['full_name'];
    $groupNumber = (string) $rows[0]['group_number'];

    foreach ($rows as $row) {
        $date = (string) $row['attendance_date'];
        $excused = (int) $row['excused_lessons'];
        $unexcused = (int) $row['unexcused_lessons'];
        $dates[$date] = true;
        $excusedTotal += $excused;
        $unexcusedTotal += $unexcused;
        $entries[] = [
            'date' => $date,
            'date_label' => format_attendance_date($date),
            'weekday_label' => educator_weekday_label((int) (new DateTimeImmutable($date))->format('N')),
            'group_number' => (string) $row['group_number'],
            'excused' => $excused,
            'unexcused' => $unexcused,
            'reason_name' => (string) ($row['reason_name'] ?? ''),
        ];
    }

    return [
        'student_id' => $studentId,
        'full_name' => $fullName,
        'group_number' => $groupNumber,
        'academic_year' => $academicYear,
        'period' => $period,
        'days_count' => count($dates),
        'excused' => $excusedTotal,
        'unexcused' => $unexcusedTotal,
        'hours' => $excusedTotal + $unexcusedTotal,
        'entries' => $entries,
        'found' => true,
    ];
}
