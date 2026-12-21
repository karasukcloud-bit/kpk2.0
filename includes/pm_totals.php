<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/gradebook.php';
require_once __DIR__ . '/curriculum_modules.php';
require_once __DIR__ . '/curriculum_composites.php';
require_once __DIR__ . '/archive.php';
require_once __DIR__ . '/attendance.php';
require_once __DIR__ . '/students.php';
require_once __DIR__ . '/grading.php';

function ensure_pm_totals_schema(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $pdo = $pdo ?? db();

    if (!$pdo->query("SHOW TABLES LIKE 'pm_student_grades'")->fetch()) {
        $pdo->exec(
            "CREATE TABLE pm_student_grades (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                group_id INT UNSIGNED NOT NULL,
                student_id INT UNSIGNED NOT NULL,
                module_id INT UNSIGNED NOT NULL,
                kind ENUM('practice', 'exam') NOT NULL,
                curriculum_item_id INT UNSIGNED NOT NULL DEFAULT 0,
                grade TINYINT UNSIGNED NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_pm_student_grades (student_id, module_id, kind, curriculum_item_id),
                KEY idx_pm_student_grades_group (group_id, module_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
}

function pm_live_grade_source(): string
{
    return is_manual_brs_gradebook_active() ? 'manual_brs' : 'journal';
}

function pm_aggregate_required_grades(array $grades): ?int
{
    if ($grades === []) {
        return null;
    }
    foreach ($grades as $grade) {
        if ($grade === null || $grade === '') {
            return null;
        }
        $value = (int) $grade;
        if ($value < 2 || $value > 5) {
            return null;
        }
    }

    return aggregate_composite_part_grades($grades);
}

function group_pm_structure_label(int $groupId): string
{
    $hasMdk = false;
    $hasPractice = false;
    foreach (get_curriculum_modules_for_group($groupId) as $module) {
        foreach (pm_module_components($module) as $item) {
            if (($item['item_type'] ?? '') === 'mdk') {
                $hasMdk = true;
            }
            if (($item['item_type'] ?? '') === 'practice') {
                $hasPractice = true;
            }
        }
    }
    if ($hasMdk && $hasPractice) {
        return 'ПМ, МДК и практики';
    }
    if ($hasMdk) {
        return 'ПМ и МДК';
    }

    return '';
}

function group_has_pm_structure(int $groupId): bool
{
    return group_pm_structure_label($groupId) !== '';
}

function pm_module_components(array $module): array
{
    $items = [];
    $seen = [];
    foreach ($module['children'] ?? [] as $child) {
        if ((int) ($child['parent_item_id'] ?? 0) > 0) {
            continue;
        }
        $type = (string) ($child['item_type'] ?? '');
        if (!in_array($type, ['mdk', 'practice'], true)) {
            continue;
        }
        $key = $type . ':' . (string) ($child['practice_kind'] ?? '') . ':' . (int) ($child['component_index'] ?? 0);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $child['id'] = (int) ($child['id'] ?? 0);
        $items[] = $child;
    }

    return $items;
}

function pm_current_abs_semester(int $groupId): int
{
    $period = get_active_gradebook_period();

    return curriculum_abs_semester(get_group_course($groupId), (int) $period['semester']);
}

function pm_period_for_abs(int $groupId, int $absSemester): ?array
{
    $period = get_active_gradebook_period();
    $offset = curriculum_course_from_abs($absSemester) - get_group_course($groupId);
    $year = shift_academic_year($period['academic_year'], $offset);
    if ($year === null) {
        return null;
    }

    return [
        'academic_year' => $year,
        'semester' => (string) curriculum_semester_in_course_from_abs($absSemester),
        'abs' => $absSemester,
    ];
}

function pm_normalize_grade($grade): ?int
{
    if ($grade === null || $grade === '') {
        return null;
    }
    $value = (int) $grade;
    if ($value < 2 || $value > 5) {
        return null;
    }

    return $value;
}

function pm_archive_sheet_cache(int $groupId, string $year, string $semester): ?array
{
    static $cache = [];
    $key = $groupId . ':' . $year . ':' . $semester;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $archive = get_archive_period('gradebook', $year, $semester);
    if ($archive === null) {
        $cache[$key] = null;

        return null;
    }

    $sheet = get_archive_gradebook_sheet((int) $archive['id'], $groupId);
    $byName = [];
    foreach ($sheet['subjects'] as $subject) {
        $name = trim((string) ($subject['subject_name'] ?? ''));
        if ($name !== '') {
            $byName[$name] = (int) $subject['curriculum_item_id'];
        }
    }
    $sheet['subject_ids_by_name'] = $byName;
    $sheet['archive_id'] = (int) $archive['id'];
    $cache[$key] = $sheet;

    return $sheet;
}

function pm_archive_mdk_grade(?array $sheet, int $studentId, array $mdk): ?int
{
    if ($sheet === null) {
        return null;
    }
    $itemId = (int) $mdk['id'];
    if (isset($sheet['grades'][$studentId]) && array_key_exists($itemId, $sheet['grades'][$studentId])) {
        return pm_normalize_grade($sheet['grades'][$studentId][$itemId]);
    }

    $name = trim((string) ($mdk['subject_name'] ?? ''));
    $altId = (int) ($sheet['subject_ids_by_name'][$name] ?? 0);
    if ($altId > 0 && isset($sheet['grades'][$studentId]) && array_key_exists($altId, $sheet['grades'][$studentId])) {
        return pm_normalize_grade($sheet['grades'][$studentId][$altId]);
    }

    $code = (string) ($mdk['code'] ?? '');
    if ($code !== '') {
        foreach ($sheet['subjects'] as $subject) {
            $subjectName = (string) ($subject['subject_name'] ?? '');
            if ($subjectName === $code || strpos($subjectName, $code . '.') === 0 || strpos($subjectName, $code . ' ') === 0) {
                $sid = (int) $subject['curriculum_item_id'];
                if (isset($sheet['grades'][$studentId]) && array_key_exists($sid, $sheet['grades'][$studentId])) {
                    return pm_normalize_grade($sheet['grades'][$studentId][$sid]);
                }
            }
        }
    }

    return null;
}

function pm_live_period_grades(int $groupId, string $year, string $semester, array $mdkItems): array
{
    static $cache = [];
    $key = $groupId . ':' . $year . ':' . $semester . ':' . pm_live_grade_source();
    if (!isset($cache[$key])) {
        $cache[$key] = get_gradebook_grades_by_source($groupId, $year, $semester, pm_live_grade_source());
    }
    $students = get_students_by_group($groupId);

    foreach ($mdkItems as $mdk) {
        $itemId = (int) $mdk['id'];
        foreach ($students as $student) {
            $studentId = (int) $student['id'];
            if (isset($cache[$key][$studentId][$itemId])) {
                continue;
            }
            $resolved = pm_resolve_live_mdk_grade($itemId, $studentId, $year, $semester);
            if ($resolved !== null) {
                $cache[$key][$studentId][$itemId] = $resolved;
            }
        }
    }

    return $cache[$key];
}

function pm_resolve_live_mdk_grade(int $itemId, int $studentId, string $year, string $semester): ?int
{
    if (pm_live_grade_source() === 'manual_brs') {
        require_once __DIR__ . '/../modules/manual_brs/bootstrap.php';
        require_once __DIR__ . '/../modules/manual_brs/includes/data.php';
        manual_brs_ensure_schema();
        $sem = manual_brs_resolve_semester_grade($year, $semester, $itemId, $studentId);
        if (($sem['grade'] ?? null) === null) {
            return null;
        }

        return gradebook_countable_grade($sem['grade'], !empty($sem['is_pass']));
    }

    require_once __DIR__ . '/journal.php';
    if (curriculum_item_has_children($itemId, $semester)) {
        return pm_normalize_grade(resolve_composite_parent_grade_from_journal($itemId, $studentId, $semester));
    }

    $item = get_curriculum_item_by_id($itemId);
    $isPass = $item ? curriculum_item_is_pass_mode($item, $semester) : false;
    $lessons = get_journal_lessons($itemId);
    $journalGrades = get_journal_grades($itemId);
    $totals = build_journal_totals(
        [$studentId => ['id' => $studentId, 'full_name' => '']],
        $lessons,
        $journalGrades,
        get_grading_config(),
        $isPass
    );
    $total = $totals[$studentId] ?? null;

    return $total ? resolve_journal_final_grade_for_gradebook($total) : null;
}

function pm_mdk_semester_grade(
    int $groupId,
    int $studentId,
    array $mdk,
    int $absSemester,
    int $currentAbs
): array {
    if ($absSemester > $currentAbs) {
        return ['grade' => null, 'source' => 'future'];
    }

    $period = pm_period_for_abs($groupId, $absSemester);
    if ($period === null) {
        return ['grade' => null, 'source' => 'missing'];
    }

    $sheet = pm_archive_sheet_cache($groupId, $period['academic_year'], $period['semester']);
    if ($sheet !== null) {
        return [
            'grade' => pm_archive_mdk_grade($sheet, $studentId, $mdk),
            'source' => 'archive',
            'period' => $period,
        ];
    }

    if ($absSemester === $currentAbs) {
        $grades = pm_live_period_grades($groupId, $period['academic_year'], $period['semester'], [$mdk]);

        return [
            'grade' => pm_normalize_grade($grades[$studentId][(int) $mdk['id']] ?? null),
            'source' => 'live',
            'period' => $period,
        ];
    }

    return ['grade' => null, 'source' => 'missing', 'period' => $period];
}

function get_pm_stored_grades(int $groupId, int $moduleId): array
{
    ensure_pm_totals_schema();
    $stmt = db()->prepare(
        'SELECT student_id, kind, curriculum_item_id, grade
         FROM pm_student_grades
         WHERE group_id = ? AND module_id = ?'
    );
    $stmt->execute([$groupId, $moduleId]);
    $result = [];
    foreach ($stmt->fetchAll() as $row) {
        $result[(int) $row['student_id']][(string) $row['kind']][(int) $row['curriculum_item_id']]
            = pm_normalize_grade($row['grade']);
    }

    return $result;
}

function save_pm_student_grade(
    int $groupId,
    int $studentId,
    int $moduleId,
    string $kind,
    int $itemId,
    $grade
): array {
    ensure_pm_totals_schema();
    if (!in_array($kind, ['practice', 'exam'], true)) {
        return ['success' => false, 'error' => 'Некорректный тип оценки.'];
    }
    $module = get_curriculum_module_by_id($moduleId);
    if ($module === null || (int) $module['group_id'] !== $groupId) {
        return ['success' => false, 'error' => 'Модуль не найден.'];
    }
    $studentOk = false;
    foreach (get_students_by_group($groupId) as $student) {
        if ((int) $student['id'] === $studentId) {
            $studentOk = true;
            break;
        }
    }
    if (!$studentOk) {
        return ['success' => false, 'error' => 'Студент не найден в группе.'];
    }

    if ($kind === 'exam') {
        $itemId = 0;
    } else {
        $found = false;
        foreach (pm_module_components(['children' => get_curriculum_module_children($moduleId)]) as $item) {
            if ((int) $item['id'] === $itemId && ($item['item_type'] ?? '') === 'practice') {
                $found = true;
                break;
            }
        }
        if (!$found) {
            return ['success' => false, 'error' => 'Практика не найдена в модуле.'];
        }
    }

    $normalized = ($grade === null || $grade === '') ? null : pm_normalize_grade($grade);
    if ($grade !== null && $grade !== '' && $normalized === null) {
        return ['success' => false, 'error' => 'Оценка должна быть от 2 до 5.'];
    }

    if ($normalized === null) {
        db()->prepare(
            'DELETE FROM pm_student_grades
             WHERE student_id = ? AND module_id = ? AND kind = ? AND curriculum_item_id = ?'
        )->execute([$studentId, $moduleId, $kind, $itemId]);

        return ['success' => true];
    }

    db()->prepare(
        'INSERT INTO pm_student_grades (group_id, student_id, module_id, kind, curriculum_item_id, grade)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE grade = VALUES(grade), group_id = VALUES(group_id)'
    )->execute([$groupId, $studentId, $moduleId, $kind, $itemId, $normalized]);

    return ['success' => true];
}

function build_group_pm_totals(int $groupId): array
{
    ensure_pm_totals_schema();
    $students = get_students_by_group($groupId);
    $currentAbs = pm_current_abs_semester($groupId);
    $modulesOut = [];

    foreach (get_curriculum_modules_for_group($groupId) as $module) {
        $components = pm_module_components($module);
        $mdks = [];
        $practices = [];
        foreach ($components as $item) {
            if (($item['item_type'] ?? '') === 'mdk') {
                $mdks[] = $item;
            } else {
                $practices[] = $item;
            }
        }
        if ($mdks === [] && $practices === []) {
            continue;
        }

        $moduleId = (int) $module['id'];
        $stored = get_pm_stored_grades($groupId, $moduleId);
        $rows = [];

        foreach ($students as $student) {
            $studentId = (int) $student['id'];
            $mdkRows = [];
            $pmParts = [];

            foreach ($mdks as $mdk) {
                $start = (int) ($mdk['start_abs_semester'] ?? 0);
                $end = (int) ($mdk['end_abs_semester'] ?? 0);
                $semesters = [];
                $semesterGrades = [];
                if ($start >= 1 && $end >= $start) {
                    for ($abs = $start; $abs <= $end; $abs++) {
                        $cell = pm_mdk_semester_grade($groupId, $studentId, $mdk, $abs, $currentAbs);
                        $semesters[$abs] = $cell;
                        $semesterGrades[] = $cell['grade'];
                    }
                }
                $total = pm_aggregate_required_grades($semesterGrades);
                $mdkRows[(int) $mdk['id']] = [
                    'semesters' => $semesters,
                    'total' => $total,
                ];
                $pmParts[] = $total;
            }

            $practiceGrades = [];
            foreach ($practices as $practice) {
                $grade = $stored[$studentId]['practice'][(int) $practice['id']] ?? null;
                $practiceGrades[(int) $practice['id']] = $grade;
                $pmParts[] = $grade;
            }

            $exam = $stored[$studentId]['exam'][0] ?? null;
            $pmParts[] = $exam;

            $rows[$studentId] = [
                'mdk' => $mdkRows,
                'practices' => $practiceGrades,
                'exam' => $exam,
                'pm_total' => pm_aggregate_required_grades($pmParts),
            ];
        }

        $modulesOut[] = [
            'module' => $module,
            'mdks' => $mdks,
            'practices' => $practices,
            'rows' => $rows,
        ];
    }

    return [
        'students' => $students,
        'current_abs' => $currentAbs,
        'modules' => $modulesOut,
        'live_source' => pm_live_grade_source(),
    ];
}
