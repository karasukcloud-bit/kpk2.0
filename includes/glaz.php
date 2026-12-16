<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/organization.php';
require_once __DIR__ . '/students.php';
require_once __DIR__ . '/gradebook.php';
require_once __DIR__ . '/curriculum.php';
require_once __DIR__ . '/archive.php';

function normalize_glaz_source(string $source): string
{
    return $source === 'manual_brs' ? 'manual_brs' : 'journal';
}

function glaz_source_label(string $source): string
{
    return normalize_glaz_source($source) === 'manual_brs' ? 'Ручное БРС' : 'Журнал';
}

function glaz_debt_key(
    int $studentId,
    int $curriculumItemId,
    string $academicYear,
    string $semester,
    string $source = 'journal'
): string {
    return $studentId . ':' . $curriculumItemId . ':' . $academicYear . ':' . $semester
        . ':' . normalize_glaz_source($source);
}

function glaz_period_label(string $academicYear, string $semester): string
{
    return $academicYear . ' · ' . semester_label($semester);
}

/** @param list<array<string, mixed>> $debts */
function glaz_sort_debts(array &$debts): void
{
    usort($debts, static function (array $a, array $b): int {
        $groupCmp = strnatcasecmp((string) $a['group_number'], (string) $b['group_number']);
        if ($groupCmp !== 0) {
            return $groupCmp;
        }

        $nameCmp = strcasecmp((string) $a['student_name'], (string) $b['student_name']);
        if ($nameCmp !== 0) {
            return $nameCmp;
        }

        $yearCmp = strcmp((string) $b['academic_year'], (string) $a['academic_year']);
        if ($yearCmp !== 0) {
            return $yearCmp;
        }

        $semCmp = strcmp((string) $a['semester'], (string) $b['semester']);
        if ($semCmp !== 0) {
            return $semCmp;
        }

        $subjCmp = strcasecmp((string) $a['subject_name'], (string) $b['subject_name']);
        if ($subjCmp !== 0) {
            return $subjCmp;
        }

        return strcmp((string) ($a['source'] ?? 'journal'), (string) ($b['source'] ?? 'journal'));
    });
}

/** ID студентов, исключённых из ГЛАЗ (отчисленные; архивы не затрагиваются). */
function get_student_ids_excluded_from_glaz(): array
{
    static $ids = null;
    if ($ids !== null) {
        return $ids;
    }

    $ids = [];
    if (!db()->query("SHOW TABLES LIKE 'expelled_students'")->fetch()) {
        return $ids;
    }

    $stmt = db()->query(
        'SELECT original_student_id
         FROM expelled_students
         WHERE original_student_id IS NOT NULL
           AND is_restored = 0'
    );
    foreach ($stmt->fetchAll() as $row) {
        $ids[(int) $row['original_student_id']] = true;
    }

    return $ids;
}

/** Ключ «Фамилия Имя» для сопоставления архивного ФИ с текущим ФИО. */
function glaz_name_fi_key(string $fullName): string
{
    $normalized = preg_replace('/\s+/u', ' ', trim($fullName)) ?? '';
    $fi = person_last_first_name($normalized);

    return mb_strtolower($fi, 'UTF-8');
}

/**
 * Активные студенты, проиндексированные по «фамилия имя».
 *
 * @return array<string, list<array<string, mixed>>>
 */
function glaz_active_students_fi_index(): array
{
    static $index = null;
    if ($index !== null) {
        return $index;
    }

    $index = [];
    $stmt = db()->query(
        'SELECT s.id, s.full_name, s.group_id, g.number AS group_number
         FROM students s
         INNER JOIN study_groups g ON g.id = s.group_id
         WHERE s.removed_at IS NULL'
    );
    foreach ($stmt->fetchAll() as $row) {
        $key = glaz_name_fi_key((string) $row['full_name']);
        if ($key === '') {
            continue;
        }
        $index[$key][] = [
            'id' => (int) $row['id'],
            'full_name' => (string) $row['full_name'],
            'group_id' => (int) $row['group_id'],
            'group_number' => (string) $row['group_number'],
        ];
    }

    return $index;
}

/**
 * Живой студент для долга из архива: по id, иначе уникальное совпадение ФИ
 * (архив часто без отчества, в списках — полное ФИО / другой id после импорта).
 *
 * @return array{id:int,full_name:string,group_id:int,group_number:string}|null
 */
function glaz_resolve_live_student(int $archiveStudentId, string $archiveFullName): ?array
{
    $index = glaz_active_students_fi_index();
    $fiKey = glaz_name_fi_key($archiveFullName);
    $candidates = $fiKey !== '' ? ($index[$fiKey] ?? []) : [];

    $direct = null;
    foreach ($candidates as $row) {
        if ((int) $row['id'] === $archiveStudentId) {
            $direct = $row;
            break;
        }
    }
    if ($direct === null) {
        $stmt = db()->prepare(
            'SELECT s.id, s.full_name, s.group_id, g.number AS group_number
             FROM students s
             INNER JOIN study_groups g ON g.id = s.group_id
             WHERE s.id = ? AND s.removed_at IS NULL
             LIMIT 1'
        );
        $stmt->execute([$archiveStudentId]);
        $row = $stmt->fetch();
        if ($row) {
            $direct = [
                'id' => (int) $row['id'],
                'full_name' => (string) $row['full_name'],
                'group_id' => (int) $row['group_id'],
                'group_number' => (string) $row['group_number'],
            ];
        }
    }

    $others = array_values(array_filter(
        $candidates,
        static fn (array $row): bool => (int) $row['id'] !== $archiveStudentId
    ));

    // Дубликат: архивный id ещё в старой группе, актуальная карточка с ФИО — в другой.
    if ($direct !== null && count($others) === 1) {
        $other = $others[0];
        if ((int) $other['group_id'] !== (int) $direct['group_id']) {
            return $other;
        }
        $directParts = split_person_full_name($direct['full_name']);
        $otherParts = split_person_full_name($other['full_name']);
        if ($directParts['middle_name'] === '' && $otherParts['middle_name'] !== '') {
            return $other;
        }
    }

    if ($direct !== null) {
        return $direct;
    }

    if (count($candidates) === 1) {
        return $candidates[0];
    }

    return null;
}

/**
 * Группа для строки ГЛАЗ: текущая, если студент есть в списках; иначе группа долга.
 *
 * @return array{
 *   group_id: int,
 *   group_number: string,
 *   debt_group_number: string,
 *   debt_group_differs: bool,
 *   has_current_group: bool
 * }
 */
function glaz_resolve_display_group(
    int $debtGroupId,
    string $debtGroupNumber,
    ?int $currentGroupId,
    string $currentGroupNumber
): array {
    $debtGroupNumber = trim($debtGroupNumber);
    $currentGroupNumber = trim($currentGroupNumber);
    $hasCurrentGroup = $currentGroupId !== null
        && $currentGroupId > 0
        && $currentGroupNumber !== '';

    if ($hasCurrentGroup) {
        return [
            'group_id' => $currentGroupId,
            'group_number' => $currentGroupNumber,
            'debt_group_number' => $debtGroupNumber,
            'debt_group_differs' => $debtGroupNumber !== ''
                && $debtGroupNumber !== $currentGroupNumber,
            'has_current_group' => true,
        ];
    }

    return [
        'group_id' => $debtGroupId,
        'group_number' => $debtGroupNumber,
        'debt_group_number' => $debtGroupNumber,
        'debt_group_differs' => false,
        'has_current_group' => false,
    ];
}

function get_all_academic_debts(): array
{
    $excluded = get_student_ids_excluded_from_glaz();

    $stmt = db()->query(
        "SELECT g.student_id, g.curriculum_item_id,
                g.group_id AS debt_group_id,
                st.group_id AS current_group_id,
                ap.academic_year, ap.semester, ap.archived_at,
                COALESCE(st.full_name, ags.full_name) AS student_name,
                cur_g.number AS current_group_number,
                agg.group_number AS debt_group_number,
                agsub.subject_name
         FROM archive_gradebook_grades g
         INNER JOIN archive_periods ap
            ON ap.id = g.archive_id AND ap.archive_type = 'gradebook'
         INNER JOIN archive_gradebook_students ags
            ON ags.archive_id = g.archive_id
           AND ags.group_id = g.group_id
           AND ags.student_id = g.student_id
         INNER JOIN archive_gradebook_groups agg
            ON agg.archive_id = g.archive_id AND agg.group_id = g.group_id
         INNER JOIN archive_gradebook_subjects agsub
            ON agsub.archive_id = g.archive_id
           AND agsub.group_id = g.group_id
           AND agsub.curriculum_item_id = g.curriculum_item_id
         LEFT JOIN students st
            ON st.id = g.student_id AND st.removed_at IS NULL
         LEFT JOIN study_groups cur_g
            ON cur_g.id = st.group_id
         WHERE g.grade = 2"
    );

    $debts = [];
    foreach ($stmt->fetchAll() as $row) {
        $studentId = (int) $row['student_id'];
        if (isset($excluded[$studentId])) {
            continue;
        }

        $itemId = (int) $row['curriculum_item_id'];
        $year = (string) $row['academic_year'];
        $semester = (string) $row['semester'];
        $key = glaz_debt_key($studentId, $itemId, $year, $semester, 'journal');
        $causeDetail = '';
        $suggestedCommissionIds = [];
        require_once __DIR__ . '/curriculum_composites.php';
        $debtSemester = (string) ($row['semester'] ?? '');
        if (curriculum_item_has_children($itemId, $debtSemester !== '' ? $debtSemester : null)) {
            $breakdown = get_composite_grade_breakdown(
                $itemId,
                $studentId,
                $debtSemester !== '' ? $debtSemester : null
            );
            $causeLines = [];
            foreach ($breakdown['cause_parts'] as $part) {
                $line = (string) ($part['subject_name'] ?? 'Раздел');
                $line .= ' (2)';
                $teacherName = trim((string) ($part['teacher_name'] ?? ''));
                if ($teacherName !== '') {
                    $line .= ' — ' . $teacherName;
                }
                $causeLines[] = $line;
                if (!empty($part['teacher_id'])) {
                    $suggestedCommissionIds[] = (int) $part['teacher_id'];
                }
            }
            if ($causeLines === []) {
                foreach ($breakdown['parts'] as $part) {
                    if (($part['grade'] ?? null) === null) {
                        continue;
                    }
                    $causeLines[] = (string) ($part['subject_name'] ?? 'Раздел')
                        . ' (' . (int) $part['grade'] . ')'
                        . (!empty($part['teacher_name']) ? ' — ' . $part['teacher_name'] : '');
                }
            }
            $causeDetail = implode('; ', $causeLines);
            $suggestedCommissionIds = array_values(array_unique($suggestedCommissionIds));
        }

        $archiveName = (string) ($row['student_name'] ?? '');
        $live = glaz_resolve_live_student($studentId, $archiveName);
        $liveStudentId = $live['id'] ?? $studentId;
        if (isset($excluded[$liveStudentId])) {
            continue;
        }

        $display = glaz_resolve_display_group(
            (int) $row['debt_group_id'],
            (string) ($row['debt_group_number'] ?? ''),
            $live['group_id'] ?? null,
            (string) ($live['group_number'] ?? '')
        );

        $debts[] = [
            'student_id' => $studentId,
            'live_student_id' => $liveStudentId,
            'curriculum_item_id' => $itemId,
            'group_id' => $display['group_id'],
            'group_number' => $display['group_number'],
            'debt_group_number' => $display['debt_group_number'],
            'debt_group_differs' => $display['debt_group_differs'],
            'has_current_group' => $display['has_current_group'],
            'student_name' => (string) ($live['full_name'] ?? $archiveName),
            'subject_name' => (string) $row['subject_name'],
            'academic_year' => $year,
            'semester' => $semester,
            'period_label' => glaz_period_label($year, $semester),
            'source' => 'journal',
            'source_label' => glaz_source_label('journal'),
            'debt_key' => $key,
            'archived_at' => $row['archived_at'] !== null ? (string) $row['archived_at'] : null,
            'cause_detail' => $causeDetail,
            'suggested_commission_ids' => $suggestedCommissionIds,
        ];
    }

    glaz_sort_debts($debts);

    return $debts;
}

/**
 * Лёгкие академические задолженности только по указанным студентам (без разбора составных).
 * Для отчётов куратора / родителей — не тянет весь архив колледжа.
 *
 * @param list<int> $studentIds
 * @return list<array<string, mixed>>
 */
function get_academic_debts_for_students(array $studentIds): array
{
    $studentIds = array_values(array_unique(array_filter(
        array_map('intval', $studentIds),
        static fn (int $id): bool => $id > 0
    )));
    if ($studentIds === []) {
        return [];
    }

    $excluded = get_student_ids_excluded_from_glaz();
    $placeholders = implode(',', array_fill(0, count($studentIds), '?'));
    $stmt = db()->prepare(
        "SELECT g.student_id, g.curriculum_item_id,
                g.group_id AS debt_group_id,
                st.group_id AS current_group_id,
                ap.academic_year, ap.semester, ap.archived_at,
                COALESCE(st.full_name, ags.full_name) AS student_name,
                cur_g.number AS current_group_number,
                agg.group_number AS debt_group_number,
                agsub.subject_name
         FROM archive_gradebook_grades g
         INNER JOIN archive_periods ap
            ON ap.id = g.archive_id AND ap.archive_type = 'gradebook'
         INNER JOIN archive_gradebook_students ags
            ON ags.archive_id = g.archive_id
           AND ags.group_id = g.group_id
           AND ags.student_id = g.student_id
         INNER JOIN archive_gradebook_groups agg
            ON agg.archive_id = g.archive_id AND agg.group_id = g.group_id
         INNER JOIN archive_gradebook_subjects agsub
            ON agsub.archive_id = g.archive_id
           AND agsub.group_id = g.group_id
           AND agsub.curriculum_item_id = g.curriculum_item_id
         LEFT JOIN students st
            ON st.id = g.student_id AND st.removed_at IS NULL
         LEFT JOIN study_groups cur_g
            ON cur_g.id = st.group_id
         WHERE g.grade = 2 AND g.student_id IN ($placeholders)"
    );
    $stmt->execute($studentIds);

    $debts = [];
    foreach ($stmt->fetchAll() as $row) {
        $studentId = (int) $row['student_id'];
        if (isset($excluded[$studentId])) {
            continue;
        }
        $itemId = (int) $row['curriculum_item_id'];
        $year = (string) $row['academic_year'];
        $semester = (string) $row['semester'];
        $archiveName = (string) ($row['student_name'] ?? '');
        $live = glaz_resolve_live_student($studentId, $archiveName);
        $liveStudentId = $live['id'] ?? $studentId;
        if (isset($excluded[$liveStudentId])) {
            continue;
        }
        $display = glaz_resolve_display_group(
            (int) $row['debt_group_id'],
            (string) ($row['debt_group_number'] ?? ''),
            $live['group_id'] ?? null,
            (string) ($live['group_number'] ?? '')
        );
        $debts[] = [
            'student_id' => $studentId,
            'live_student_id' => $liveStudentId,
            'curriculum_item_id' => $itemId,
            'group_id' => $display['group_id'],
            'group_number' => $display['group_number'],
            'debt_group_number' => $display['debt_group_number'],
            'debt_group_differs' => $display['debt_group_differs'],
            'has_current_group' => $display['has_current_group'],
            'student_name' => (string) ($live['full_name'] ?? $archiveName),
            'subject_name' => (string) $row['subject_name'],
            'academic_year' => $year,
            'semester' => $semester,
            'period_label' => glaz_period_label($year, $semester),
            'source' => 'journal',
            'source_label' => glaz_source_label('journal'),
            'debt_key' => glaz_debt_key($studentId, $itemId, $year, $semester, 'journal'),
            'archived_at' => $row['archived_at'] !== null ? (string) $row['archived_at'] : null,
            'cause_detail' => '',
            'suggested_commission_ids' => [],
        ];
    }

    return $debts;
}

/**
 * Объединённые задолженности ГЛАЗ: архив журнала + ручное БРС (если модуль активен).
 *
 * @return list<array<string, mixed>>
 */
function get_all_glaz_debts(): array
{
    $debts = get_all_academic_debts();

    if (is_manual_brs_gradebook_active()) {
        require_once __DIR__ . '/../modules/manual_brs/bootstrap.php';
        require_once __DIR__ . '/../modules/manual_brs/includes/glaz.php';
        foreach (get_all_manual_brs_academic_debts() as $debt) {
            $debts[] = $debt;
        }
        glaz_sort_debts($debts);
    }

    return $debts;
}

/**
 * ГЛАЗ-долги только по списку студентов (лёгкий путь для панели куратора).
 *
 * @param list<int> $studentIds
 * @return list<array<string, mixed>>
 */
function get_glaz_debts_for_students(array $studentIds): array
{
    $debts = get_academic_debts_for_students($studentIds);
    $idSet = array_fill_keys(array_map('intval', $studentIds), true);

    if (is_manual_brs_gradebook_active()) {
        require_once __DIR__ . '/../modules/manual_brs/bootstrap.php';
        require_once __DIR__ . '/../modules/manual_brs/includes/glaz.php';
        foreach (get_all_manual_brs_academic_debts() as $debt) {
            $sid = (int) ($debt['live_student_id'] ?? $debt['student_id'] ?? 0);
            if ($sid > 0 && isset($idSet[$sid])) {
                $debts[] = $debt;
                continue;
            }
            $sid = (int) ($debt['student_id'] ?? 0);
            if ($sid > 0 && isset($idSet[$sid])) {
                $debts[] = $debt;
            }
        }
    }
    glaz_sort_debts($debts);

    return $debts;
}

/**
 * @param string|null $source null — все источники; иначе один контур
 */
function get_glaz_schedules_index(?string $source = null): array
{
    require_once __DIR__ . '/migrations.php';
    ensure_glaz_schema(db());

    if ($source === null) {
        $stmt = db()->query(
            'SELECT id, student_id, curriculum_item_id, academic_year, semester, source,
                    liquidation_date, liquidation_time
             FROM glaz_schedules'
        );
        $rows = $stmt->fetchAll();
    } else {
        $source = normalize_glaz_source($source);
        $stmt = db()->prepare(
            'SELECT id, student_id, curriculum_item_id, academic_year, semester, source,
                    liquidation_date, liquidation_time
             FROM glaz_schedules
             WHERE source = ?'
        );
        $stmt->execute([$source]);
        $rows = $stmt->fetchAll();
    }
    if ($rows === []) {
        return ['schedules' => [], 'commission' => []];
    }

    $scheduleIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
    $placeholders = implode(',', array_fill(0, count($scheduleIds), '?'));
    $commStmt = db()->prepare(
        "SELECT gcm.schedule_id, gcm.teacher_id, gcm.sort_order, u.full_name
         FROM glaz_commission_members gcm
         INNER JOIN users u ON u.id = gcm.teacher_id
         WHERE gcm.schedule_id IN ($placeholders)
         ORDER BY gcm.sort_order ASC, u.full_name ASC"
    );
    $commStmt->execute($scheduleIds);

    $commission = [];
    foreach ($commStmt->fetchAll() as $row) {
        $scheduleId = (int) $row['schedule_id'];
        $commission[$scheduleId][] = [
            'teacher_id' => (int) $row['teacher_id'],
            'full_name' => (string) $row['full_name'],
        ];
    }

    $index = [];
    foreach ($rows as $row) {
        $key = glaz_debt_key(
            (int) $row['student_id'],
            (int) $row['curriculum_item_id'],
            (string) $row['academic_year'],
            (string) $row['semester'],
            (string) ($row['source'] ?? 'journal')
        );
        $scheduleId = (int) $row['id'];
        $members = $commission[$scheduleId] ?? [];
        $index[$key] = [
            'id' => $scheduleId,
            'liquidation_date' => $row['liquidation_date'] !== null ? (string) $row['liquidation_date'] : '',
            'liquidation_time' => $row['liquidation_time'] !== null ? substr((string) $row['liquidation_time'], 0, 5) : '',
            'commission' => $members,
            'commission_ids' => array_map(static fn (array $m): int => (int) $m['teacher_id'], $members),
            'commission_label' => implode(', ', array_map(static fn (array $m): string => (string) $m['full_name'], $members)),
        ];
    }

    return ['schedules' => $index, 'commission' => $commission];
}

function build_glaz_table_groups(array $debts, array $schedules): array
{
    $groups = [];

    foreach ($debts as $debt) {
        $groupNumber = (string) $debt['group_number'];
        $archiveStudentId = (int) $debt['student_id'];
        $studentId = (int) ($debt['live_student_id'] ?? $archiveStudentId);

        if (!isset($groups[$groupNumber])) {
            $groups[$groupNumber] = [
                'group_number' => $groupNumber,
                'students' => [],
                'row_count' => 0,
            ];
        }

        if (!isset($groups[$groupNumber]['students'][$studentId])) {
            $groups[$groupNumber]['students'][$studentId] = [
                'student_id' => $studentId,
                'student_name' => (string) $debt['student_name'],
                'items' => [],
                'has_expired_debt' => false,
            ];
        }

        $schedule = $schedules[$debt['debt_key']] ?? [
            'liquidation_date' => '',
            'liquidation_time' => '',
            'commission' => [],
            'commission_ids' => [],
            'commission_label' => '',
        ];

        $isExpired = glaz_is_debt_expired(
            (string) $debt['academic_year'],
            (string) $debt['semester'],
            $debt['archived_at'] ?? null
        );

        if ($isExpired) {
            $groups[$groupNumber]['students'][$studentId]['has_expired_debt'] = true;
        }

        $groups[$groupNumber]['students'][$studentId]['items'][] = array_merge($debt, [
            'schedule' => $schedule,
            'is_expired' => $isExpired,
        ]);
        $groups[$groupNumber]['row_count']++;
    }

    $result = [];
    foreach ($groups as $group) {
        $students = [];
        foreach ($group['students'] as $student) {
            $student['rowspan'] = count($student['items']);
            $students[] = $student;
        }

        $result[] = [
            'group_number' => $group['group_number'],
            'rowspan' => $group['row_count'],
            'students' => $students,
        ];
    }

    return $result;
}

function glaz_commission_teacher_ids(array $schedule, array $suggestedIds = []): array
{
    $ids = array_values(array_filter(
        array_map('intval', array_slice($schedule['commission_ids'] ?? [], 0, 3)),
        static fn (int $id): bool => $id > 0
    ));
    if ($ids !== []) {
        return $ids;
    }

    // Уже сохранённый график: пустая комиссия — не подставлять предложенных снова
    if (!empty($schedule['id'])) {
        return [0];
    }

    $suggested = array_values(array_unique(array_filter(
        array_map('intval', $suggestedIds),
        static fn (int $id): bool => $id > 0
    )));
    if ($suggested !== []) {
        return array_slice($suggested, 0, 3);
    }

    return [0];
}

function glaz_academic_year_bounds(string $academicYear): ?array
{
    if (!preg_match('/^(\d{4})-(\d{4})$/', $academicYear, $matches)) {
        return null;
    }

    return [(int) $matches[1], (int) $matches[2]];
}

function glaz_estimated_debt_origin_date(string $academicYear, string $semester): ?DateTimeImmutable
{
    $bounds = glaz_academic_year_bounds($academicYear);
    if ($bounds === null) {
        return null;
    }

    [, $year2] = $bounds;

    if ($semester === '1') {
        return new DateTimeImmutable(sprintf('%d-01-31', $year2));
    }

    if ($semester === '2') {
        return new DateTimeImmutable(sprintf('%d-06-30', $year2));
    }

    return null;
}

function glaz_debt_origin_date(string $academicYear, string $semester, ?string $archivedAt = null): ?DateTimeImmutable
{
    if ($archivedAt !== null && trim($archivedAt) !== '') {
        $datePart = substr(trim($archivedAt), 0, 10);
        $parsed = DateTimeImmutable::createFromFormat('Y-m-d', $datePart);
        if ($parsed instanceof DateTimeImmutable) {
            return $parsed;
        }
    }

    return glaz_estimated_debt_origin_date($academicYear, $semester);
}

function glaz_is_debt_expired(string $academicYear, string $semester, ?string $archivedAt = null, ?DateTimeImmutable $now = null): bool
{
    // Срок считаем от конца семестра возникновения долга, не от даты архивации
    // (архив могли сохранить позже — иначе «год» сдвигается).
    unset($archivedAt);
    $origin = glaz_estimated_debt_origin_date($academicYear, $semester);
    if ($origin === null) {
        return false;
    }

    $now = $now ?? new DateTimeImmutable('today');

    return $now >= $origin->modify('+1 year');
}

function glaz_expiry_warning_title(): string
{
    return 'Прошёл календарный год с момента образования задолженности. '
        . 'Задолженность не ликвидирована — требуется рассмотреть вопрос об отчислении.';
}

function format_glaz_schedule_text(array $schedule): string
{
    $parts = [];
    $date = trim((string) ($schedule['liquidation_date'] ?? ''));
    $time = trim((string) ($schedule['liquidation_time'] ?? ''));

    if ($date !== '') {
        $dt = DateTime::createFromFormat('Y-m-d', $date);
        $parts[] = $dt ? $dt->format('d.m.Y') : $date;
    }

    if ($time !== '') {
        $parts[] = $time;
    }

    $line = implode(' ', $parts);
    $commission = trim((string) ($schedule['commission_label'] ?? ''));

    if ($commission !== '') {
        if ($line !== '') {
            return $line . "\n" . $commission;
        }

        return $commission;
    }

    return $line;
}

const GLAZ_NOTIFICATION_TITLE = 'ГЛАЗ — график ликвидации задолженности';

function notification_is_glaz(array $notification): bool
{
    return (string) ($notification['title'] ?? '') === GLAZ_NOTIFICATION_TITLE;
}

function notification_glaz_view_path(): string
{
    if (can_use_teacher_panel() || can_use_curator_panel()) {
        return 'teacher/glaz.php';
    }

    return 'deputy/glaz.php';
}

function get_glaz_view_highlights(?int $userId = null): array
{
    $userId = $userId ?? (int) (current_user()['id'] ?? 0);
    $groupNumbers = [];
    $teacherId = null;

    if ($userId > 0 && can_use_teacher_panel()) {
        $teacherId = $userId;
    }

    if ($userId > 0) {
        foreach (get_groups_for_curator($userId) as $curatorGroup) {
            $groupNumbers[] = (string) $curatorGroup['number'];
        }
    }

    return [
        'teacher_id' => $teacherId,
        'group_numbers' => $groupNumbers,
    ];
}

function render_glaz_highlighted_person_name(string $fullName): string
{
    $parts = split_person_full_name($fullName);
    $lastName = $parts['last_name'];

    if ($lastName === '') {
        return '<span class="glaz-highlight-name">' . e($fullName) . '</span>';
    }

    $rest = trim($parts['first_name'] . ' ' . $parts['middle_name']);
    if ($rest === '') {
        return '<span class="glaz-highlight-name">' . e($lastName) . '</span>';
    }

    return e($rest) . ' <span class="glaz-highlight-name">' . e($lastName) . '</span>';
}

function render_glaz_commission_html(array $commission, ?int $highlightTeacherId = null): string
{
    if ($commission === []) {
        return '';
    }

    $items = [];
    foreach ($commission as $member) {
        $memberId = (int) ($member['teacher_id'] ?? 0);
        $fullName = (string) ($member['full_name'] ?? '');

        if ($highlightTeacherId !== null && $memberId === $highlightTeacherId) {
            $items[] = render_glaz_highlighted_person_name($fullName);
        } else {
            $items[] = e($fullName);
        }
    }

    return implode(', ', $items);
}

function format_glaz_schedule_display_html(array $schedule, ?int $highlightTeacherId = null): string
{
    $parts = [];
    $date = trim((string) ($schedule['liquidation_date'] ?? ''));
    $time = trim((string) ($schedule['liquidation_time'] ?? ''));

    if ($date !== '') {
        $dt = DateTime::createFromFormat('Y-m-d', $date);
        $parts[] = e($dt ? $dt->format('d.m.Y') : $date);
    }

    if ($time !== '') {
        $parts[] = e($time);
    }

    $html = implode(' ', $parts);
    $commissionHtml = render_glaz_commission_html($schedule['commission'] ?? [], $highlightTeacherId);

    if ($commissionHtml !== '') {
        $html = $html !== '' ? $html . '<br>' . $commissionHtml : $commissionHtml;
    }

    return $html;
}

function send_glaz_to_teachers(?string $source = null): array
{
    if (!can_use_deputy_panel()) {
        return ['success' => false, 'error' => 'Недостаточно прав.'];
    }

    require_once __DIR__ . '/notifications.php';
    require_once __DIR__ . '/teachers.php';

    $teachers = get_all_teachers();
    $recipients = array_filter(
        $teachers,
        static fn (array $teacher): bool => !empty($teacher['is_active'])
    );

    if ($recipients === []) {
        return ['success' => false, 'error' => 'Нет активных преподавателей для рассылки.'];
    }

    if ($source === null) {
        $body = 'Завуч направил график ликвидации академической задолженности (ГЛАЗ) для ознакомления.';
    } else {
        $source = normalize_glaz_source($source);
        $body = $source === 'manual_brs'
            ? 'Завуч направил график ГЛАЗ (Ручное БРС) для ознакомления.'
            : 'Завуч направил график ликвидации академической задолженности для ознакомления.';
    }
    $sent = 0;

    foreach ($recipients as $teacher) {
        $result = send_personal_notification(
            (int) $teacher['id'],
            GLAZ_NOTIFICATION_TITLE,
            $body
        );
        if (!empty($result['success'])) {
            $sent++;
        }
    }

    if ($sent === 0) {
        return ['success' => false, 'error' => 'Не удалось отправить оповещения.'];
    }

    return ['success' => true, 'sent' => $sent];
}

function save_glaz_schedule(
    int $studentId,
    int $curriculumItemId,
    string $academicYear,
    string $semester,
    string $liquidationDate,
    string $liquidationTime,
    array $teacherIds,
    string $source = 'journal'
): array {
    if (!can_use_deputy_panel()) {
        return ['success' => false, 'error' => 'Недостаточно прав.'];
    }

    require_once __DIR__ . '/migrations.php';
    ensure_glaz_schema(db());

    $source = normalize_glaz_source($source);
    $academicYear = normalize_academic_year($academicYear) ?? '';
    $semester = normalize_gradebook_semester($semester);
    if ($academicYear === '') {
        return ['success' => false, 'error' => 'Некорректный учебный год.'];
    }

    if (get_student_by_id($studentId) === null) {
        return ['success' => false, 'error' => 'Студент не найден.'];
    }

    $liquidationDate = trim($liquidationDate);
    $liquidationTime = trim($liquidationTime);

    if ($liquidationDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $liquidationDate)) {
        return ['success' => false, 'error' => 'Некорректная дата ликвидации.'];
    }

    if ($liquidationTime !== '' && !preg_match('/^\d{2}:\d{2}$/', $liquidationTime)) {
        return ['success' => false, 'error' => 'Некорректное время ликвидации.'];
    }

    $teacherIds = array_values(array_unique(array_filter(array_map('intval', $teacherIds), static fn (int $id): bool => $id > 0)));
    if (count($teacherIds) > 3) {
        return ['success' => false, 'error' => 'В комиссии может быть от 1 до 3 преподавателей.'];
    }
    foreach ($teacherIds as $teacherId) {
        require_once __DIR__ . '/teachers.php';
        if (get_teacher_by_id($teacherId) === null) {
            return ['success' => false, 'error' => 'Преподаватель не найден.'];
        }
    }

    $pdo = db();
    $pdo->beginTransaction();

    try {
        $stmt = $pdo->prepare(
            'SELECT id FROM glaz_schedules
             WHERE student_id = ? AND curriculum_item_id = ? AND academic_year = ? AND semester = ?
               AND source = ?
             LIMIT 1'
        );
        $stmt->execute([$studentId, $curriculumItemId, $academicYear, $semester, $source]);
        $existing = $stmt->fetch();

        $dateValue = $liquidationDate !== '' ? $liquidationDate : null;
        $timeValue = $liquidationTime !== '' ? $liquidationTime . ':00' : null;
        $user = current_user();
        $updatedBy = $user ? (int) $user['id'] : null;

        if ($dateValue === null && $timeValue === null && $teacherIds === []) {
            if ($existing) {
                $del = $pdo->prepare('DELETE FROM glaz_schedules WHERE id = ?');
                $del->execute([(int) $existing['id']]);
            }
            $pdo->commit();

            return [
                'success' => true,
                'schedule' => [
                    'liquidation_date' => '',
                    'liquidation_time' => '',
                    'commission_label' => '',
                    'display_text' => '',
                ],
            ];
        }

        if ($existing) {
            $scheduleId = (int) $existing['id'];
            $upd = $pdo->prepare(
                'UPDATE glaz_schedules
                 SET liquidation_date = ?, liquidation_time = ?, updated_by = ?
                 WHERE id = ?'
            );
            $upd->execute([$dateValue, $timeValue, $updatedBy, $scheduleId]);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO glaz_schedules
                 (student_id, curriculum_item_id, academic_year, semester, source,
                  liquidation_date, liquidation_time, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $studentId,
                $curriculumItemId,
                $academicYear,
                $semester,
                $source,
                $dateValue,
                $timeValue,
                $updatedBy,
            ]);
            $scheduleId = (int) $pdo->lastInsertId();
        }

        $pdo->prepare('DELETE FROM glaz_commission_members WHERE schedule_id = ?')->execute([$scheduleId]);

        if ($teacherIds !== []) {
            $insMember = $pdo->prepare(
                'INSERT INTO glaz_commission_members (schedule_id, teacher_id, sort_order) VALUES (?, ?, ?)'
            );
            foreach ($teacherIds as $index => $teacherId) {
                $insMember->execute([$scheduleId, $teacherId, $index + 1]);
            }
        }

        $pdo->commit();

        require_once __DIR__ . '/teachers.php';
        $names = [];
        foreach ($teacherIds as $teacherId) {
            $teacher = get_teacher_by_id($teacherId);
            if ($teacher) {
                $names[] = (string) $teacher['full_name'];
            }
        }

        $schedule = [
            'liquidation_date' => $liquidationDate,
            'liquidation_time' => $liquidationTime,
            'commission_label' => implode(', ', $names),
        ];

        return [
            'success' => true,
            'schedule' => $schedule + ['display_text' => format_glaz_schedule_text($schedule)],
        ];
    } catch (Throwable $e) {
        $pdo->rollBack();

        return ['success' => false, 'error' => 'Не удалось сохранить данные ликвидации.'];
    }
}
