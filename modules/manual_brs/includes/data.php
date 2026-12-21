<?php

declare(strict_types=1);

function manual_brs_get_or_create_sheet(
    string $academicYear,
    int $period,
    int $groupId,
    int $curriculumItemId
): array {
    $period = manual_brs_normalize_period($period);
    $stmt = db()->prepare(
        'SELECT * FROM manual_brs_sheets
         WHERE academic_year = ? AND period = ? AND curriculum_item_id = ?
         LIMIT 1'
    );
    $stmt->execute([$academicYear, $period, $curriculumItemId]);
    $row = $stmt->fetch();
    if ($row) {
        return $row;
    }

    $ins = db()->prepare(
        'INSERT INTO manual_brs_sheets
         (academic_year, period, group_id, curriculum_item_id, lessons_total, updated_by)
         VALUES (?, ?, ?, ?, 0, ?)'
    );
    $ins->execute([
        $academicYear,
        $period,
        $groupId,
        $curriculumItemId,
        (int) (current_user()['id'] ?? 0) ?: null,
    ]);

    $stmt->execute([$academicYear, $period, $curriculumItemId]);
    $row = $stmt->fetch();

    return $row ?: [
        'id' => (int) db()->lastInsertId(),
        'academic_year' => $academicYear,
        'period' => $period,
        'group_id' => $groupId,
        'curriculum_item_id' => $curriculumItemId,
        'lessons_total' => 0,
    ];
}

function manual_brs_update_lessons_total(int $sheetId, int $lessonsTotal): array
{
    $lessonsTotal = max(0, min(200, $lessonsTotal));
    $stmt = db()->prepare(
        'UPDATE manual_brs_sheets
         SET lessons_total = ?, updated_by = ?
         WHERE id = ?'
    );
    $stmt->execute([
        $lessonsTotal,
        (int) (current_user()['id'] ?? 0) ?: null,
        $sheetId,
    ]);

    $entries = manual_brs_get_entries_map($sheetId);
    foreach ($entries as $entry) {
        $stages = manual_brs_entry_stages($entry);
        $stage1Has = manual_brs_stage_has_data($stages[1]);
        $stage2Has = manual_brs_stage_has_data($stages[2]);
        // Чистая быстрая КН без формы — баллы от числа занятий не зависят.
        if (!$stage1Has && !$stage2Has) {
            continue;
        }

        manual_brs_save_entry(
            $sheetId,
            (int) $entry['student_id'],
            [
                'stage1_current_marks' => $stages[1]['current_input'],
                'stage1_control_marks' => $stages[1]['control_input'],
                'stage1_absent_count' => $stages[1]['absent_count'],
                'stage1_late_count' => $stages[1]['late_count'],
                'stage1_activity_count' => $stages[1]['activity_count'],
                'stage2_current_marks' => $stages[2]['current_input'],
                'stage2_control_marks' => $stages[2]['control_input'],
                'stage2_absent_count' => $stages[2]['absent_count'],
                'stage2_late_count' => $stages[2]['late_count'],
                'stage2_activity_count' => $stages[2]['activity_count'],
                'semester_marks' => (string) ($entry['semester_marks'] ?? ''),
            ],
            $lessonsTotal
        );
    }

    return ['success' => true, 'lessons_total' => $lessonsTotal];
}

/**
 * Данные двух этапов из записи (с миграцией старых полей в этап 1).
 *
 * @return array{1: array, 2: array}
 */
function manual_brs_entry_stages(?array $entry): array
{
    $empty = static function (): array {
        return [
            'current_input' => '',
            'control_input' => '',
            'absent_count' => 0,
            'late_count' => 0,
            'activity_count' => 0,
        ];
    };

    if ($entry === null) {
        return [1 => $empty(), 2 => $empty()];
    }

    $hasStageCols = array_key_exists('stage1_current_marks', $entry)
        || array_key_exists('stage2_current_marks', $entry);
    $stage1Empty = trim((string) ($entry['stage1_current_marks'] ?? '')) === ''
        && trim((string) ($entry['stage1_control_marks'] ?? '')) === ''
        && (int) ($entry['stage1_absent_count'] ?? 0) === 0
        && (int) ($entry['stage1_late_count'] ?? 0) === 0
        && (int) ($entry['stage1_activity_count'] ?? 0) === 0;
    $stage2Empty = trim((string) ($entry['stage2_current_marks'] ?? '')) === ''
        && trim((string) ($entry['stage2_control_marks'] ?? '')) === ''
        && (int) ($entry['stage2_absent_count'] ?? 0) === 0
        && (int) ($entry['stage2_late_count'] ?? 0) === 0
        && (int) ($entry['stage2_activity_count'] ?? 0) === 0;

    if (!$hasStageCols || ($stage1Empty && $stage2Empty)) {
        return [
            1 => [
                'current_input' => manual_brs_marks_to_input(
                    manual_brs_parse_marks((string) ($entry['current_marks'] ?? ''))
                ),
                'control_input' => manual_brs_marks_to_input(
                    manual_brs_parse_marks((string) ($entry['control_marks'] ?? ''))
                ),
                'absent_count' => (int) ($entry['absent_count'] ?? 0),
                'late_count' => (int) ($entry['late_count'] ?? 0),
                'activity_count' => (int) ($entry['activity_count'] ?? 0),
            ],
            2 => $empty(),
        ];
    }

    return [
        1 => [
            'current_input' => manual_brs_marks_to_input(
                manual_brs_parse_marks((string) ($entry['stage1_current_marks'] ?? ''))
            ),
            'control_input' => manual_brs_marks_to_input(
                manual_brs_parse_marks((string) ($entry['stage1_control_marks'] ?? ''))
            ),
            'absent_count' => (int) ($entry['stage1_absent_count'] ?? 0),
            'late_count' => (int) ($entry['stage1_late_count'] ?? 0),
            'activity_count' => (int) ($entry['stage1_activity_count'] ?? 0),
        ],
        2 => [
            'current_input' => manual_brs_marks_to_input(
                manual_brs_parse_marks((string) ($entry['stage2_current_marks'] ?? ''))
            ),
            'control_input' => manual_brs_marks_to_input(
                manual_brs_parse_marks((string) ($entry['stage2_control_marks'] ?? ''))
            ),
            'absent_count' => (int) ($entry['stage2_absent_count'] ?? 0),
            'late_count' => (int) ($entry['stage2_late_count'] ?? 0),
            'activity_count' => (int) ($entry['stage2_activity_count'] ?? 0),
        ],
    ];
}

/**
 * @return array{current_marks: string, control_marks: string, absent_count: int, late_count: int, activity_count: int, stages: array}
 */
function manual_brs_merge_stages_input(array $input, int $lessonsTotal = 0): array
{
    $stage1Current = manual_brs_parse_marks((string) ($input['stage1_current_marks'] ?? $input['current_marks'] ?? ''));
    $stage1Control = manual_brs_parse_marks((string) ($input['stage1_control_marks'] ?? $input['control_marks'] ?? ''));
    $stage2Current = manual_brs_parse_marks((string) ($input['stage2_current_marks'] ?? ''));
    $stage2Control = manual_brs_parse_marks((string) ($input['stage2_control_marks'] ?? ''));

    $hasStagePost = array_key_exists('stage1_current_marks', $input)
        || array_key_exists('stage2_current_marks', $input);

    $cap = static function (int $value) use ($lessonsTotal): int {
        $value = max(0, $value);
        if ($lessonsTotal > 0) {
            return min($value, $lessonsTotal);
        }

        return 0;
    };

    if ($hasStagePost) {
        $stage1Absent = $cap((int) ($input['stage1_absent_count'] ?? 0));
        $stage1Late = $cap((int) ($input['stage1_late_count'] ?? 0));
        $stage1Activity = $cap((int) ($input['stage1_activity_count'] ?? 0));
        $stage2Absent = $cap((int) ($input['stage2_absent_count'] ?? 0));
        $stage2Late = $cap((int) ($input['stage2_late_count'] ?? 0));
        $stage2Activity = $cap((int) ($input['stage2_activity_count'] ?? 0));
    } else {
        $stage1Absent = $cap((int) ($input['absent_count'] ?? 0));
        $stage1Late = $cap((int) ($input['late_count'] ?? 0));
        $stage1Activity = $cap((int) ($input['activity_count'] ?? 0));
        $stage2Absent = 0;
        $stage2Late = 0;
        $stage2Activity = 0;
    }

    $mergedCurrent = array_merge($stage1Current, $stage2Current);
    $mergedControl = array_merge($stage1Control, $stage2Control);

    return [
        'current_marks' => manual_brs_marks_to_input($mergedCurrent),
        'control_marks' => manual_brs_marks_to_input($mergedControl),
        'absent_count' => $stage1Absent + $stage2Absent,
        'late_count' => $stage1Late + $stage2Late,
        'activity_count' => $stage1Activity + $stage2Activity,
        'stages' => [
            1 => [
                'current_marks' => $stage1Current,
                'control_marks' => $stage1Control,
                'current_input' => manual_brs_marks_to_input($stage1Current),
                'control_input' => manual_brs_marks_to_input($stage1Control),
                'absent_count' => $stage1Absent,
                'late_count' => $stage1Late,
                'activity_count' => $stage1Activity,
            ],
            2 => [
                'current_marks' => $stage2Current,
                'control_marks' => $stage2Control,
                'current_input' => manual_brs_marks_to_input($stage2Current),
                'control_input' => manual_brs_marks_to_input($stage2Control),
                'absent_count' => $stage2Absent,
                'late_count' => $stage2Late,
                'activity_count' => $stage2Activity,
            ],
        ],
    ];
}

function manual_brs_get_entries_map(int $sheetId): array
{
    $stmt = db()->prepare(
        'SELECT * FROM manual_brs_entries WHERE sheet_id = ?'
    );
    $stmt->execute([$sheetId]);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int) $row['student_id']] = $row;
    }

    return $map;
}

function manual_brs_get_entry(int $sheetId, int $studentId): ?array
{
    $stmt = db()->prepare(
        'SELECT * FROM manual_brs_entries WHERE sheet_id = ? AND student_id = ? LIMIT 1'
    );
    $stmt->execute([$sheetId, $studentId]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function manual_brs_save_entry(
    int $sheetId,
    int $studentId,
    array $input,
    int $lessonsTotal
): array {
    $student = get_student_by_id($studentId);
    if ($student === null) {
        return ['success' => false, 'error' => 'Студент не найден.'];
    }

    $sheetStmt = db()->prepare('SELECT * FROM manual_brs_sheets WHERE id = ? LIMIT 1');
    $sheetStmt->execute([$sheetId]);
    $sheet = $sheetStmt->fetch();
    if (!$sheet) {
        return ['success' => false, 'error' => 'Ведомость периода не найдена.'];
    }
    if ((int) $student['group_id'] !== (int) $sheet['group_id']) {
        return ['success' => false, 'error' => 'Студент не из этой группы.'];
    }

    require_once __DIR__ . '/../../../includes/curriculum_composites.php';
    require_once __DIR__ . '/periods.php';
    $sheetSemester = manual_brs_semester_from_period((int) ($sheet['period'] ?? 1));
    if (curriculum_item_has_children((int) $sheet['curriculum_item_id'], $sheetSemester)) {
        return [
            'success' => false,
            'error' => 'У составной дисциплины баллы БРС вносятся в разделы; здесь только ПА.',
        ];
    }

    $merged = manual_brs_merge_stages_input($input, $lessonsTotal);
    $stages = $merged['stages'];
    $stage1Has = manual_brs_stage_has_data([
        'current_input' => $stages[1]['current_input'],
        'control_input' => $stages[1]['control_input'],
        'absent_count' => $stages[1]['absent_count'],
        'late_count' => $stages[1]['late_count'],
        'activity_count' => $stages[1]['activity_count'],
    ]);

    $existing = manual_brs_get_entry($sheetId, $studentId);
    $preserveQuick = null;
    if (!$stage1Has && $existing !== null
        && isset($existing['stage1_quick_grade'])
        && $existing['stage1_quick_grade'] !== null
        && $existing['stage1_quick_grade'] !== ''
    ) {
        $preserveQuick = (int) $existing['stage1_quick_grade'];
        if ($preserveQuick < 2 || $preserveQuick > 5) {
            $preserveQuick = null;
        }
    }

    $calc = manual_brs_combine_semester_halves($stages, $lessonsTotal, $preserveQuick);

    if (array_key_exists('semester_marks', $input)) {
        $semesterMarks = manual_brs_marks_to_input(
            manual_brs_parse_marks((string) $input['semester_marks'])
        );
    } else {
        $semesterMarks = $existing !== null
            ? manual_brs_marks_to_input(manual_brs_parse_marks((string) ($existing['semester_marks'] ?? '')))
            : '';
    }

    $currentStorage = manual_brs_marks_to_storage($calc['current_marks']);
    $controlStorage = manual_brs_marks_to_storage($calc['control_marks']);
    $s1Current = manual_brs_marks_to_storage($stages[1]['current_marks']);
    $s1Control = manual_brs_marks_to_storage($stages[1]['control_marks']);
    $s2Current = manual_brs_marks_to_storage($stages[2]['current_marks']);
    $s2Control = manual_brs_marks_to_storage($stages[2]['control_marks']);

    if ($existing) {
        $stmt = db()->prepare(
            'UPDATE manual_brs_entries
             SET current_marks = ?, control_marks = ?,
                 stage1_current_marks = ?, stage1_control_marks = ?,
                 stage1_absent_count = ?, stage1_late_count = ?, stage1_activity_count = ?,
                 stage2_current_marks = ?, stage2_control_marks = ?,
                 stage2_absent_count = ?, stage2_late_count = ?, stage2_activity_count = ?,
                 absent_count = ?, late_count = ?, activity_count = ?,
                 current_avg = ?, control_avg = ?, points = ?, grade = ?,
                 stage1_quick_grade = ?, semester_marks = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $currentStorage,
            $controlStorage,
            $s1Current,
            $s1Control,
            $stages[1]['absent_count'],
            $stages[1]['late_count'],
            $stages[1]['activity_count'],
            $s2Current,
            $s2Control,
            $stages[2]['absent_count'],
            $stages[2]['late_count'],
            $stages[2]['activity_count'],
            $calc['absent_count'],
            $calc['late_count'],
            $calc['activity_count'],
            $calc['current_avg'],
            $calc['control_avg'],
            $calc['points'],
            $calc['grade'],
            $preserveQuick,
            $semesterMarks,
            (int) $existing['id'],
        ]);
    } else {
        $stmt = db()->prepare(
            'INSERT INTO manual_brs_entries
             (sheet_id, student_id, current_marks, control_marks,
              stage1_current_marks, stage1_control_marks,
              stage1_absent_count, stage1_late_count, stage1_activity_count,
              stage2_current_marks, stage2_control_marks,
              stage2_absent_count, stage2_late_count, stage2_activity_count,
              absent_count, late_count, activity_count,
              current_avg, control_avg, points, grade, stage1_quick_grade, semester_marks)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $sheetId,
            $studentId,
            $currentStorage,
            $controlStorage,
            $s1Current,
            $s1Control,
            $stages[1]['absent_count'],
            $stages[1]['late_count'],
            $stages[1]['activity_count'],
            $s2Current,
            $s2Control,
            $stages[2]['absent_count'],
            $stages[2]['late_count'],
            $stages[2]['activity_count'],
            $calc['absent_count'],
            $calc['late_count'],
            $calc['activity_count'],
            $calc['current_avg'],
            $calc['control_avg'],
            $calc['points'],
            $calc['grade'],
            $preserveQuick,
            $semesterMarks,
        ]);
    }

    $savedEntry = manual_brs_get_entry($sheetId, $studentId);
    require_once __DIR__ . '/../../../includes/activity_log.php';
    activity_log_manual_brs_entry(
        $sheet,
        $student,
        $existing,
        $calc,
        $savedEntry ? (int) $savedEntry['id'] : null
    );

    return [
        'success' => true,
        'calc' => $calc,
        'stages' => $stages,
        'stage1_quick_grade' => $preserveQuick,
        'entry' => $savedEntry,
    ];
}

/** Пересчёт баллов записи по актуальной формуле БРС из настроек. */
function manual_brs_calc_from_entry(array $entry, int $lessonsTotal, ?array $brs = null): array
{
    $brs = $brs ?? manual_brs_weights();
    $stages = manual_brs_entry_stages($entry);

    $quick = isset($entry['stage1_quick_grade']) && $entry['stage1_quick_grade'] !== null && $entry['stage1_quick_grade'] !== ''
        ? (int) $entry['stage1_quick_grade']
        : null;
    if ($quick !== null && ($quick < 2 || $quick > 5)) {
        $quick = null;
    }

    return manual_brs_combine_semester_halves($stages, $lessonsTotal, $quick, $brs);
}

/**
 * TEMPORARY: быстрая оценка за 1 период (КН) без модалки.
 * Баллы = среднее диапазона шкалы. Удалить при откате.
 */
function manual_brs_save_stage1_quick_grade(
    int $sheetId,
    int $studentId,
    $grade
): array {
    $student = get_student_by_id($studentId);
    if ($student === null) {
        return ['success' => false, 'error' => 'Студент не найден.'];
    }

    $sheetStmt = db()->prepare('SELECT * FROM manual_brs_sheets WHERE id = ? LIMIT 1');
    $sheetStmt->execute([$sheetId]);
    $sheet = $sheetStmt->fetch();
    if (!$sheet) {
        return ['success' => false, 'error' => 'Ведомость периода не найдена.'];
    }
    if ((int) $student['group_id'] !== (int) $sheet['group_id']) {
        return ['success' => false, 'error' => 'Студент не из этой группы.'];
    }

    require_once __DIR__ . '/../../../includes/curriculum_composites.php';
    require_once __DIR__ . '/periods.php';
    $sheetSemester = manual_brs_semester_from_period((int) ($sheet['period'] ?? 1));
    if (curriculum_item_has_children((int) $sheet['curriculum_item_id'], $sheetSemester)) {
        return [
            'success' => false,
            'error' => 'У составной дисциплины баллы БРС вносятся в разделы.',
        ];
    }

    $existing = manual_brs_get_entry($sheetId, $studentId);
    $oldQuick = null;
    if ($existing !== null
        && isset($existing['stage1_quick_grade'])
        && $existing['stage1_quick_grade'] !== null
        && $existing['stage1_quick_grade'] !== ''
    ) {
        $oldQuick = (int) $existing['stage1_quick_grade'];
        if ($oldQuick < 2 || $oldQuick > 5) {
            $oldQuick = null;
        }
    }

    require_once __DIR__ . '/../../../includes/activity_log.php';

    if ($grade === null || $grade === '') {
        if ($existing) {
            $stages = manual_brs_entry_stages($existing);
            $hasOtherData = manual_brs_parse_marks((string) ($existing['semester_marks'] ?? '')) !== [];
            foreach ([1, 2] as $stageNo) {
                $st = $stages[$stageNo];
                if (trim((string) ($st['current_input'] ?? '')) !== ''
                    || trim((string) ($st['control_input'] ?? '')) !== ''
                    || (int) ($st['absent_count'] ?? 0) > 0
                    || (int) ($st['late_count'] ?? 0) > 0
                    || (int) ($st['activity_count'] ?? 0) > 0
                ) {
                    $hasOtherData = true;
                    break;
                }
            }

            if ($hasOtherData) {
                // Есть данные формы — только снимаем быструю оценку и пересчитываем БРС.
                $lessonsTotal = (int) ($sheet['lessons_total'] ?? 0);
                manual_brs_save_entry(
                    $sheetId,
                    $studentId,
                    [
                        'stage1_current_marks' => $stages[1]['current_input'],
                        'stage1_control_marks' => $stages[1]['control_input'],
                        'stage1_absent_count' => $stages[1]['absent_count'],
                        'stage1_late_count' => $stages[1]['late_count'],
                        'stage1_activity_count' => $stages[1]['activity_count'],
                        'stage2_current_marks' => $stages[2]['current_input'],
                        'stage2_control_marks' => $stages[2]['control_input'],
                        'stage2_absent_count' => $stages[2]['absent_count'],
                        'stage2_late_count' => $stages[2]['late_count'],
                        'stage2_activity_count' => $stages[2]['activity_count'],
                    ],
                    $lessonsTotal
                );
                $saved = manual_brs_get_entry($sheetId, $studentId);
                $recalc = manual_brs_calc_from_entry($saved ?? [], $lessonsTotal);
                activity_log_manual_brs_kn_quick(
                    $sheet,
                    $student,
                    $oldQuick,
                    null,
                    $saved ? (int) $saved['id'] : null
                );

                return [
                    'success' => true,
                    'grade' => null,
                    'calc' => [
                        'points' => $recalc['points'] ?? null,
                        'grade' => $recalc['grade'] ?? null,
                        'display' => (string) ($recalc['display'] ?? ''),
                    ],
                ];
            }

            // Только оценка из строки — удаляем запись, иначе пустая ячейка
            // при lessons_total > 0 снова пересчитается в «2».
            $entryId = (int) $existing['id'];
            $stmt = db()->prepare('DELETE FROM manual_brs_entries WHERE id = ?');
            $stmt->execute([$entryId]);
            activity_log_manual_brs_kn_quick($sheet, $student, $oldQuick, null, $entryId);
        }

        return [
            'success' => true,
            'grade' => null,
            'calc' => [
                'points' => null,
                'grade' => null,
                'display' => '',
            ],
        ];
    }

    $grade = (int) $grade;
    if ($grade < 2 || $grade > 5) {
        return ['success' => false, 'error' => 'Оценка КН: 2–5 или пусто.'];
    }

    $emptyMarks = '[]';
    if ($existing) {
        $stmt = db()->prepare(
            'UPDATE manual_brs_entries
             SET stage1_quick_grade = ?
             WHERE id = ?'
        );
        $stmt->execute([$grade, (int) $existing['id']]);
        $entryId = (int) $existing['id'];
    } else {
        $stmt = db()->prepare(
            'INSERT INTO manual_brs_entries
             (sheet_id, student_id, current_marks, control_marks,
              stage1_current_marks, stage1_control_marks,
              stage1_absent_count, stage1_late_count, stage1_activity_count,
              stage2_current_marks, stage2_control_marks,
              stage2_absent_count, stage2_late_count, stage2_activity_count,
              absent_count, late_count, activity_count,
              current_avg, control_avg, points, grade, stage1_quick_grade)
             VALUES (?, ?, ?, ?, ?, ?, 0, 0, 0, ?, ?, 0, 0, 0, 0, 0, 0, NULL, NULL, NULL, NULL, ?)'
        );
        $stmt->execute([
            $sheetId,
            $studentId,
            $emptyMarks,
            $emptyMarks,
            $emptyMarks,
            $emptyMarks,
            $emptyMarks,
            $emptyMarks,
            $grade,
        ]);
        $entryId = (int) db()->lastInsertId();
    }

    $saved = manual_brs_get_entry($sheetId, $studentId);
    $lessonsTotal = (int) ($sheet['lessons_total'] ?? 0);
    $calc = manual_brs_calc_from_entry($saved ?? ['stage1_quick_grade' => $grade], $lessonsTotal);
    $sync = db()->prepare(
        'UPDATE manual_brs_entries
         SET current_avg = ?, control_avg = ?, points = ?, grade = ?
         WHERE id = ?'
    );
    $sync->execute([
        $calc['current_avg'],
        $calc['control_avg'],
        $calc['points'],
        $calc['grade'],
        $entryId,
    ]);

    activity_log_manual_brs_kn_quick($sheet, $student, $oldQuick, $grade, $entryId);

    return [
        'success' => true,
        'grade' => $grade,
        'calc' => $calc,
        'entry' => $saved,
        'stages' => manual_brs_entry_stages($saved),
    ];
}

/**
 * Пакетный пересчёт баллов периода: item_id => student_id => {points, grade, display}.
 *
 * @param list<int> $itemIds
 * @return array<int, array<int, array{points: ?float, grade: ?int, display: string}>>
 */
function manual_brs_load_period_grades_map(string $academicYear, int $period, array $itemIds): array
{
    $period = manual_brs_normalize_period($period);
    $itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
    if ($itemIds === []) {
        return [];
    }

    $brs = manual_brs_weights();
    $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
    $params = array_merge([$academicYear, $period], $itemIds);
    $stmt = db()->prepare(
        "SELECT e.*, s.lessons_total, s.curriculum_item_id
         FROM manual_brs_sheets s
         INNER JOIN manual_brs_entries e ON e.sheet_id = s.id
         WHERE s.academic_year = ? AND s.period = ?
           AND s.curriculum_item_id IN ($placeholders)"
    );
    $stmt->execute($params);

    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $itemId = (int) $row['curriculum_item_id'];
        $studentId = (int) $row['student_id'];
        $calc = manual_brs_calc_from_entry($row, (int) ($row['lessons_total'] ?? 0), $brs);
        $points = $calc['points'] !== null ? (float) $calc['points'] : null;
        $grade = $calc['grade'] !== null ? (int) $calc['grade'] : null;
        $map[$itemId][$studentId] = [
            'points' => $points,
            'grade' => $grade,
            'display' => manual_brs_period_display($points, $grade),
            'semester_marks' => manual_brs_marks_to_input(
                manual_brs_parse_marks((string) ($row['semester_marks'] ?? ''))
            ),
        ];
    }

    return $map;
}

/**
 * Пакет ПА: item_id => student_id => баллы 0–100.
 *
 * @param list<int> $itemIds
 * @return array<int, array<int, float>>
 */
function manual_brs_get_attestations_map_multi(
    string $academicYear,
    string $semester,
    array $itemIds
): array {
    $semester = $semester === '2' ? '2' : '1';
    $itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
    if ($itemIds === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
    $params = array_merge([$academicYear, $semester], $itemIds);
    $hasPoints = (bool) db()->query("SHOW COLUMNS FROM manual_brs_attestations LIKE 'points'")->fetch();
    $select = $hasPoints
        ? 'curriculum_item_id, student_id, points, grade'
        : 'curriculum_item_id, student_id, grade, NULL AS points';
    $stmt = db()->prepare(
        "SELECT {$select}
         FROM manual_brs_attestations
         WHERE academic_year = ? AND semester = ?
           AND curriculum_item_id IN ($placeholders)"
    );
    $stmt->execute($params);

    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $points = manual_brs_attestation_row_points($row);
        if ($points === null) {
            continue;
        }
        $map[(int) $row['curriculum_item_id']][(int) $row['student_id']] = $points;
    }

    return $map;
}

/** @param array<string,mixed> $row */
function manual_brs_attestation_row_points(array $row): ?float
{
    if (array_key_exists('points', $row) && $row['points'] !== null && $row['points'] !== '') {
        return manual_brs_normalize_pa_points($row['points']);
    }
    $grade = $row['grade'] ?? null;
    if ($grade !== null && $grade !== '' && (int) $grade >= 2 && (int) $grade <= 5) {
        return manual_brs_grade_to_mid_points((int) $grade);
    }

    return null;
}

/**
 * Контекст пакетного расчёта итогов группы за семестр.
 *
 * @param list<array{curriculum_item_id?: int}> $subjects
 * @return array{
 *   academic_year: string,
 *   semester: string,
 *   period_id: int,
 *   calc: array<int, array<int, array{points: ?float, grade: ?int, display: string}>>,
 *   pa: array<int, array<int, int>>,
 *   children: array<int, list<array>>
 * }
 */
function manual_brs_build_grade_batch_context(
    string $academicYear,
    string $semester,
    array $subjects
): array {
    require_once __DIR__ . '/../../../includes/curriculum_composites.php';
    require_once __DIR__ . '/../../../includes/curriculum.php';
    $semester = $semester === '2' ? '2' : '1';
    $periodId = manual_brs_period_for_semester($semester);
    $itemIds = [];
    $childrenByParent = [];
    $itemsById = [];

    foreach ($subjects as $subject) {
        $itemId = (int) ($subject['curriculum_item_id'] ?? $subject['id'] ?? 0);
        if ($itemId <= 0) {
            continue;
        }
        $itemIds[] = $itemId;
        // Полная карточка УП (у МДК из списка ведомости иногда нет attestation_form).
        $full = get_curriculum_item_by_id($itemId);
        $itemsById[$itemId] = $full !== null ? array_merge($subject, $full) : $subject;
        $children = get_curriculum_item_children($itemId, $semester);
        $childrenByParent[$itemId] = $children;
        foreach ($children as $child) {
            $childId = (int) $child['id'];
            $itemIds[] = $childId;
            $itemsById[$childId] = $child;
        }
    }

    $itemIds = array_values(array_unique($itemIds));

    return [
        'academic_year' => $academicYear,
        'semester' => $semester,
        'period_id' => $periodId,
        'calc' => manual_brs_load_period_grades_map($academicYear, $periodId, $itemIds),
        'pa' => manual_brs_get_attestations_map_multi($academicYear, $semester, $itemIds),
        'children' => $childrenByParent,
        'items' => $itemsById,
    ];
}

/** Итог семестра из пакетного контекста (без SQL на каждый вызов). */
function manual_brs_resolve_from_batch(int $curriculumItemId, int $studentId, array $ctx): array
{
    require_once __DIR__ . '/../../../includes/curriculum_composites.php';
    require_once __DIR__ . '/../../../includes/curriculum.php';
    $pa = $ctx['pa'][$curriculumItemId][$studentId] ?? null;
    $children = $ctx['children'][$curriculumItemId] ?? [];
    $item = $ctx['items'][$curriculumItemId] ?? null;
    $modeSem = (string) ($ctx['semester'] ?? '1');
    $parentHasPa = curriculum_item_has_attestation($item, $modeSem);
    $parentPa = $parentHasPa ? $pa : null;

    if ($children !== []) {
        $partGrades = [];
        foreach ($children as $child) {
            $childId = (int) $child['id'];
            $points = $ctx['calc'][$childId][$studentId]['points'] ?? null;
            $childPa = curriculum_item_has_attestation($child, $modeSem)
                ? ($ctx['pa'][$childId][$studentId] ?? null)
                : null;
            $childSem = manual_brs_semester_total(
                $points !== null ? (float) $points : null,
                null,
                $childPa
            );
            $childSem = manual_brs_apply_semester_marks(
                $childSem,
                (string) ($ctx['calc'][$childId][$studentId]['semester_marks'] ?? '')
            );
            if ($childSem['grade'] !== null) {
                $partGrades[] = (int) $childSem['grade'];
            }
        }
        $base = aggregate_composite_part_grades($partGrades);
        $grade = manual_brs_resolve_composite_with_pa_points($base, $parentPa);
        $isPass = $item !== null && manual_brs_item_is_pass($curriculumItemId, $item, $modeSem);
        $paFailThreshold = function_exists('brs_pass_threshold') ? brs_pass_threshold() : 60.0;
        $display = $grade !== null
            ? ($isPass && function_exists('pass_fail_label_from_grade')
                ? (string) pass_fail_label_from_grade((float) $grade)
                : (string) $grade)
            : '';

        return [
            'points' => null,
            'grade' => $grade,
            'brs_grade' => $base,
            'pa_grade' => $parentPa !== null
                ? ($parentPa < $paFailThreshold ? 2 : manual_brs_points_to_grade((float) $parentPa))
                : null,
            'pa_points' => $parentPa,
            'display' => $display,
            'is_pass' => $isPass,
            'html' => manual_brs_render_semester_html($grade, null, $isPass),
        ];
    }

    $points = $ctx['calc'][$curriculumItemId][$studentId]['points'] ?? null;
    $isPass = manual_brs_item_is_pass($curriculumItemId, $item, $modeSem);

    $sem = manual_brs_semester_total(
        $points !== null ? (float) $points : null,
        null,
        $parentPa,
        null,
        $isPass
    );

    return manual_brs_apply_semester_marks(
        $sem,
        (string) ($ctx['calc'][$curriculumItemId][$studentId]['semester_marks'] ?? ''),
        $isPass
    );
}

function manual_brs_points_for_periods(
    string $academicYear,
    int $curriculumItemId,
    int $studentId,
    array $periods
): array {
    $result = [];
    foreach ($periods as $period) {
        $period = (int) $period;
        $map = manual_brs_load_period_grades_map($academicYear, $period, [$curriculumItemId]);
        $result[$period] = $map[$curriculumItemId][$studentId] ?? [
            'points' => null,
            'grade' => null,
            'display' => '',
            'semester_marks' => '',
        ];
    }

    return $result;
}

/** Баллы ПА 0–100 или null. */
function manual_brs_get_attestation(
    string $academicYear,
    string $semester,
    int $curriculumItemId,
    int $studentId
): ?float {
    $semester = $semester === '2' ? '2' : '1';
    $hasPoints = (bool) db()->query("SHOW COLUMNS FROM manual_brs_attestations LIKE 'points'")->fetch();
    $select = $hasPoints ? 'points, grade' : 'grade, NULL AS points';
    $stmt = db()->prepare(
        "SELECT {$select} FROM manual_brs_attestations
         WHERE academic_year = ? AND semester = ?
           AND curriculum_item_id = ? AND student_id = ?
         LIMIT 1"
    );
    $stmt->execute([$academicYear, $semester, $curriculumItemId, $studentId]);
    $row = $stmt->fetch();
    if ($row === false) {
        return null;
    }

    return manual_brs_attestation_row_points($row);
}

/**
 * @return array<int, float> student_id => points
 */
function manual_brs_get_attestations_map(
    string $academicYear,
    string $semester,
    int $curriculumItemId
): array {
    $semester = $semester === '2' ? '2' : '1';
    $hasPoints = (bool) db()->query("SHOW COLUMNS FROM manual_brs_attestations LIKE 'points'")->fetch();
    $select = $hasPoints ? 'student_id, points, grade' : 'student_id, grade, NULL AS points';
    $stmt = db()->prepare(
        "SELECT {$select} FROM manual_brs_attestations
         WHERE academic_year = ? AND semester = ? AND curriculum_item_id = ?"
    );
    $stmt->execute([$academicYear, $semester, $curriculumItemId]);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $points = manual_brs_attestation_row_points($row);
        if ($points !== null) {
            $map[(int) $row['student_id']] = $points;
        }
    }

    return $map;
}

/**
 * Сохранить ПА в баллах 0–100 (пусто — удалить).
 *
 * @return array{success:bool,error?:string,points:?float,grade:?int}
 */
function manual_brs_save_attestation(
    string $academicYear,
    string $semester,
    int $curriculumItemId,
    int $studentId,
    $points
): array {
    $semester = $semester === '2' ? '2' : '1';
    $student = get_student_by_id($studentId);
    if ($student === null) {
        return ['success' => false, 'error' => 'Студент не найден.'];
    }

    require_once __DIR__ . '/../../../includes/curriculum_composites.php';
    $item = get_curriculum_item_by_id($curriculumItemId);
    $isChildPart = $item !== null && (int) ($item['parent_item_id'] ?? 0) > 0;
    $oldPoints = manual_brs_get_attestation($academicYear, $semester, $curriculumItemId, $studentId);

    if ($points === null || $points === '') {
        require_once __DIR__ . '/../../../includes/curriculum.php';
        // Раздел без ПА: очистку игнорируем (legacy). С ПА — удаляем запись.
        if ($isChildPart && ($item === null || !curriculum_item_has_attestation($item))) {
            return ['success' => true, 'points' => null, 'grade' => null];
        }
        $stmt = db()->prepare(
            'DELETE FROM manual_brs_attestations
             WHERE academic_year = ? AND semester = ?
               AND curriculum_item_id = ? AND student_id = ?'
        );
        $stmt->execute([$academicYear, $semester, $curriculumItemId, $studentId]);

        require_once __DIR__ . '/../../../includes/activity_log.php';
        activity_log_manual_brs_pa(
            $academicYear,
            $semester,
            $curriculumItemId,
            $student,
            $oldPoints,
            null
        );

        return ['success' => true, 'points' => null, 'grade' => null];
    }

    require_once __DIR__ . '/../../../includes/curriculum.php';
    if ($item !== null && !curriculum_item_has_attestation($item)) {
        return [
            'success' => false,
            'error' => $isChildPart
                ? 'У этого раздела ПА не предусмотрена (задайте форму ПА в учебном плане).'
                : 'У этой дисциплины ПА не предусмотрена.',
        ];
    }

    $points = manual_brs_normalize_pa_points($points);
    if ($points === null) {
        return ['success' => false, 'error' => 'ПА: баллы от 0 до 100 или пусто.'];
    }

    $brsWeights = manual_brs_weights();
    $paFailThreshold = function_exists('brs_pass_threshold')
        ? brs_pass_threshold($brsWeights)
        : (float) ($brsWeights['scale_3'] ?? 60.0);
    $gradeFromPoints = $points < $paFailThreshold
        ? 2
        : manual_brs_points_to_grade($points, $brsWeights);
    $hasPoints = (bool) db()->query("SHOW COLUMNS FROM manual_brs_attestations LIKE 'points'")->fetch();
    if ($hasPoints) {
        $stmt = db()->prepare(
            'INSERT INTO manual_brs_attestations
             (academic_year, semester, curriculum_item_id, student_id, grade, points)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE grade = VALUES(grade), points = VALUES(points)'
        );
        $stmt->execute([$academicYear, $semester, $curriculumItemId, $studentId, $gradeFromPoints, $points]);
    } else {
        $stmt = db()->prepare(
            'INSERT INTO manual_brs_attestations
             (academic_year, semester, curriculum_item_id, student_id, grade)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE grade = VALUES(grade)'
        );
        $stmt->execute([$academicYear, $semester, $curriculumItemId, $studentId, $gradeFromPoints]);
    }

    require_once __DIR__ . '/../../../includes/activity_log.php';
    activity_log_manual_brs_pa(
        $academicYear,
        $semester,
        $curriculumItemId,
        $student,
        $oldPoints,
        $points
    );

    return ['success' => true, 'points' => $points, 'grade' => $gradeFromPoints];
}

/**
 * ПА родителя выключена, у раздела(ов) включена — перенести баллы ПА с родителя на разделы.
 * Уже заполненную ПА раздела не перезаписывает. После переноса записи родителя удаляются.
 *
 * @return array{transferred:int,targets:list<int>,deleted_parent:int}
 */
function manual_brs_transfer_parent_pa_to_parts(int $parentItemId): array
{
    $out = ['transferred' => 0, 'targets' => [], 'deleted_parent' => 0];
    if ($parentItemId <= 0) {
        return $out;
    }

    require_once __DIR__ . '/../../../includes/curriculum.php';
    require_once __DIR__ . '/../../../includes/curriculum_composites.php';

    $parent = get_curriculum_item_by_id($parentItemId);
    if ($parent === null || curriculum_item_has_attestation($parent)) {
        return $out;
    }

    $targets = [];
    foreach (get_curriculum_item_children($parentItemId, null) as $child) {
        if (curriculum_item_has_attestation($child)) {
            $targets[] = (int) $child['id'];
        }
    }
    if ($targets === []) {
        return $out;
    }

    if (!db()->query("SHOW TABLES LIKE 'manual_brs_attestations'")->fetch()) {
        return $out;
    }

    $hasPoints = (bool) db()->query("SHOW COLUMNS FROM manual_brs_attestations LIKE 'points'")->fetch();
    $select = $hasPoints
        ? 'academic_year, semester, student_id, grade, points'
        : 'academic_year, semester, student_id, grade';
    $src = db()->prepare(
        "SELECT {$select} FROM manual_brs_attestations WHERE curriculum_item_id = ?"
    );
    $src->execute([$parentItemId]);
    $rows = $src->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) {
        return $out;
    }

    $existsStmt = db()->prepare(
        'SELECT 1 FROM manual_brs_attestations
         WHERE academic_year = ? AND semester = ?
           AND curriculum_item_id = ? AND student_id = ?
         LIMIT 1'
    );
    if ($hasPoints) {
        $ins = db()->prepare(
            'INSERT INTO manual_brs_attestations
             (academic_year, semester, curriculum_item_id, student_id, grade, points)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
    } else {
        $ins = db()->prepare(
            'INSERT INTO manual_brs_attestations
             (academic_year, semester, curriculum_item_id, student_id, grade)
             VALUES (?, ?, ?, ?, ?)'
        );
    }

    foreach ($targets as $targetId) {
        $out['targets'][] = $targetId;
        foreach ($rows as $row) {
            $year = (string) $row['academic_year'];
            $sem = (string) $row['semester'] === '2' ? '2' : '1';
            $studentId = (int) $row['student_id'];
            $existsStmt->execute([$year, $sem, $targetId, $studentId]);
            if ($existsStmt->fetchColumn()) {
                continue;
            }
            $grade = $row['grade'] !== null ? (int) $row['grade'] : null;
            if ($hasPoints) {
                $points = $row['points'] !== null ? (float) $row['points'] : null;
                $ins->execute([$year, $sem, $targetId, $studentId, $grade, $points]);
            } else {
                $ins->execute([$year, $sem, $targetId, $studentId, $grade]);
            }
            $out['transferred']++;
        }
    }

    $del = db()->prepare('DELETE FROM manual_brs_attestations WHERE curriculum_item_id = ?');
    $del->execute([$parentItemId]);
    $out['deleted_parent'] = $del->rowCount();

    return $out;
}

/**
 * Итог семестра: для родителя с разделами — агрегация разделов + ПА родителя.
 */
function manual_brs_item_is_pass(int $curriculumItemId, ?array $item = null, ?string $semester = null): bool
{
    if ($item === null) {
        $item = get_curriculum_item_by_id($curriculumItemId);
    }
    if ($item === null) {
        return false;
    }
    if (function_exists('curriculum_item_is_pass_mode')) {
        return curriculum_item_is_pass_mode($item, $semester);
    }

    return (($item['grading_mode'] ?? 'grade') === 'pass');
}

function manual_brs_resolve_semester_grade(
    string $academicYear,
    string $semester,
    int $curriculumItemId,
    int $studentId
): array {
    require_once __DIR__ . '/../../../includes/curriculum_composites.php';
    require_once __DIR__ . '/../../../includes/grading.php';
    $periods = [manual_brs_period_for_semester($semester)];
    $periodId = $periods[0];
    $paMap = manual_brs_get_attestations_map($academicYear, $semester, $curriculumItemId);
    $pa = $paMap[$studentId] ?? null;
    $isPass = manual_brs_item_is_pass($curriculumItemId);
    $paFailThreshold = brs_pass_threshold();

    require_once __DIR__ . '/../../../includes/curriculum.php';
    $itemMeta = get_curriculum_item_by_id($curriculumItemId);
    $parentHasPa = curriculum_item_has_attestation($itemMeta);
    $parentPa = $parentHasPa ? $pa : null;

    if (curriculum_item_has_children($curriculumItemId, $semester)) {
        $children = get_curriculum_item_children($curriculumItemId, $semester);
        $childIdsWithPa = [];
        foreach ($children as $child) {
            if (curriculum_item_has_attestation($child)) {
                $childIdsWithPa[] = (int) $child['id'];
            }
        }
        $childPaAll = $childIdsWithPa !== []
            ? manual_brs_get_attestations_map_multi($academicYear, $semester, $childIdsWithPa)
            : [];
        $partGrades = [];
        foreach ($children as $child) {
            $childId = (int) $child['id'];
            $periodData = manual_brs_points_for_periods($academicYear, $childId, $studentId, $periods);
            $childPa = $childPaAll[$childId][$studentId] ?? null;
            $childSem = manual_brs_semester_total(
                $periodData[$periodId]['points'] ?? null,
                null,
                $childPa
            );
            $childSem = manual_brs_apply_semester_marks(
                $childSem,
                (string) ($periodData[$periodId]['semester_marks'] ?? '')
            );
            if ($childSem['grade'] !== null) {
                $partGrades[] = (int) $childSem['grade'];
            }
        }
        $base = aggregate_composite_part_grades($partGrades);
        $grade = manual_brs_resolve_composite_with_pa_points($base, $parentPa);
        $display = $grade !== null
            ? ($isPass ? (string) pass_fail_label_from_grade((float) $grade) : (string) $grade)
            : '';

        return [
            'points' => null,
            'grade' => $grade,
            'brs_grade' => $base,
            'pa_grade' => $parentPa !== null
                ? ($parentPa < $paFailThreshold ? 2 : manual_brs_points_to_grade((float) $parentPa))
                : null,
            'pa_points' => $parentPa,
            'display' => $display,
            'is_pass' => $isPass,
            'html' => manual_brs_render_semester_html($grade, null, $isPass),
        ];
    }

    $periodData = manual_brs_points_for_periods($academicYear, $curriculumItemId, $studentId, $periods);

    $sem = manual_brs_semester_total(
        $periodData[$periodId]['points'] ?? null,
        null,
        $parentPa,
        null,
        $isPass
    );

    return manual_brs_apply_semester_marks(
        $sem,
        (string) ($periodData[$periodId]['semester_marks'] ?? ''),
        $isPass
    );
}

function manual_brs_build_student_rows(
    array $students,
    array $entries,
    string $academicYear,
    int $curriculumItemId,
    int $period,
    int $lessonsTotal = 0
): array {
    $period = manual_brs_normalize_period($period);
    $semester = manual_brs_semester_from_period($period);
    $paMap = manual_brs_get_attestations_map($academicYear, $semester, $curriculumItemId);
    $brs = manual_brs_weights();
    require_once __DIR__ . '/../../../includes/curriculum_composites.php';
    require_once __DIR__ . '/../../../includes/curriculum.php';
    $isCompositeParent = curriculum_item_has_children($curriculumItemId, $semester);
    $itemMeta = get_curriculum_item_by_id($curriculumItemId);
    $isPart = $itemMeta !== null && (int) ($itemMeta['parent_item_id'] ?? 0) > 0;
    $hasPa = curriculum_item_has_attestation($itemMeta);
    $isPass = manual_brs_item_is_pass($curriculumItemId, $itemMeta);
    $rows = [];

    foreach ($students as $student) {
        $studentId = (int) $student['id'];
        $entry = $entries[$studentId] ?? null;
        $paPoints = $hasPa ? ($paMap[$studentId] ?? null) : null;

        if ($isCompositeParent) {
            $sem = manual_brs_resolve_semester_grade($academicYear, $semester, $curriculumItemId, $studentId);
            $display = $sem['brs_grade'] !== null ? ('разделы → ' . (int) $sem['brs_grade']) : '—';
            $rows[] = [
                'student' => $student,
                'entry' => $entry,
                'points' => null,
                'grade' => $sem['brs_grade'],
                'display' => $display,
                'pa_points' => $paPoints,
                'pa_grade' => $sem['pa_grade'] ?? null,
                'stage1_quick_grade' => null,
                'stage1_filled' => false,
                'stage1_display' => '',
                'stage1_from_quick' => false,
                'stage2_filled' => false,
                'stage2_display' => '',
                'semester_display' => $sem['display'],
                'semester_grade' => $sem['grade'],
                'semester_points' => null,
                'semester_html' => $sem['html'],
                'current_marks_input' => '',
                'control_marks_input' => '',
                'absent_count' => 0,
                'late_count' => 0,
                'activity_count' => 0,
                'stages' => manual_brs_entry_stages(null),
                'semester_marks_input' => '',
                'attestation_only' => true,
                'hide_pa' => !$hasPa,
            ];
            continue;
        }

        $calc = null;
        if ($entry !== null) {
            $calc = manual_brs_calc_from_entry($entry, $lessonsTotal, $brs);
            // Синхронизируем кэш в БД, если формула в админке изменилась.
            $newPoints = $calc['points'] !== null ? round((float) $calc['points'], 1) : null;
            $newGrade = $calc['grade'] !== null ? (int) $calc['grade'] : null;
            $oldPoints = $entry['points'] !== null ? round((float) $entry['points'], 1) : null;
            $oldGrade = $entry['grade'] !== null ? (int) $entry['grade'] : null;
            if ($newPoints !== $oldPoints || $newGrade !== $oldGrade) {
                $upd = db()->prepare(
                    'UPDATE manual_brs_entries
                     SET current_avg = ?, control_avg = ?, points = ?, grade = ?
                     WHERE id = ?'
                );
                $upd->execute([
                    $calc['current_avg'],
                    $calc['control_avg'],
                    $newPoints,
                    $newGrade,
                    (int) $entry['id'],
                ]);
            }
        }

        $periodPoints = $calc['points'] ?? null;
        $periodGrade = $calc['grade'] ?? null;
        $sem = manual_brs_semester_total(
            $periodPoints !== null ? (float) $periodPoints : null,
            null,
            $paPoints,
            $brs,
            $isPass
        );
        $semesterMarksInput = $entry
            ? manual_brs_marks_to_input(manual_brs_parse_marks((string) ($entry['semester_marks'] ?? '')))
            : '';
        $sem = manual_brs_apply_semester_marks($sem, $semesterMarksInput, $isPass);

        $quickGrade = null;
        if ($entry && isset($entry['stage1_quick_grade']) && $entry['stage1_quick_grade'] !== null && $entry['stage1_quick_grade'] !== '') {
            $quickGrade = (int) $entry['stage1_quick_grade'];
            if ($quickGrade < 2 || $quickGrade > 5) {
                $quickGrade = null;
            }
        }

        $stages = manual_brs_entry_stages($entry);
        $stageStatus = manual_brs_stages_status_from_calc($calc, $stages, $quickGrade, $brs);

        $rows[] = [
            'student' => $student,
            'entry' => $entry,
            'points' => $periodPoints !== null ? (float) $periodPoints : null,
            'grade' => $periodGrade !== null ? (int) $periodGrade : null,
            'display' => $calc['display'] ?? '',
            'pa_points' => $paPoints,
            'pa_grade' => $sem['pa_grade'] ?? null,
            'stage1_quick_grade' => $quickGrade,
            'stage1_filled' => $stageStatus['stage1_filled'],
            'stage1_display' => $stageStatus['stage1_display'],
            'stage1_from_quick' => $stageStatus['stage1_from_quick'],
            'stage2_filled' => $stageStatus['stage2_filled'],
            'stage2_display' => $stageStatus['stage2_display'],
            'semester_display' => $sem['display'],
            'semester_grade' => $sem['grade'],
            'semester_points' => $sem['points'],
            'semester_html' => $sem['html'],
            'current_marks_input' => $entry
                ? manual_brs_marks_to_input(manual_brs_parse_marks((string) $entry['current_marks']))
                : '',
            'control_marks_input' => $entry
                ? manual_brs_marks_to_input(manual_brs_parse_marks((string) $entry['control_marks']))
                : '',
            'absent_count' => $entry ? (int) $entry['absent_count'] : 0,
            'late_count' => $entry ? (int) $entry['late_count'] : 0,
            'activity_count' => $entry ? (int) $entry['activity_count'] : 0,
            'stages' => $stages,
            'semester_marks_input' => $semesterMarksInput,
            'attestation_only' => false,
            'hide_pa' => !$hasPa,
        ];
    }

    return $rows;
}
