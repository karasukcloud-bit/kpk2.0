<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/students.php';
require_once __DIR__ . '/../includes/journal.php';
require_once __DIR__ . '/../includes/grading.php';
require_once __DIR__ . '/../includes/gradebook.php';
require_once __DIR__ . '/../includes/curriculum_composites.php';
require_once __DIR__ . '/../includes/curriculum_subgroups.php';

require_curator_panel();
ensure_curriculum_subgroups_schema();

$manualBrsActive = is_manual_brs_gradebook_active();
if ($manualBrsActive) {
    require_once __DIR__ . '/../modules/manual_brs/bootstrap.php';
    manual_brs_ensure_schema();
}

$ctx = resolve_curator_group_context(isset($_GET['group_id']) ? (int) $_GET['group_id'] : null);
$groups = $ctx['groups'];
$groupId = (int) $ctx['group_id'];
$group = $ctx['group'];
$error = $ctx['error'];

$activePeriod = get_active_gradebook_period();
$academicYear = $activePeriod['academic_year'];
$source = normalize_grades_source((string) ($_GET['source'] ?? ($manualBrsActive ? 'manual_brs' : 'journal')));
$isBrs = $source === 'manual_brs';
$period = $isBrs
    ? (isset($_GET['period'])
        ? manual_brs_normalize_period((int) $_GET['period'])
        : manual_brs_default_period_for_semester($activePeriod['semester']))
    : 0;
$semester = $isBrs ? manual_brs_semester_from_period($period) : (string) $activePeriod['semester'];
$periodMeta = $isBrs ? manual_brs_period_meta($period) : null;

$itemId = isset($_GET['item_id']) ? (int) $_GET['item_id'] : 0;
$parentId = isset($_GET['parent_id']) ? (int) $_GET['parent_id'] : 0;
$subgroupId = isset($_GET['subgroup_id']) ? (int) $_GET['subgroup_id'] : 0;

$subjects = [];
if ($group !== null) {
    foreach (get_journal_assignments_for_user(null, $academicYear, $semester) as $row) {
        if ((int) $row['group_id'] === $groupId) {
            $subjects[] = $row;
        }
    }
}
$subjectTree = $subjects !== [] ? group_journal_subjects_tree($subjects) : [];

$selectedParent = null;
if ($group !== null && $parentId > 0 && $itemId === 0) {
    foreach ($subjectTree as $node) {
        if ((int) ($node['curriculum_item_id'] ?? 0) === $parentId && ($node['children'] ?? []) !== []) {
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
if ($group !== null && $itemId > 0) {
    foreach ($subjects as $row) {
        if ((int) $row['curriculum_item_id'] === $itemId) {
            $assignment = $row;
            break;
        }
    }
    if ($assignment === null) {
        $error = 'Предмет не найден в учебном плане группы.';
        $itemId = 0;
    }
}

$url = static function (array $params = []) use ($groupId, $source, $period, $isBrs): string {
    $base = [
        'group_id' => $groupId > 0 ? $groupId : null,
        'source' => $isBrs ? 'manual_brs' : 'journal',
        'period' => $isBrs ? $period : null,
        'item_id' => null,
        'parent_id' => null,
        'subgroup_id' => null,
    ];
    foreach ($params as $key => $value) {
        $base[$key] = $value;
    }
    $query = array_filter($base, static fn ($value) => $value !== null && $value !== '' && $value !== 0);

    return 'journal.php' . ($query !== [] ? '?' . http_build_query($query) : '');
};

$students = $group !== null ? get_students_by_group($groupId) : [];
$subgroups = [];
$subgroupMap = [];
$subgroupNames = [];
$rootId = 0;
if ($assignment !== null) {
    $rootId = curriculum_subgroup_root_item_id($assignment);
    if (curriculum_item_has_subgroups($rootId)) {
        $subgroups = get_curriculum_subgroups($rootId);
        $subgroupMap = get_curriculum_item_student_subgroup_map($rootId);
        foreach ($subgroups as $sg) {
            $subgroupNames[(int) $sg['id']] = (string) $sg['name'];
        }
        $validSg = false;
        foreach ($subgroups as $sg) {
            if ((int) $sg['id'] === $subgroupId) {
                $validSg = true;
                break;
            }
        }
        if (!$validSg) {
            $subgroupId = 0;
        }
        if ($subgroupId > 0) {
            $allowed = array_fill_keys(get_curriculum_subgroup_student_ids($subgroupId), true);
            $students = array_values(array_filter(
                $students,
                static fn (array $student): bool => isset($allowed[(int) $student['id']])
            ));
        }
    } else {
        $subgroupId = 0;
    }
}

$journalMode = (string) ($assignment['journal_mode'] ?? 'full');
$isAttestationOnly = $assignment !== null && $journalMode === 'attestation_only';
$isJournalPart = $assignment !== null && (int) ($assignment['parent_item_id'] ?? 0) > 0;
$showPa = $assignment !== null && curriculum_item_has_attestation($assignment, $semester);

if ($assignment !== null && $isAttestationOnly && !$showPa) {
    header('Location: ' . $url(['parent_id' => $itemId, 'item_id' => null]));
    exit;
}

$lessons = [];
$grades = [];
$totals = [];
$compositeJournal = null;
$paLesson = null;
$sheet = null;
$rows = [];
$gradingConfig = get_grading_config();
$isJournalBrs = $gradingConfig['system'] === 'brs';

if ($assignment !== null && !$isBrs) {
    if ($isAttestationOnly && $showPa) {
        foreach (get_journal_lessons($itemId) as $lesson) {
            if ((string) ($lesson['grade_type'] ?? '') === 'attestation') {
                $paLesson = $lesson;
                break;
            }
        }
        $compositeJournal = build_composite_parent_journal_rows($itemId, $students, $paLesson, $semester);
    } else {
        $lessons = get_journal_lessons($itemId);
        $grades = get_journal_grades($itemId);
        $totals = build_journal_totals(
            $students,
            $lessons,
            $grades,
            $gradingConfig,
            curriculum_item_is_pass_mode($assignment, $semester)
        );
    }
}

if ($assignment !== null && $isBrs) {
    $stmt = db()->prepare(
        'SELECT * FROM manual_brs_sheets
         WHERE academic_year = ? AND period = ? AND curriculum_item_id = ?
         LIMIT 1'
    );
    $stmt->execute([$academicYear, $period, $itemId]);
    $sheet = $stmt->fetch() ?: ['id' => 0, 'lessons_total' => 0];
    $entries = ((int) ($sheet['id'] ?? 0) > 0)
        ? manual_brs_get_entries_map((int) $sheet['id'])
        : [];
    $rows = manual_brs_build_student_rows(
        $students,
        $entries,
        $academicYear,
        $itemId,
        $period,
        (int) ($sheet['lessons_total'] ?? 0)
    );
}

$studentSubgroupLabel = static function (int $studentId) use ($subgroups, $subgroupId, $subgroupMap, $subgroupNames): string {
    if ($subgroups === [] || $subgroupId > 0) {
        return '';
    }
    $sgId = (int) ($subgroupMap[$studentId] ?? 0);

    return $sgId > 0 ? (string) ($subgroupNames[$sgId] ?? '') : 'без подгруппы';
};

$pageTitle = 'Журнал группы — Панель куратора';
$showHeader = true;
$basePath = '../';
$currentCuratorTab = 'journal';
$curatorGroupId = $groupId;
$curatorGroups = $groups;
$curatorGroupPreserveParams = $isBrs
    ? ['source' => 'manual_brs', 'period' => $period]
    : ['source' => 'journal'];
require __DIR__ . '/../includes/header.php';
?>

<div class="dashboard dashboard--wide curator-page">
    <?php
    $curatorPageTitle = 'Журнал группы';
    $curatorPageSubtitle = $group
        ? ('Группа ' . (string) $group['number'] . ' · ' . $academicYear . ' · ' . semester_label($semester) . ' · только просмотр')
        : 'Журнал группы';
    $curatorPageIcon = 'grades';
    require __DIR__ . '/../includes/curator_page_hero.php';
    ?>

    <section class="panel">
        <?php if ($error): ?>
            <div class="alert alert--error"><?= e($error) ?></div>
        <?php endif; ?>

        <?php if ($groups === []): ?>
            <p class="text-muted">Вам ещё не назначена группа.</p>
        <?php elseif ($group === null): ?>
            <p class="text-muted">Выберите группу, чтобы открыть журнал.</p>
        <?php else: ?>
            <?php if ($manualBrsActive): ?>
            <div class="curator-journal-source">
                <a href="<?= e($url(['source' => 'journal', 'period' => null, 'item_id' => $itemId ?: null, 'parent_id' => $parentId ?: null])) ?>"
                   class="btn btn--sm <?= !$isBrs ? 'btn--primary' : 'btn--ghost' ?>">Электронный журнал</a>
                <a href="<?= e($url(['source' => 'manual_brs', 'item_id' => $itemId ?: null, 'parent_id' => $parentId ?: null])) ?>"
                   class="btn btn--sm <?= $isBrs ? 'btn--primary' : 'btn--ghost' ?>">Ручное БРС</a>
            </div>
            <?php endif; ?>

            <?php if ($isBrs): ?>
            <form method="get" class="form form--inline curator-journal-period">
                <input type="hidden" name="group_id" value="<?= $groupId ?>">
                <input type="hidden" name="source" value="manual_brs">
                <?php if ($itemId > 0): ?><input type="hidden" name="item_id" value="<?= $itemId ?>"><?php endif; ?>
                <?php if ($parentId > 0): ?><input type="hidden" name="parent_id" value="<?= $parentId ?>"><?php endif; ?>
                <?php if ($subgroupId > 0): ?><input type="hidden" name="subgroup_id" value="<?= $subgroupId ?>"><?php endif; ?>
                <div class="form__group">
                    <label for="curator_brs_period">Семестр</label>
                    <select id="curator_brs_period" name="period" onchange="this.form.submit()">
                        <?= manual_brs_render_period_options($period) ?>
                    </select>
                </div>
            </form>
            <link rel="stylesheet" href="<?= e(manual_brs_asset_url('manual_brs.css', $basePath)) ?>">
            <?php endif; ?>

            <?php if ($assignment !== null): ?>
                <?php
                $backParentId = (int) ($assignment['parent_item_id'] ?? 0);
                if ($backParentId <= 0 && $isAttestationOnly) {
                    $backParentId = $itemId;
                }
                $backHref = $backParentId > 0
                    ? $url(['parent_id' => $backParentId, 'item_id' => null, 'subgroup_id' => null])
                    : $url(['item_id' => null, 'parent_id' => null, 'subgroup_id' => null]);
                ?>
                <div class="panel__header panel__header--compact">
                    <div>
                        <h2><?= e((string) ($assignment['subject_name'] ?? 'Предмет')) ?></h2>
                        <p class="text-muted">
                            Группа <?= e((string) $group['number']) ?>
                            · <?= e($isBrs && $periodMeta ? (string) $periodMeta['label'] : semester_label($semester)) ?>
                            <?php if ($isAttestationOnly): ?> · только ПА<?php elseif ($isJournalPart): ?> · раздел<?php endif; ?>
                            · только просмотр
                        </p>
                    </div>
                    <a href="<?= e($backHref) ?>" class="btn btn--ghost btn--sm">
                        ← <?= $backParentId > 0 && !$isAttestationOnly ? 'К разделам' : 'К предметам' ?>
                    </a>
                </div>

                <?php if ($subgroups !== []): ?>
                <nav class="journal-subtabs">
                    <a href="<?= e($url(['item_id' => $itemId, 'subgroup_id' => null])) ?>"
                       class="journal-subtabs__item<?= $subgroupId === 0 ? ' journal-subtabs__item--active' : '' ?>">Все подгруппы</a>
                    <?php foreach ($subgroups as $sg): ?>
                    <a href="<?= e($url(['item_id' => $itemId, 'subgroup_id' => (int) $sg['id']])) ?>"
                       class="journal-subtabs__item<?= $subgroupId === (int) $sg['id'] ? ' journal-subtabs__item--active' : '' ?>">
                        <?= e((string) $sg['name']) ?>
                        <?php if (!empty($sg['teacher_name'])): ?>
                            · <?= e((string) $sg['teacher_name']) ?>
                        <?php endif; ?>
                    </a>
                    <?php endforeach; ?>
                </nav>
                <?php endif; ?>

                <?php if ($isBrs): ?>
                    <?php if (!$isAttestationOnly): ?>
                    <p class="text-muted">Занятий в периоде: <?= (int) ($sheet['lessons_total'] ?? 0) ?></p>
                    <?php endif; ?>
                    <?php if ($rows === []): ?>
                        <p class="text-muted">Нет студентов для просмотра.</p>
                    <?php else: ?>
                    <div class="table-wrap">
                        <table class="table manual-brs-table">
                            <thead>
                                <tr>
                                    <th>№</th>
                                    <th>Студент</th>
                                    <?php if (!$isAttestationOnly): ?><th>КН</th><?php endif; ?>
                                    <?php if ($isAttestationOnly): ?>
                                    <th>Разделы</th>
                                    <?php else: ?>
                                    <th>1 период</th>
                                    <th>2 период</th>
                                    <?php endif; ?>
                                    <?php if ($showPa): ?><th>ПА</th><?php endif; ?>
                                    <th>Итог семестра</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $index => $row): ?>
                                <?php
                                $st = $row['student'];
                                $sgLabel = $studentSubgroupLabel((int) $st['id']);
                                $s1Filled = !empty($row['stage1_filled']);
                                $s2Filled = !empty($row['stage2_filled']);
                                ?>
                                <tr>
                                    <td><?= $index + 1 ?></td>
                                    <td>
                                        <strong><?= e((string) $st['full_name']) ?></strong>
                                        <?php if ($sgLabel !== ''): ?>
                                        <span class="curator-journal-subgroup"><?= e($sgLabel) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <?php if (!$isAttestationOnly): ?>
                                    <td><?= $row['stage1_quick_grade'] !== null ? (int) $row['stage1_quick_grade'] : '—' ?></td>
                                    <?php endif; ?>
                                    <?php if ($isAttestationOnly): ?>
                                    <td><?= ($row['display'] ?? '') !== '' ? e((string) $row['display']) : '—' ?></td>
                                    <?php else: ?>
                                    <td><?= e($s1Filled && ($row['stage1_display'] ?? '') !== '' ? (string) $row['stage1_display'] : '—') ?></td>
                                    <td><?= e($s2Filled && ($row['stage2_display'] ?? '') !== '' ? (string) $row['stage2_display'] : '—') ?></td>
                                    <?php endif; ?>
                                    <?php if ($showPa): ?>
                                    <td><?= $row['pa_points'] !== null ? e(manual_brs_format_number((float) $row['pa_points'], 1)) : '—' ?></td>
                                    <?php endif; ?>
                                    <td class="manual-brs-semester-cell"><?= $row['semester_html'] ?></td>
                                </tr>
                                <?php if (!$isAttestationOnly): ?>
                                <tr>
                                    <td></td>
                                    <td colspan="<?= 4 + ($showPa ? 1 : 0) + 1 ?>">
                                        <?php
                                        $s1 = $row['stages'][1] ?? [];
                                        $s2 = $row['stages'][2] ?? [];
                                        ?>
                                        <details>
                                            <summary>Подробности</summary>
                                            <p class="text-muted">
                                                1 часть: текущие <?= e((string) (($s1['current_input'] ?? '') !== '' ? $s1['current_input'] : '—')) ?>
                                                · контрольные <?= e((string) (($s1['control_input'] ?? '') !== '' ? $s1['control_input'] : '—')) ?>
                                                · Н <?= (int) ($s1['absent_count'] ?? 0) ?>
                                                · О <?= (int) ($s1['late_count'] ?? 0) ?>
                                                · А <?= (int) ($s1['activity_count'] ?? 0) ?>
                                            </p>
                                            <p class="text-muted">
                                                2 часть: текущие <?= e((string) (($s2['current_input'] ?? '') !== '' ? $s2['current_input'] : '—')) ?>
                                                · контрольные <?= e((string) (($s2['control_input'] ?? '') !== '' ? $s2['control_input'] : '—')) ?>
                                                · Н <?= (int) ($s2['absent_count'] ?? 0) ?>
                                                · О <?= (int) ($s2['late_count'] ?? 0) ?>
                                                · А <?= (int) ($s2['activity_count'] ?? 0) ?>
                                            </p>
                                        </details>
                                    </td>
                                </tr>
                                <?php endif; ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>

                <?php elseif ($isAttestationOnly && $compositeJournal !== null): ?>
                    <?php if ($students === []): ?>
                        <p class="text-muted">Нет студентов для просмотра.</p>
                    <?php else: ?>
                    <div class="table-wrap journal-table-wrap">
                        <table class="table journal-table journal-table--composite">
                            <thead>
                                <tr>
                                    <th class="journal-table__student-col">Студенты</th>
                                    <?php foreach ($compositeJournal['children'] as $child): ?>
                                    <th class="journal-table__lesson-col"><?= e((string) $child['subject_name']) ?></th>
                                    <?php endforeach; ?>
                                    <th class="journal-table__total-col">Разделы</th>
                                    <th class="journal-table__lesson-col">ПА</th>
                                    <th class="journal-table__total-col">Итог</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($compositeJournal['rows'] as $rowIndex => $row): ?>
                                <?php $sgLabel = $studentSubgroupLabel((int) $row['student_id']); ?>
                                <tr class="<?= $rowIndex % 2 === 1 ? 'journal-row--alt' : '' ?>">
                                    <td class="journal-table__student-col">
                                        <span class="journal-student-name"><?= e(person_last_first_name((string) $row['student']['full_name'])) ?></span>
                                        <?php if ($sgLabel !== ''): ?>
                                        <span class="curator-journal-subgroup"><?= e($sgLabel) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <?php foreach ($row['parts'] as $part): ?>
                                    <td class="journal-table__cell journal-table__cell--readonly">
                                        <?= $part['grade'] !== null ? e((string) (int) $part['grade']) : '—' ?>
                                    </td>
                                    <?php endforeach; ?>
                                    <td class="journal-table__total-col">
                                        <?= $row['base_grade'] !== null ? e((string) (int) $row['base_grade']) : '—' ?>
                                    </td>
                                    <td class="journal-table__cell journal-table__cell--readonly">
                                        <?= e(render_journal_mark_label((string) $row['pa_mark'])) ?>
                                    </td>
                                    <td class="journal-table__total-col">
                                        <?php
                                        $final = $row['final_grade'];
                                        echo $final !== null
                                            ? '<span class="journal-total journal-total--grade-' . (int) $final . '">' . (int) $final . '</span>'
                                            : '<span class="text-muted">—</span>';
                                        ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>

                <?php elseif ($students === []): ?>
                    <p class="text-muted">Нет студентов для просмотра.</p>
                <?php elseif ($lessons === []): ?>
                    <p class="text-muted">По этому предмету пока нет занятий в журнале.</p>
                <?php else: ?>
                    <div class="table-wrap journal-table-wrap">
                        <table class="table journal-table journal-table--readonly">
                            <thead>
                                <tr>
                                    <th class="journal-table__student-col">Студенты</th>
                                    <?php foreach ($lessons as $index => $lesson): ?>
                                    <?php $gradeType = (string) ($lesson['grade_type'] ?? 'current'); ?>
                                    <th class="journal-table__lesson-col journal-table__lesson-col--<?= e($gradeType) ?><?= $index % 2 === 1 ? ' journal-table__lesson-col--alt' : '' ?>">
                                        <div class="journal-lesson-head">
                                            <div class="journal-lesson-meta">
                                                <span class="journal-lesson-date"><?= e(format_journal_date((string) $lesson['lesson_date'])) ?></span>
                                                <span class="journal-lesson-type journal-lesson-type--<?= e($gradeType) ?>"
                                                      title="<?= e(journal_grade_type_label($gradeType)) ?>"><?= e(journal_grade_type_short($gradeType)) ?></span>
                                            </div>
                                            <?php $lessonNote = trim((string) ($lesson['note'] ?? '')); ?>
                                            <?php if ($lessonNote !== ''): ?>
                                            <span class="journal-lesson-note" title="<?= e($lessonNote) ?>"><?= e($lessonNote) ?></span>
                                            <?php endif; ?>
                                            <?php if (!empty($lesson['topic_title'])): ?>
                                            <span class="journal-lesson-topic" title="<?= e((string) $lesson['topic_title']) ?>"><?= e((string) $lesson['topic_title']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </th>
                                    <?php endforeach; ?>
                                    <th class="journal-table__total-col">
                                        <?php if ($isJournalBrs): ?>
                                        <span class="journal-total-head">
                                            <span class="journal-total-head__main">Оценка</span>
                                            <span class="journal-total-head__sub">баллы</span>
                                        </span>
                                        <?php else: ?>
                                        Итого
                                        <?php endif; ?>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($students as $rowIndex => $student): ?>
                                <?php
                                $studentId = (int) $student['id'];
                                $sgLabel = $studentSubgroupLabel($studentId);
                                ?>
                                <tr class="<?= $rowIndex % 2 === 1 ? 'journal-row--alt' : '' ?>">
                                    <td class="journal-table__student-col">
                                        <span class="journal-student-name"><?= e(person_last_first_name((string) $student['full_name'])) ?></span>
                                        <?php if ($sgLabel !== ''): ?>
                                        <span class="curator-journal-subgroup"><?= e($sgLabel) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <?php foreach ($lessons as $index => $lesson): ?>
                                    <?php
                                    $lessonId = (int) $lesson['id'];
                                    $gradeType = (string) ($lesson['grade_type'] ?? 'current');
                                    $entry = $grades[$studentId][$lessonId] ?? empty_journal_entry();
                                    $mark = (string) ($entry['mark'] ?? '');
                                    ?>
                                    <td class="journal-table__cell journal-table__cell--readonly<?= $index % 2 === 1 ? ' journal-table__cell--alt' : '' ?><?= is_journal_weighted_control_type($gradeType) ? ' journal-table__cell--' . e($gradeType) : '' ?>">
                                        <?= e(render_journal_mark_label($mark)) ?>
                                        <?php if (!empty($entry['activity'])): ?><span class="text-muted"> А</span><?php endif; ?>
                                        <?php if (!empty($entry['late'])): ?><span class="text-muted"> О</span><?php endif; ?>
                                    </td>
                                    <?php endforeach; ?>
                                    <td class="journal-table__total-col">
                                        <?php
                                        $total = $totals[$studentId] ?? null;
                                        echo is_array($total) ? ($total['html'] ?? '—') : '—';
                                        ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

            <?php elseif ($selectedParent !== null): ?>
                <?php $parentShowsPa = curriculum_item_has_attestation($selectedParent, $semester); ?>
                <div class="panel__header panel__header--compact">
                    <div>
                        <h2><?= e((string) $selectedParent['subject_name']) ?></h2>
                        <p class="text-muted">
                            Группа <?= e((string) $group['number']) ?>
                            · <?= $parentShowsPa ? 'выберите раздел или ПА' : 'выберите раздел' ?>
                        </p>
                    </div>
                    <a href="<?= e($url(['parent_id' => null])) ?>" class="btn btn--ghost btn--sm">← К предметам</a>
                </div>
                <div class="journal-choice-grid">
                    <?php if (empty($selectedParent['virtual_parent']) && $parentShowsPa): ?>
                    <a class="journal-choice" href="<?= e($url(['item_id' => (int) $selectedParent['curriculum_item_id'], 'parent_id' => null])) ?>">
                        <?= render_journal_choice_icon('journal') ?>
                        <strong>ПА / итог</strong>
                        <span class="badge badge--role badge--semester-2">только ПА</span>
                    </a>
                    <?php endif; ?>
                    <?php foreach ($selectedParent['children'] as $part): ?>
                    <a class="journal-choice" href="<?= e($url(['item_id' => (int) $part['curriculum_item_id'], 'parent_id' => null])) ?>">
                        <?= render_journal_choice_icon('journal') ?>
                        <strong><?= e((string) $part['subject_name']) ?></strong>
                        <span class="badge badge--role">раздел</span>
                        <?php $partTeachers = curriculum_format_teachers_label($part); ?>
                        <?php if ($partTeachers !== ''): ?>
                        <span class="journal-choice__meta">Преп.: <?= e($partTeachers) ?></span>
                        <?php endif; ?>
                    </a>
                    <?php endforeach; ?>
                </div>

            <?php else: ?>
                <div class="panel__header panel__header--compact">
                    <h2>Предметы группы <?= e((string) $group['number']) ?></h2>
                </div>
                <?php if ($subjectTree === []): ?>
                    <p class="text-muted">В этом семестре для группы нет предметов учебного плана.</p>
                <?php else: ?>
                    <div class="journal-choice-grid">
                        <?php foreach ($subjectTree as $subject): ?>
                        <?php
                        $children = $subject['children'] ?? [];
                        $hasParts = $children !== [];
                        $rootForCard = (int) ($subject['curriculum_item_id'] ?? 0);
                        $cardHasSg = !$hasParts && $rootForCard > 0
                            && curriculum_item_has_subgroups(curriculum_subgroup_root_item_id($subject));
                        $cardUrl = $hasParts
                            ? $url(['parent_id' => $rootForCard])
                            : $url(['item_id' => $rootForCard]);
                        ?>
                        <a href="<?= e($cardUrl) ?>" class="journal-choice">
                            <?= render_journal_choice_icon('journal') ?>
                            <strong><?= e((string) $subject['subject_name']) ?></strong>
                            <?php if ($hasParts): ?>
                                <span class="badge badge--role">разделы: <?= count($children) ?></span>
                                <span class="journal-choice__meta">Открыть список разделов</span>
                            <?php else: ?>
                                <?php $teachersLabel = curriculum_format_teachers_label($subject); ?>
                                <?php if ($teachersLabel !== ''): ?>
                                    <span class="journal-choice__meta">Преп.: <?= e($teachersLabel) ?></span>
                                <?php endif; ?>
                                <?php if ($cardHasSg): ?>
                                    <span class="badge badge--role">подгруппы</span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
