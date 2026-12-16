<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/students.php';
require_once __DIR__ . '/../includes/journal.php';
require_once __DIR__ . '/../includes/gradebook.php';
require_once __DIR__ . '/../includes/curriculum.php';
require_once __DIR__ . '/../includes/curriculum_subgroups.php';
require_once __DIR__ . '/../includes/grading.php';

require_teacher_panel();

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Метод не поддерживается.']);
    exit;
}

if (!verify_csrf($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Ошибка безопасности.']);
    exit;
}

$lessonId = (int) ($_POST['lesson_id'] ?? 0);
$studentId = (int) ($_POST['student_id'] ?? 0);
$mark = (string) ($_POST['mark'] ?? '');
$activity = isset($_POST['activity']) && (string) $_POST['activity'] === '1';
$late = isset($_POST['late']) && (string) $_POST['late'] === '1';

$lessonForCheck = get_journal_lesson_by_id($lessonId);
$teacherId = (int) (current_user()['id'] ?? 0);
if ($lessonForCheck !== null
    && !curriculum_teacher_can_grade_student(
        (int) ($lessonForCheck['curriculum_item_id'] ?? 0),
        $teacherId,
        $studentId
    )
) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Студент не из вашей подгруппы.']);
    exit;
}

$result = save_journal_grade($lessonId, $studentId, $mark, $activity, $late);

if (!$result['success']) {
    http_response_code(400);
    echo json_encode($result);
    exit;
}

$lesson = get_journal_lesson_by_id($lessonId);
$itemId = (int) $lesson['curriculum_item_id'];
$students = get_students_by_group((int) $lesson['group_id']);
$itemMeta = get_curriculum_item_by_id($itemId);
if ($itemMeta !== null) {
    $rootId = curriculum_subgroup_root_item_id($itemMeta);
    $students = filter_students_for_curriculum_teacher($students, $rootId, $teacherId);
}
require_once __DIR__ . '/../includes/curriculum_composites.php';

$activeSemester = (string) (get_active_gradebook_period()['semester'] ?? '');
$compositeSemester = in_array($activeSemester, ['1', '2'], true) ? $activeSemester : null;
if (curriculum_item_has_children($itemId, $compositeSemester)) {
    $totals = [];
    foreach ($students as $student) {
        $sid = (int) $student['id'];
        $grade = resolve_composite_parent_grade_from_journal($itemId, $sid, $compositeSemester);
        $html = $grade !== null
            ? '<span class="journal-total journal-total--grade-' . $grade . '">' . $grade . '</span>'
            : '<span class="text-muted">—</span>';
        $totals[$sid] = [
            'grade' => $grade,
            'html' => $html,
            'system' => 'composite',
        ];
    }
} else {
    $lessons = get_journal_lessons($itemId);
    $grades = get_journal_grades($itemId);
    $item = get_curriculum_item_by_id($itemId);
    $activeSem = get_active_gradebook_period()['semester'] ?? '1';
    $isPass = $item !== null && curriculum_item_is_pass_mode($item, (string) $activeSem);
    $totals = build_journal_totals($students, $lessons, $grades, null, $isPass);
}

echo json_encode([
    'success' => true,
    'entry' => $result['entry'],
    'totals' => $totals,
]);
