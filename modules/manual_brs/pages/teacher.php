<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/students.php';
require_once __DIR__ . '/../../../includes/journal.php';
require_once __DIR__ . '/../../../includes/grading.php';
require_once __DIR__ . '/../../../includes/curriculum_composites.php';
require_once __DIR__ . '/../../../includes/curriculum_subgroups.php';
require_once __DIR__ . '/../bootstrap.php';

require_teacher_panel();
manual_brs_ensure_schema();

$user = current_user();
$teacherUserId = (int) ($user['id'] ?? 0);
$activePeriod = get_active_gradebook_period();
$academicYear = $activePeriod['academic_year'];

$period = isset($_GET['period'])
    ? manual_brs_normalize_period((int) $_GET['period'])
    : manual_brs_default_period_for_semester($activePeriod['semester']);
$periodMeta = manual_brs_period_meta($period);
$semester = manual_brs_semester_from_period($period);

$groups = get_journal_groups($academicYear, $semester);
$groupId = isset($_GET['group_id']) ? (int) $_GET['group_id'] : 0;
$itemId = isset($_GET['item_id']) ? (int) $_GET['item_id'] : 0;
$parentId = isset($_GET['parent_id']) ? (int) $_GET['parent_id'] : 0;
$error = null;
$success = null;

$selectedGroup = null;
foreach ($groups as $group) {
    if ((int) $group['group_id'] === $groupId) {
        $selectedGroup = $group;
        break;
    }
}
if ($groupId > 0 && $selectedGroup === null) {
    $error = 'Группа не найдена или недоступна.';
    $groupId = 0;
    $itemId = 0;
    $parentId = 0;
}

$subjectTree = $selectedGroup !== null
    ? group_journal_subjects_tree($selectedGroup['subjects'])
    : [];
$selectedParent = null;
if ($selectedGroup !== null && $parentId > 0 && $itemId === 0) {
    foreach ($subjectTree as $node) {
        if ((int) ($node['curriculum_item_id'] ?? 0) === $parentId
            && ($node['children'] ?? []) !== []
        ) {
            $selectedParent = $node;
            break;
        }
    }
    if ($selectedParent === null) {
        $error = 'Дисциплина с разделами не найдена.';
        $parentId = 0;
    }
}

$assignment = null;
if ($selectedGroup !== null && $itemId > 0) {
    foreach ($selectedGroup['subjects'] as $row) {
        if ((int) $row['curriculum_item_id'] === $itemId) {
            $assignment = $row;
            break;
        }
    }
    if ($assignment === null) {
        $error = 'Предмет не найден в учебном плане выбранного периода.';
        $itemId = 0;
    }
}

$url = static function (array $params = []) use ($period): string {
    $base = [
        'period' => $period,
        'group_id' => $params['group_id'] ?? null,
        'item_id' => $params['item_id'] ?? null,
        'parent_id' => $params['parent_id'] ?? null,
    ];
    foreach ($params as $key => $value) {
        $base[$key] = $value;
    }
    $query = array_filter($base, static function ($value) {
        return $value !== null && $value !== '' && $value !== 0;
    });

    return 'manual_brs.php' . ($query !== [] ? '?' . http_build_query($query) : '');
};

$sheet = null;
$students = [];
$rows = [];
$brsWeights = manual_brs_weights();
$manualBrsSubgroup = null;
$manualBrsSubgroupBlocked = false;

$filterManualBrsStudents = static function (array $list) use (
    &$assignment,
    $teacherUserId,
    &$manualBrsSubgroup,
    &$manualBrsSubgroupBlocked
): array {
    if ($assignment === null || $teacherUserId <= 0) {
        return $list;
    }
    $rootId = curriculum_subgroup_root_item_id($assignment);
    if (!curriculum_item_has_subgroups($rootId)) {
        return $list;
    }
    $manualBrsSubgroup = get_teacher_curriculum_subgroup($rootId, $teacherUserId);
    if ($manualBrsSubgroup === null) {
        $manualBrsSubgroupBlocked = true;

        return [];
    }

    return filter_students_for_curriculum_teacher($list, $rootId, $teacherUserId);
};

if ($assignment !== null) {
    $sheet = manual_brs_get_or_create_sheet($academicYear, $period, $groupId, $itemId);
}

$isAjaxPost = $_SERVER['REQUEST_METHOD'] === 'POST'
    && (
        (
            !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'
        )
        || (($_POST['ajax'] ?? '') === '1')
    );

$manualBrsJsonExit = static function (array $payload) : void {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $assignment !== null && $sheet !== null) {
    $isJournalPartPost = (int) ($assignment['parent_item_id'] ?? 0) > 0;

    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Ошибка безопасности. Обновите страницу и попробуйте снова.';
        if ($isAjaxPost) {
            $manualBrsJsonExit(['success' => false, 'error' => $error]);
        }
    } else {
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'save_lessons_total') {
                $result = manual_brs_update_lessons_total(
                    (int) $sheet['id'],
                    (int) ($_POST['lessons_total'] ?? 0)
                );
                if (!$result['success']) {
                    $error = $result['error'] ?? 'Не удалось сохранить.';
                    if ($isAjaxPost) {
                        $manualBrsJsonExit(['success' => false, 'error' => $error]);
                    }
                } else {
                    if ($isAjaxPost) {
                        $entries = manual_brs_get_entries_map((int) $sheet['id']);
                        $students = $filterManualBrsStudents(get_students_by_group($groupId));
                        $builtRows = manual_brs_build_student_rows(
                            $students,
                            $entries,
                            $academicYear,
                            $itemId,
                            $period,
                            (int) ($result['lessons_total'] ?? $sheet['lessons_total'] ?? 0)
                        );
                        $rowsPayload = [];
                        foreach ($builtRows as $row) {
                            $sid = (int) $row['student']['id'];
                            $rowsPayload[$sid] = [
                                'period_display' => $row['display'],
                                'points' => $row['points'],
                                'grade' => $row['grade'],
                                'stage1_quick_grade' => $row['stage1_quick_grade'] ?? null,
                                'stage1_filled' => !empty($row['stage1_filled']),
                                'stage1_display' => (string) ($row['stage1_display'] ?? ''),
                                'stage1_from_quick' => !empty($row['stage1_from_quick']),
                                'stage2_filled' => !empty($row['stage2_filled']),
                                'stage2_display' => (string) ($row['stage2_display'] ?? ''),
                                'pa_points' => $row['pa_points'] ?? null,
                                'pa_grade' => $row['pa_grade'] ?? null,
                                'semester_html' => $row['semester_html'],
                                'semester_grade' => $row['semester_grade'],
                                'semester_points' => $row['semester_points'],
                            ];
                        }
                        $manualBrsJsonExit([
                            'success' => true,
                            'lessons_total' => (int) ($result['lessons_total'] ?? 0),
                            'rows' => $rowsPayload,
                        ]);
                    }
                    flash_set('success', 'Число занятий периода сохранено.');
                    header('Location: ' . $url(['group_id' => $groupId, 'item_id' => $itemId, 'period' => $period]));
                    exit;
                }
            } elseif ($action === 'save_entry') {
                $studentId = (int) ($_POST['student_id'] ?? 0);
                if (!curriculum_teacher_can_grade_student($itemId, $teacherUserId, $studentId)) {
                    $error = 'Студент не из вашей подгруппы.';
                    if ($isAjaxPost) {
                        $manualBrsJsonExit(['success' => false, 'error' => $error]);
                    }
                    $result = ['success' => false, 'error' => $error];
                } else {
                $result = manual_brs_save_entry(
                    (int) $sheet['id'],
                    $studentId,
                    $_POST,
                    (int) ($sheet['lessons_total'] ?? 0)
                );
                }
                if (!$result['success']) {
                    $error = $result['error'] ?? 'Не удалось сохранить.';
                    if ($isAjaxPost) {
                        $manualBrsJsonExit(['success' => false, 'error' => $error]);
                    }
                } else {
                    $paPoints = null;
                    $paPosted = array_key_exists('pa_points', $_POST) || array_key_exists('pa_grade', $_POST);
                    $allowPaPost = $assignment !== null && curriculum_item_has_attestation($assignment, $semester);
                    if ($allowPaPost && $paPosted) {
                        $paRaw = $_POST['pa_points'] ?? $_POST['pa_grade'] ?? '';
                        $paResult = manual_brs_save_attestation(
                            $academicYear,
                            $semester,
                            $itemId,
                            $studentId,
                            $paRaw === '' ? null : $paRaw
                        );
                        if (!$paResult['success']) {
                            $error = $paResult['error'] ?? 'Не удалось сохранить ПА.';
                            if ($isAjaxPost) {
                                $manualBrsJsonExit(['success' => false, 'error' => $error]);
                            }
                        } else {
                            $paPoints = $paResult['points'];
                        }
                    } else {
                        $paPoints = manual_brs_get_attestation(
                            $academicYear,
                            $semester,
                            $itemId,
                            $studentId
                        );
                    }

                    if ($error === null) {
                        $periodPoints = isset($result['calc']['points'])
                            ? (float) $result['calc']['points']
                            : null;
                        $sem = manual_brs_resolve_semester_grade(
                            $academicYear,
                            $semester,
                            $itemId,
                            $studentId
                        );
                        if (($sem['display'] ?? '') === '' && $periodPoints !== null) {
                            $sem = manual_brs_semester_total(
                                $periodPoints,
                                null,
                                $paPoints,
                                null,
                                manual_brs_item_is_pass($itemId, $assignment)
                            );
                        }
                        $sem = manual_brs_apply_semester_marks(
                            $sem,
                            (string) (($result['entry']['semester_marks'] ?? '') ?: ($_POST['semester_marks'] ?? '')),
                            manual_brs_item_is_pass($itemId, $assignment)
                        );
                        if ($isAjaxPost) {
                            $quickForStatus = $result['stage1_quick_grade'] ?? null;
                            $stageStatus = manual_brs_stages_status_from_calc(
                                $result['calc'] ?? null,
                                $result['stages'] ?? null,
                                $quickForStatus !== null ? (int) $quickForStatus : null
                            );
                            $manualBrsJsonExit([
                                'success' => true,
                                'calc' => $result['calc'],
                                'current_period' => $period,
                                'period_display' => $result['calc']['display'] ?? '',
                                'points' => $result['calc']['points'] ?? null,
                                'grade' => $result['calc']['grade'] ?? null,
                                'pa_points' => $paPoints,
                                'pa_grade' => $sem['pa_grade'] ?? null,
                                'stage1_quick_grade' => $result['stage1_quick_grade'] ?? null,
                                'stage1_filled' => $stageStatus['stage1_filled'],
                                'stage1_display' => $stageStatus['stage1_display'],
                                'stage1_from_quick' => $stageStatus['stage1_from_quick'],
                                'stage2_filled' => $stageStatus['stage2_filled'],
                                'stage2_display' => $stageStatus['stage2_display'],
                                'semester_display' => $sem['display'] ?? '',
                                'semester_grade' => $sem['grade'] ?? null,
                                'semester_points' => $sem['points'] ?? null,
                                'semester_html' => $sem['html'] ?? '',
                            ]);
                        }
                        flash_set('success', 'Данные БРС сохранены.');
                        header('Location: ' . $url(['group_id' => $groupId, 'item_id' => $itemId, 'period' => $period]));
                        exit;
                    }
                }
            } elseif ($action === 'save_stage1_quick') {
                // TEMPORARY: быстрая оценка КН без формы
                $studentId = (int) ($_POST['student_id'] ?? 0);
                if (!curriculum_teacher_can_grade_student($itemId, $teacherUserId, $studentId)) {
                    $error = 'Студент не из вашей подгруппы.';
                    if ($isAjaxPost) {
                        $manualBrsJsonExit(['success' => false, 'error' => $error]);
                    }
                    $result = ['success' => false, 'error' => $error];
                } else {
                $quickRaw = $_POST['stage1_quick_grade'] ?? '';
                $result = manual_brs_save_stage1_quick_grade(
                    (int) $sheet['id'],
                    $studentId,
                    $quickRaw === '' ? null : $quickRaw
                );
                }
                if (!$result['success']) {
                    $error = $result['error'] ?? 'Не удалось сохранить оценку КН.';
                    if ($isAjaxPost) {
                        $manualBrsJsonExit(['success' => false, 'error' => $error]);
                    }
                } else {
                    $paPoints = manual_brs_get_attestation(
                        $academicYear,
                        $semester,
                        $itemId,
                        $studentId
                    );
                    $periodPoints = isset($result['calc']['points'])
                        ? (float) $result['calc']['points']
                        : null;
                    $sem = manual_brs_resolve_semester_grade(
                        $academicYear,
                        $semester,
                        $itemId,
                        $studentId
                    );
                    if (($sem['display'] ?? '') === '' && $periodPoints !== null) {
                        $sem = manual_brs_semester_total(
                            $periodPoints,
                            null,
                            $paPoints,
                            null,
                            manual_brs_item_is_pass($itemId, $assignment)
                        );
                    }
                    $quickEntry = $result['entry'] ?? manual_brs_get_entry((int) $sheet['id'], $studentId);
                    $sem = manual_brs_apply_semester_marks(
                        $sem,
                        (string) ($quickEntry['semester_marks'] ?? ''),
                        manual_brs_item_is_pass($itemId, $assignment)
                    );
                    if ($isAjaxPost) {
                        $quickGrade = $result['grade'] ?? null;
                        $stageStatus = manual_brs_stages_status_from_calc(
                            $result['calc'] ?? null,
                            $result['stages'] ?? ($result['entry'] ? manual_brs_entry_stages($result['entry']) : null),
                            $quickGrade !== null ? (int) $quickGrade : null
                        );
                        $manualBrsJsonExit([
                            'success' => true,
                            'stage1_quick_grade' => $result['grade'],
                            'calc' => $result['calc'],
                            'period_display' => $result['calc']['display'] ?? '',
                            'points' => $result['calc']['points'] ?? null,
                            'grade' => $result['calc']['grade'] ?? null,
                            'pa_points' => $paPoints,
                            'pa_grade' => $sem['pa_grade'] ?? null,
                            'stage1_filled' => $stageStatus['stage1_filled'],
                            'stage1_display' => $stageStatus['stage1_display'],
                            'stage1_from_quick' => $stageStatus['stage1_from_quick'],
                            'stage2_filled' => $stageStatus['stage2_filled'],
                            'stage2_display' => $stageStatus['stage2_display'],
                            'semester_display' => $sem['display'],
                            'semester_grade' => $sem['grade'],
                            'semester_points' => $sem['points'],
                            'semester_html' => $sem['html'],
                        ]);
                    }
                    flash_set('success', 'Оценка за контрольную неделю сохранена.');
                    header('Location: ' . $url(['group_id' => $groupId, 'item_id' => $itemId, 'period' => $period]));
                    exit;
                }
            } elseif ($action === 'save_pa') {
                $studentId = (int) ($_POST['student_id'] ?? 0);
                if (!curriculum_teacher_can_grade_student($itemId, $teacherUserId, $studentId)) {
                    $error = 'Студент не из вашей подгруппы.';
                    if ($isAjaxPost) {
                        $manualBrsJsonExit(['success' => false, 'error' => $error]);
                    }
                    $result = ['success' => false, 'error' => $error];
                } else {
                $paRaw = $_POST['pa_points'] ?? $_POST['pa_grade'] ?? '';
                $result = manual_brs_save_attestation(
                    $academicYear,
                    $semester,
                    $itemId,
                    $studentId,
                    $paRaw === '' ? null : $paRaw
                );
                }
                if (!$result['success']) {
                    $error = $result['error'] ?? 'Не удалось сохранить ПА.';
                    if ($isAjaxPost) {
                        $manualBrsJsonExit(['success' => false, 'error' => $error]);
                    }
                } else {
                    if ($isAjaxPost) {
                        $sem = manual_brs_resolve_semester_grade(
                            $academicYear,
                            $semester,
                            $itemId,
                            $studentId
                        );
                        $periodDisplay = ($sem['brs_grade'] ?? null) !== null
                            ? ('разделы → ' . (int) $sem['brs_grade'])
                            : '';
                        if ($periodDisplay === '') {
                            $periodData = manual_brs_points_for_periods(
                                $academicYear,
                                $itemId,
                                $studentId,
                                [$period]
                            );
                            $periodDisplay = $periodData[$period]['display'] ?? '';
                        }
                        $manualBrsJsonExit([
                            'success' => true,
                            'pa_points' => $result['points'],
                            'pa_grade' => $sem['pa_grade'] ?? $result['grade'],
                            'period_display' => $periodDisplay,
                            'semester_display' => $sem['display'],
                            'semester_grade' => $sem['grade'],
                            'semester_points' => $sem['points'] ?? null,
                            'semester_html' => $sem['html'],
                        ]);
                    }
                    flash_set('success', 'ПА сохранена.');
                    header('Location: ' . $url(['group_id' => $groupId, 'item_id' => $itemId, 'period' => $period]));
                    exit;
                }
            }
        } catch (Throwable $e) {
            $error = 'Ошибка сохранения: ' . $e->getMessage();
            if ($isAjaxPost) {
                $manualBrsJsonExit(['success' => false, 'error' => $error]);
            }
        }
    }
    $sheet = manual_brs_get_or_create_sheet($academicYear, $period, $groupId, $itemId);
} elseif ($isAjaxPost) {
    $manualBrsJsonExit([
        'success' => false,
        'error' => 'Не выбраны группа и предмет для сохранения.',
    ]);
}

$isAttestationOnly = $assignment !== null
    && (($assignment['journal_mode'] ?? '') === 'attestation_only');
$isJournalPart = $assignment !== null
    && (int) ($assignment['parent_item_id'] ?? 0) > 0;
$showPa = $assignment !== null && curriculum_item_has_attestation($assignment, $semester);

if ($assignment !== null) {
    $transferParentId = $isJournalPart
        ? (int) ($assignment['parent_item_id'] ?? 0)
        : $itemId;
    if ($transferParentId > 0) {
        curriculum_transfer_manual_brs_pa_if_needed($transferParentId);
    }
}

// Родитель без ПА: карточка «ПА / итог» скрыта — не открываем экран родителя.
if (
    $assignment !== null
    && $isAttestationOnly
    && !$showPa
    && !$isAjaxPost
) {
    header('Location: ' . $url([
        'group_id' => $groupId,
        'parent_id' => $itemId,
        'period' => $period,
    ]));
    exit;
}

if ($assignment !== null && $sheet !== null) {
    $students = $filterManualBrsStudents(get_students_by_group($groupId));
    $entries = manual_brs_get_entries_map((int) $sheet['id']);
    $rows = manual_brs_build_student_rows(
        $students,
        $entries,
        $academicYear,
        $itemId,
        $period,
        (int) ($sheet['lessons_total'] ?? 0)
    );
}

$flashSuccess = flash_get('success');
if ($flashSuccess) {
    $success = $flashSuccess;
}

$pageTitle = 'Ручное БРС — Панель преподавателя';
$showHeader = true;
$basePath = '../';
$currentTeacherTab = 'manual_brs';
require __DIR__ . '/../../../includes/header.php';
?>

<link rel="stylesheet" href="<?= e(manual_brs_asset_url('manual_brs.css', $basePath)) ?>?v=20261229two">

<div class="dashboard dashboard--wide<?= ($assignment !== null && $sheet !== null) ? ' manual-brs-sheet-print' : '' ?>">
    <section class="panel manual-brs-no-print">
        <div class="panel__header">
            <div>
                <h1>Ручное выставление БРС</h1>
                <p class="text-muted">
                    Временный модуль · <?= e($academicYear) ?> · <?= e($periodMeta['label']) ?>
                </p>
            </div>
        </div>
        <?php require __DIR__ . '/../../../includes/teacher_nav.php'; ?>
    </section>

    <?php if ($error): ?>
        <div class="alert alert--error manual-brs-no-print"><?= e($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert alert--success manual-brs-no-print"><?= e($success) ?></div>
    <?php endif; ?>

    <section class="panel manual-brs-no-print">
        <form method="get" class="form form--inline manual-brs-period-bar">
            <?php if ($groupId > 0): ?>
                <input type="hidden" name="group_id" value="<?= $groupId ?>">
            <?php endif; ?>
            <?php if ($itemId > 0): ?>
                <input type="hidden" name="item_id" value="<?= $itemId ?>">
            <?php endif; ?>
            <div class="form__group">
                <label for="manual_brs_period">Семестр</label>
                <select id="manual_brs_period" name="period" onchange="this.form.submit()">
                    <?= manual_brs_render_period_options($period) ?>
                </select>
            </div>
            <p class="text-muted manual-brs-period-hint">
                Два периода в учебном году: 1-й и 2-й семестр. Итог семестра — среднее баллов семестра и ПА (0–100); при ПА &lt; 60 — оценка 2.
            </p>
        </form>
    </section>

    <?php if ($assignment !== null && $sheet !== null): ?>
        <section class="panel">
            <div class="panel__header panel__header--compact">
                <div>
                    <h2><?= e($assignment['subject_name'] ?? $assignment['name'] ?? 'Предмет') ?></h2>
                    <p class="text-muted">
                        Группа <?= e($selectedGroup['group_number']) ?>
                        · <?= e($periodMeta['label']) ?>
                        <?php if ($isAttestationOnly): ?>
                            · только ПА
                        <?php elseif ($isJournalPart): ?>
                            · раздел
                        <?php endif; ?>
                        <?php if ($manualBrsSubgroup !== null): ?>
                            · подгруппа «<?= e((string) $manualBrsSubgroup['name']) ?>»
                        <?php endif; ?>
                    </p>
                </div>
                <div class="panel__header-actions manual-brs-no-print">
                    <?php
                    $backParentId = (int) ($assignment['parent_item_id'] ?? 0);
                    if ($backParentId <= 0 && $isAttestationOnly) {
                        $backParentId = $itemId;
                    }
                    $backSubjectsHref = $backParentId > 0
                        ? $url(['group_id' => $groupId, 'parent_id' => $backParentId, 'period' => $period])
                        : $url(['group_id' => $groupId, 'period' => $period]);
                    ?>
                    <?php if ($students !== [] && !$manualBrsSubgroupBlocked): ?>
                    <button type="button" class="btn btn--primary btn--sm" data-manual-brs-print>Печать</button>
                    <?php endif; ?>
                    <a href="<?= e($backSubjectsHref) ?>" class="btn btn--ghost btn--sm">
                        ← <?= $backParentId > 0 && !$isAttestationOnly ? 'К разделам' : 'К предметам' ?>
                    </a>
                </div>
            </div>
            <?php if (!$isAttestationOnly): ?>
            <p class="manual-brs-print-lessons">Занятий в периоде: <?= (int) $sheet['lessons_total'] ?></p>
            <?php endif; ?>

            <?php if ($manualBrsSubgroupBlocked): ?>
                <p class="alert alert--error manual-brs-no-print">
                    У предмета настроены подгруппы, но вы в них не назначены. Выставлять оценки нельзя.
                </p>
            <?php elseif ($manualBrsSubgroup !== null): ?>
                <p class="text-muted manual-brs-no-print">
                    Показаны только студенты вашей подгруппы (<?= count($students) ?>).
                    <a href="subgroup_roster.php?item_id=<?= (int) $itemId ?>&group_id=<?= (int) $groupId ?>&from=manual_brs">
                        Состав подгруппы
                    </a>
                </p>
            <?php endif; ?>
            <?php if ($isAttestationOnly): ?>
                <p class="text-muted manual-brs-no-print">
                    Составная дисциплина: баллы БРС — в разделах; здесь выставляется только ПА (баллы 0–100).
                    Итог = агрегация разделов (любая 2 → 2) и ПА; при ПА &lt; 60 — итог 2.
                </p>
            <?php elseif ($isJournalPart && !$showPa): ?>
                <p class="text-muted manual-brs-no-print">
                    Раздел составной дисциплины. ПА выставляется по родителю
                    <?php if (!empty($assignment['parent_subject_name'])): ?>
                        «<?= e((string) $assignment['parent_subject_name']) ?>»
                    <?php endif; ?>
                    (либо задайте форму ПА разделу в учебном плане).
                </p>
            <?php elseif ($isJournalPart && $showPa): ?>
                <p class="text-muted manual-brs-no-print">
                    Раздел с собственной промежуточной аттестацией
                    (<?= e(curriculum_attestation_form_label((string) ($assignment['attestation_form'] ?? ''))) ?>).
                </p>
            <?php endif; ?>

            <?php if (!$isAttestationOnly): ?>
            <form method="post" class="form form--inline manual-brs-lessons-form manual-brs-no-print" data-manual-brs-lessons-form>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_lessons_total">
                <input type="hidden" name="ajax" value="1">
                <div class="form__group">
                    <label for="lessons_total">Занятий в периоде (для посещаемости)</label>
                    <input
                        type="number"
                        id="lessons_total"
                        name="lessons_total"
                        min="0"
                        max="200"
                        value="<?= (int) $sheet['lessons_total'] ?>"
                        required
                        data-manual-brs-lessons-input
                    >
                    <p class="form__hint" data-manual-brs-lessons-status></p>
                </div>
            </form>
            <?php endif; ?>

            <?php if ($students === []): ?>
                <p class="text-muted">В группе нет студентов.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table manual-brs-table">
                        <thead>
                            <tr>
                                <th>№</th>
                                <th>Студент</th>
                                <?php if (!$isAttestationOnly): ?>
                                <th title="Временно: оценка за контрольную неделю без формы">КН</th>
                                <?php endif; ?>
                                <?php if ($isAttestationOnly): ?>
                                <th>Разделы</th>
                                <?php else: ?>
                                <th title="1 период: контрольная неделя">1 период</th>
                                <th title="2 период: вторая половина семестра">2 период</th>
                                <?php endif; ?>
                                <?php if ($showPa): ?>
                                <th title="Баллы промежуточной аттестации 0–100. Ниже порога «3» шкалы БРС — итог 2">ПА</th>
                                <?php endif; ?>
                                <th>Итог семестра</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $index => $row): ?>
                                <?php
                                $st = $row['student'];
                                $s1 = $row['stages'][1];
                                $s2 = $row['stages'][2];
                                ?>
                                <tr
                                    class="manual-brs-row<?= $isAttestationOnly ? ' manual-brs-row--pa-only' : '' ?>"
                                    <?= $isAttestationOnly ? '' : 'data-manual-brs-open' ?>
                                    data-student-id="<?= (int) $st['id'] ?>"
                                    data-student-name="<?= e($st['full_name']) ?>"
                                    data-s1-current="<?= e($s1['current_input']) ?>"
                                    data-s1-control="<?= e($s1['control_input']) ?>"
                                    data-s1-absent="<?= (int) $s1['absent_count'] ?>"
                                    data-s1-late="<?= (int) $s1['late_count'] ?>"
                                    data-s1-activity="<?= (int) $s1['activity_count'] ?>"
                                    data-s2-current="<?= e($s2['current_input']) ?>"
                                    data-s2-control="<?= e($s2['control_input']) ?>"
                                    data-s2-absent="<?= (int) $s2['absent_count'] ?>"
                                    data-s2-late="<?= (int) $s2['late_count'] ?>"
                                    data-s2-activity="<?= (int) $s2['activity_count'] ?>"
                                    data-pa-points="<?= $row['pa_points'] !== null ? e(manual_brs_format_number((float) $row['pa_points'], 1)) : '' ?>"
                                    data-points="<?= $row['points'] !== null ? e(manual_brs_format_number($row['points'], 1)) : '' ?>"
                                    data-grade="<?= $row['grade'] !== null ? (int) $row['grade'] : '' ?>"
                                    data-stage1-quick-grade="<?= $row['stage1_quick_grade'] !== null ? (int) $row['stage1_quick_grade'] : '' ?>"
                                    data-stage1-filled="<?= !empty($row['stage1_filled']) ? '1' : '0' ?>"
                                    data-stage2-filled="<?= !empty($row['stage2_filled']) ? '1' : '0' ?>"
                                    data-semester-display="<?= e($row['semester_display']) ?>"
                                    data-semester-grade="<?= $row['semester_grade'] !== null ? (int) $row['semester_grade'] : '' ?>"
                                    data-semester-marks="<?= e((string) ($row['semester_marks_input'] ?? '')) ?>"
                                >
                                    <td><?= $index + 1 ?></td>
                                    <td><strong><?= e($st['full_name']) ?></strong></td>
                                    <?php if (!$isAttestationOnly): ?>
                                    <td class="manual-brs-pa-cell" onclick="event.stopPropagation();">
                                        <?php $quickGrade = $row['stage1_quick_grade'] ?? null; ?>
                                        <select
                                            class="manual-brs-pa-select"
                                            data-manual-brs-stage1-quick
                                            data-student-id="<?= (int) $st['id'] ?>"
                                            aria-label="Оценка за контрольную неделю"
                                            title="Временно: без заполнения формы"
                                        >
                                            <option value=""<?= $quickGrade === null ? ' selected' : '' ?>>—</option>
                                            <?php foreach ([2, 3, 4, 5] as $qOpt): ?>
                                            <option value="<?= $qOpt ?>"<?= (int) $quickGrade === $qOpt ? ' selected' : '' ?>><?= $qOpt ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <?php endif; ?>
                                    <?php if ($isAttestationOnly): ?>
                                    <td data-manual-brs-period-cell><?= $row['display'] !== '' ? e($row['display']) : '—' ?></td>
                                    <?php else: ?>
                                    <?php
                                    $s1Filled = !empty($row['stage1_filled']);
                                    $s2Filled = !empty($row['stage2_filled']);
                                    $s1Text = $s1Filled && ($row['stage1_display'] ?? '') !== ''
                                        ? (string) $row['stage1_display']
                                        : '—';
                                    $s2Text = $s2Filled && ($row['stage2_display'] ?? '') !== ''
                                        ? (string) $row['stage2_display']
                                        : '—';
                                    ?>
                                    <td
                                        class="manual-brs-stage-cell<?= $s1Filled ? ' manual-brs-stage-cell--filled' : ' manual-brs-stage-cell--empty' ?>"
                                        data-manual-brs-stage1-cell
                                    ><?= e($s1Text) ?></td>
                                    <td
                                        class="manual-brs-stage-cell<?= $s2Filled ? ' manual-brs-stage-cell--filled' : ' manual-brs-stage-cell--empty' ?>"
                                        data-manual-brs-stage2-cell
                                    ><?= e($s2Text) ?></td>
                                    <?php endif; ?>
                                    <?php if ($showPa): ?>
                                    <td class="manual-brs-pa-cell" onclick="event.stopPropagation();">
                                        <input
                                            type="number"
                                            class="manual-brs-pa-input"
                                            data-manual-brs-pa
                                            data-student-id="<?= (int) $st['id'] ?>"
                                            min="0"
                                            max="100"
                                            step="1"
                                            inputmode="numeric"
                                            placeholder="—"
                                            value="<?= $row['pa_points'] !== null ? e(manual_brs_format_number((float) $row['pa_points'], 1)) : '' ?>"
                                            aria-label="Промежуточная аттестация, баллы 0–100"
                                            title="Баллы ПА 0–100. Ниже порога «3» шкалы БРС — итог семестра 2"
                                        >
                                    </td>
                                    <?php endif; ?>
                                    <td class="manual-brs-semester-cell" data-manual-brs-semester-cell><?= $row['semester_html'] ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="text-muted manual-brs-no-print">
                    Нажмите на строку студента, чтобы заполнить два этапа семестра.
                    Колонка «КН» — временно: оценка за контрольную неделю без формы (баллы = среднее диапазона шкалы).
                    Если поля 1 периода пустые, итог = среднее быстрой КН и баллов 2 периода;
                    если 1 период заполнен формой — среднее баллов 1 и 2 периодов. ПА без изменений.
                    Если за семестр вышла 2, итоговая оценка тоже 2.
                </p>
            <?php endif; ?>
        </section>

        <div class="modal" data-manual-brs-modal hidden>
            <div class="modal__backdrop" data-manual-brs-close></div>
            <div class="modal__dialog modal__dialog--wide" role="dialog" aria-modal="true" aria-labelledby="manual-brs-modal-title">
                <div class="modal__header">
                    <h2 id="manual-brs-modal-title">БРС · <span data-manual-brs-student-label></span></h2>
                    <button type="button" class="modal__close" data-manual-brs-close aria-label="Закрыть">&times;</button>
                </div>
                <form method="post" class="form" data-manual-brs-form>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_entry">
                    <input type="hidden" name="ajax" value="1">
                    <input type="hidden" name="student_id" value="" data-manual-brs-student-id>

                    <div class="manual-brs-stages">
                        <section class="manual-brs-stage" data-manual-brs-stage-block="1">
                            <h3 class="manual-brs-stage__title">
                                1 часть семестра
                                <span class="manual-brs-stage__badge" data-manual-brs-stage-badge="1">не заполнено</span>
                            </h3>
                            <div class="form__group">
                                <label for="mbrs_s1_current">Текущие отметки (2–5)</label>
                                <input type="text" id="mbrs_s1_current" name="stage1_current_marks"
                                       data-manual-brs-stage="1" data-manual-brs-field="current"
                                       placeholder="5453" inputmode="numeric" pattern="[2-5]*" autocomplete="off">
                                <p class="form__hint">Среднее: <strong data-manual-brs-stage-avg="1-current">—</strong></p>
                            </div>
                            <div class="form__group">
                                <label for="mbrs_s1_control">Контрольные работы (2–5)</label>
                                <input type="text" id="mbrs_s1_control" name="stage1_control_marks"
                                       data-manual-brs-stage="1" data-manual-brs-field="control"
                                       placeholder="45" inputmode="numeric" pattern="[2-5]*" autocomplete="off">
                                <p class="form__hint">Среднее: <strong data-manual-brs-stage-avg="1-control">—</strong></p>
                            </div>
                            <div class="form__row">
                                <div class="form__group">
                                    <label for="mbrs_s1_absent">Пропуски (Н)</label>
                                    <input type="number" id="mbrs_s1_absent" name="stage1_absent_count" min="0"
                                           max="<?= (int) $sheet['lessons_total'] ?>"
                                           value="0" data-manual-brs-stage="1" data-manual-brs-field="absent">
                                </div>
                                <div class="form__group">
                                    <label for="mbrs_s1_late">Опоздания</label>
                                    <input type="number" id="mbrs_s1_late" name="stage1_late_count" min="0"
                                           max="<?= (int) $sheet['lessons_total'] ?>"
                                           value="0" data-manual-brs-stage="1" data-manual-brs-field="late">
                                </div>
                                <div class="form__group">
                                    <label for="mbrs_s1_activity">Активность</label>
                                    <input type="number" id="mbrs_s1_activity" name="stage1_activity_count" min="0"
                                           max="<?= (int) $sheet['lessons_total'] ?>"
                                           value="0" data-manual-brs-stage="1" data-manual-brs-field="activity">
                                </div>
                            </div>
                        </section>

                        <section class="manual-brs-stage" data-manual-brs-stage-block="2">
                            <h3 class="manual-brs-stage__title">
                                2 часть семестра
                                <span class="manual-brs-stage__badge" data-manual-brs-stage-badge="2">не заполнено</span>
                            </h3>
                            <div class="form__group">
                                <label for="mbrs_s2_current">Текущие отметки (2–5)</label>
                                <input type="text" id="mbrs_s2_current" name="stage2_current_marks"
                                       data-manual-brs-stage="2" data-manual-brs-field="current"
                                       placeholder="5453" inputmode="numeric" pattern="[2-5]*" autocomplete="off">
                                <p class="form__hint">Среднее: <strong data-manual-brs-stage-avg="2-current">—</strong></p>
                            </div>
                            <div class="form__group">
                                <label for="mbrs_s2_control">Контрольные работы (2–5)</label>
                                <input type="text" id="mbrs_s2_control" name="stage2_control_marks"
                                       data-manual-brs-stage="2" data-manual-brs-field="control"
                                       placeholder="45" inputmode="numeric" pattern="[2-5]*" autocomplete="off">
                                <p class="form__hint">Среднее: <strong data-manual-brs-stage-avg="2-control">—</strong></p>
                            </div>
                            <div class="form__row">
                                <div class="form__group">
                                    <label for="mbrs_s2_absent">Пропуски (Н)</label>
                                    <input type="number" id="mbrs_s2_absent" name="stage2_absent_count" min="0"
                                           max="<?= (int) $sheet['lessons_total'] ?>"
                                           value="0" data-manual-brs-stage="2" data-manual-brs-field="absent">
                                </div>
                                <div class="form__group">
                                    <label for="mbrs_s2_late">Опоздания</label>
                                    <input type="number" id="mbrs_s2_late" name="stage2_late_count" min="0"
                                           max="<?= (int) $sheet['lessons_total'] ?>"
                                           value="0" data-manual-brs-stage="2" data-manual-brs-field="late">
                                </div>
                                <div class="form__group">
                                    <label for="mbrs_s2_activity">Активность</label>
                                    <input type="number" id="mbrs_s2_activity" name="stage2_activity_count" min="0"
                                           max="<?= (int) $sheet['lessons_total'] ?>"
                                           value="0" data-manual-brs-stage="2" data-manual-brs-field="activity">
                                </div>
                            </div>
                            <?php if ($showPa): ?>
                            <div class="form__group">
                                <label for="mbrs_pa">Промежуточная аттестация (ПА), баллы</label>
                                <input
                                    type="number"
                                    id="mbrs_pa"
                                    name="pa_points"
                                    min="0"
                                    max="100"
                                    step="1"
                                    inputmode="numeric"
                                    placeholder="0–100"
                                    data-manual-brs-pa-modal
                                >
                                <p class="form__hint">Итог семестра = среднее баллов семестра и ПА. Ниже порога «3» шкалы БРС — итог 2.</p>
                            </div>
                            <?php endif; ?>
                        </section>
                    </div>

                    <div class="form__group">
                        <label for="mbrs_semester_marks">Отметки по семестрам</label>
                        <input type="text" id="mbrs_semester_marks" name="semester_marks"
                               data-manual-brs-semester-marks
                               placeholder="543" inputmode="numeric" pattern="[2-5]*" autocomplete="off">
                        <p class="form__hint">Только 2–5. Если поле заполнено, итог семестра = среднее этих отметок (округление до целого). Любая 2 → итог 2. Если рассчитанный итог семестра уже 2, отметки его не повышают. Пустое поле — итог как раньше.</p>
                        <p class="form__hint">Итог: <strong data-manual-brs-semester-marks-avg>—</strong></p>
                    </div>

                    <div class="manual-brs-result" data-manual-brs-preview>
                        <div>Итог за семестр (оба этапа): <strong data-manual-brs-total>—</strong></div>
                        <div class="text-muted">
                            Среднее текущих: <strong data-manual-brs-current-avg>—</strong>
                            · контрольных: <strong data-manual-brs-control-avg>—</strong>
                        </div>
                        <div class="text-muted">Занятий в периоде: <span data-manual-brs-lessons-label><?= (int) $sheet['lessons_total'] ?></span></div>
                        <div class="alert alert--error manual-brs-two-notice" data-manual-brs-modal-two-notice hidden>
                            <span data-manual-brs-modal-two-text></span>
                        </div>
                    </div>

                    <div class="form__actions">
                        <button type="submit" class="btn btn--primary">Сохранить</button>
                        <button type="button" class="btn btn--ghost" data-manual-brs-close>Отмена</button>
                    </div>
                    <p class="text-muted" data-manual-brs-form-status></p>
                </form>
            </div>
        </div>

        <form method="post" hidden data-manual-brs-pa-form>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_pa">
            <input type="hidden" name="ajax" value="1">
            <input type="hidden" name="student_id" value="" data-manual-brs-pa-student>
            <input type="hidden" name="pa_points" value="" data-manual-brs-pa-value>
        </form>

        <?php /* TEMPORARY: быстрая оценка КН — удалить вместе с колонкой stage1_quick_grade */ ?>
        <form method="post" hidden data-manual-brs-stage1-quick-form>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_stage1_quick">
            <input type="hidden" name="ajax" value="1">
            <input type="hidden" name="student_id" value="" data-manual-brs-stage1-quick-student>
            <input type="hidden" name="stage1_quick_grade" value="" data-manual-brs-stage1-quick-value>
        </form>

        <script>
        window.MANUAL_BRS_CONFIG = <?= json_encode([
            'lessonsTotal' => (int) $sheet['lessons_total'],
            'brs' => $brsWeights,
            'currentPeriod' => $period,
        ], JSON_UNESCAPED_UNICODE) ?>;
        </script>
        <script src="<?= e(manual_brs_asset_url('manual_brs.js', $basePath)) ?>?v=20261229twocur"></script>

    <?php elseif ($selectedGroup !== null && $selectedParent !== null): ?>
        <section class="panel">
            <div class="panel__header panel__header--compact">
                <div>
                    <h2><?= e($selectedParent['subject_name']) ?></h2>
                    <?php $parentShowsPa = curriculum_item_has_attestation($selectedParent, $semester); ?>
                    <p class="text-muted">
                        Группа <?= e($selectedGroup['group_number']) ?>
                        · <?= $parentShowsPa ? 'выберите раздел или ПА' : 'выберите раздел' ?>
                        · <?= e($periodMeta['label']) ?>
                    </p>
                </div>
                <a href="<?= e($url(['group_id' => $groupId, 'period' => $period])) ?>" class="btn btn--ghost btn--sm">← К предметам</a>
            </div>
            <div class="journal-choice-grid">
                <?php if (empty($selectedParent['virtual_parent']) && $parentShowsPa): ?>
                <a
                    class="journal-choice"
                    href="<?= e($url([
                        'group_id' => $groupId,
                        'item_id' => (int) $selectedParent['curriculum_item_id'],
                        'period' => $period,
                    ])) ?>"
                >
                    <strong>ПА / итог</strong>
                    <span class="badge badge--role badge--semester-2">только ПА</span>
                    <span class="text-muted"><?= e(semester_label((string) ($selectedParent['semester'] ?? $semester))) ?></span>
                </a>
                <?php endif; ?>
                <?php foreach ($selectedParent['children'] as $part): ?>
                <a
                    class="journal-choice"
                    href="<?= e($url([
                        'group_id' => $groupId,
                        'item_id' => (int) $part['curriculum_item_id'],
                        'period' => $period,
                    ])) ?>"
                >
                    <strong><?= e($part['subject_name']) ?></strong>
                    <span class="badge badge--role">раздел</span>
                    <span class="text-muted"><?= e(semester_label((string) ($part['semester'] ?? $semester))) ?></span>
                    <?php $partTeachers = curriculum_format_teachers_label($part); ?>
                    <?php if ($partTeachers !== ''): ?>
                    <span class="journal-choice__meta">Преп.: <?= e($partTeachers) ?></span>
                    <?php endif; ?>
                </a>
                <?php endforeach; ?>
            </div>
        </section>
    <?php elseif ($selectedGroup !== null): ?>
        <section class="panel">
            <div class="panel__header panel__header--compact">
                <div>
                    <h2>Группа <?= e($selectedGroup['group_number']) ?></h2>
                    <p class="text-muted">Выберите предмет · <?= e($periodMeta['label']) ?></p>
                </div>
                <a href="<?= e($url(['period' => $period])) ?>" class="btn btn--ghost btn--sm">← К группам</a>
            </div>
            <?php if ($subjectTree === []): ?>
                <p class="text-muted">Нет предметов учебного плана на <?= e($periodMeta['semester_label']) ?>.</p>
            <?php else: ?>
                <div class="journal-choice-grid">
                    <?php foreach ($subjectTree as $subject): ?>
                        <?php
                        $children = $subject['children'] ?? [];
                        $hasParts = $children !== [];
                        $cardUrl = $hasParts
                            ? $url([
                                'group_id' => $groupId,
                                'parent_id' => (int) $subject['curriculum_item_id'],
                                'period' => $period,
                            ])
                            : $url([
                                'group_id' => $groupId,
                                'item_id' => (int) $subject['curriculum_item_id'],
                                'period' => $period,
                            ]);
                        ?>
                        <a class="journal-choice" href="<?= e($cardUrl) ?>">
                            <strong><?= e($subject['subject_name']) ?></strong>
                            <?php if ($hasParts): ?>
                                <span class="badge badge--role">разделы: <?= count($children) ?></span>
                            <?php endif; ?>
                            <span class="text-muted"><?= e(semester_label((string) ($subject['semester'] ?? $semester))) ?></span>
                            <?php if ($hasParts): ?>
                                <span class="journal-choice__meta">Открыть список разделов</span>
                            <?php else: ?>
                                <?php $subjectTeachers = curriculum_format_teachers_label($subject); ?>
                                <?php if ($subjectTeachers !== ''): ?>
                                <span class="journal-choice__meta">Преп.: <?= e($subjectTeachers) ?></span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <section class="panel">
            <h2>Выберите группу</h2>
            <?php if ($groups === []): ?>
                <p class="text-muted">Нет групп с учебным планом.</p>
            <?php else: ?>
                <div class="journal-choice-grid">
                    <?php foreach ($groups as $group): ?>
                        <a
                            class="journal-choice"
                            href="<?= e($url(['group_id' => (int) $group['group_id'], 'period' => $period])) ?>"
                        >
                            <strong><?= e($group['group_number']) ?></strong>
                            <span class="text-muted"><?= e($group['specialty_name'] ?? '') ?></span>
                            <span class="journal-choice__meta"><?= count($group['subjects'] ?? []) ?> предм.</span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../../../includes/footer.php'; ?>
