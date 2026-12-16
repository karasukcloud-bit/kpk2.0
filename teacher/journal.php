<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/students.php';
require_once __DIR__ . '/../includes/journal.php';
require_once __DIR__ . '/../includes/curriculum_composites.php';
require_once __DIR__ . '/../includes/curriculum_subgroups.php';

require_teacher_panel();

$user = current_user();
$period = get_active_gradebook_period();
$year = $period['academic_year'];
$semester = $period['semester'];
$assignments = get_journal_assignments_for_user(null, $year, $semester);
$groups = get_journal_groups($year, $semester);
$teacherUserId = (int) ($user['id'] ?? 0);

$groupId = isset($_GET['group_id']) ? (int) $_GET['group_id'] : 0;
$itemId = isset($_GET['item_id']) ? (int) $_GET['item_id'] : 0;
$parentId = isset($_GET['parent_id']) ? (int) $_GET['parent_id'] : 0;
$tabParam = (string) ($_GET['tab'] ?? 'journal');
if ($tabParam === 'material') {
    $activeTab = 'material';
} elseif ($tabParam === 'ktp') {
    $activeTab = 'ktp';
} else {
    $activeTab = 'journal';
}
$error = null;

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
        $error = 'Предмет не найден или недоступен в текущем семестре.';
        $itemId = 0;
    }
}

if ($itemId > 0 && $groupId === 0 && $assignment === null) {
    foreach ($assignments as $row) {
        if ((int) $row['curriculum_item_id'] === $itemId) {
            $assignment = $row;
            $groupId = (int) $row['group_id'];
            foreach ($groups as $group) {
                if ((int) $group['group_id'] === $groupId) {
                    $selectedGroup = $group;
                    break;
                }
            }
            break;
        }
    }
}

$journalUrl = static function (array $params = []): string {
    $query = array_filter($params, static function ($value) {
        return $value !== null && $value !== '' && $value !== 0;
    });

    return 'journal.php' . ($query !== [] ? '?' . http_build_query($query) : '');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $assignment !== null) {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Ошибка безопасности. Обновите страницу и попробуйте снова.';
    } else {
        $action = $_POST['action'] ?? '';
        $postJournalMode = (string) ($assignment['journal_mode'] ?? 'full');

        if ($postJournalMode === 'attestation_only'
            && in_array($action, ['add_lesson', 'update_lesson', 'delete_lesson'], true)
        ) {
            $result = [
                'success' => false,
                'error' => 'У дисциплины с разделами даты занятий не добавляются. Выставляется только ПА.',
            ];
        } elseif ($action === 'add_lesson') {
            $result = add_journal_lesson(
                $itemId,
                (string) ($_POST['lesson_date'] ?? ''),
                (int) ($_POST['ktp_topic_id'] ?? 0) ?: null,
                (string) ($_POST['grade_type'] ?? 'current'),
                (string) ($_POST['note'] ?? '')
            );
        } elseif ($action === 'update_lesson') {
            $result = update_journal_lesson(
                (int) ($_POST['lesson_id'] ?? 0),
                (string) ($_POST['lesson_date'] ?? ''),
                (int) ($_POST['ktp_topic_id'] ?? 0) ?: null,
                (string) ($_POST['grade_type'] ?? 'current'),
                (string) ($_POST['note'] ?? '')
            );
        } elseif ($action === 'delete_lesson') {
            $result = delete_journal_lesson((int) ($_POST['lesson_id'] ?? 0));
        } else {
            $result = ['success' => false, 'error' => 'Неизвестное действие.'];
        }

        if ($result['success']) {
            if ($action === 'add_lesson') {
                $successMessage = 'Дата добавлена в журнал.';
            } elseif ($action === 'update_lesson') {
                $successMessage = 'Столбец обновлён.';
            } elseif ($action === 'delete_lesson') {
                $successMessage = 'Столбец удалён.';
            } else {
                $successMessage = 'Изменения сохранены.';
            }
            flash_set('success', $successMessage);
            $redirectParams = [
                'group_id' => $groupId,
                'item_id' => $itemId,
                'tab' => $activeTab,
            ];
            if ($action === 'add_lesson' && !empty($result['lesson_id'])) {
                $redirectParams['focus_lesson'] = (int) $result['lesson_id'];
            }
            header('Location: ' . $journalUrl($redirectParams));
            exit;
        }

        $error = $result['error'];
    }
}

$students = $assignment ? get_students_by_group((int) $assignment['group_id']) : [];
$journalSubgroup = null;
$journalSubgroupBlocked = false;
if ($assignment !== null && $teacherUserId > 0) {
    $rootId = curriculum_subgroup_root_item_id($assignment);
    if (curriculum_item_has_subgroups($rootId)) {
        $journalSubgroup = get_teacher_curriculum_subgroup($rootId, $teacherUserId);
        if ($journalSubgroup === null) {
            $journalSubgroupBlocked = true;
            $students = [];
        } else {
            $students = filter_students_for_curriculum_teacher(
                $students,
                $rootId,
                $teacherUserId
            );
        }
    }
}
$lessons = $assignment ? get_journal_lessons($itemId) : [];
$grades = $assignment ? get_journal_grades($itemId) : [];
$journalIsPass = $assignment ? curriculum_item_is_pass_mode($assignment, $semester) : false;
$totals = $assignment ? build_journal_totals($students, $lessons, $grades, null, $journalIsPass) : [];
$ktpProgress = $assignment ? get_ktp_topics_with_progress($itemId) : [];
$journalItem = $itemId > 0 ? get_curriculum_item_by_id($itemId) : null;
$isProfessionality = curriculum_item_is_professionality($journalItem);
$defaultTopicId = $assignment ? get_next_ktp_topic_id($itemId, $lessons) : null;
$coveredSummary = $assignment ? build_covered_material_summary($lessons) : null;
$gradingConfig = get_grading_config();
$isBrs = $gradingConfig['system'] === 'brs';
$journalMode = (string) ($assignment['journal_mode'] ?? 'full');
$isAttestationOnly = $journalMode === 'attestation_only';
$isJournalPart = (int) ($assignment['parent_item_id'] ?? 0) > 0;
$compositeJournal = null;
$paLesson = null;
$showPa = $assignment !== null && curriculum_item_has_attestation($assignment, $semester);
if (
    $assignment !== null
    && $isAttestationOnly
    && !$showPa
) {
    header('Location: ' . $journalUrl([
        'group_id' => $groupId,
        'parent_id' => $itemId,
    ]));
    exit;
}
if ($isAttestationOnly && $assignment !== null && $showPa) {
    $activeTab = 'journal';
    $paLesson = ensure_composite_parent_pa_lesson($itemId);
    $lessons = $paLesson !== null ? [$paLesson] : [];
    $grades = get_journal_grades($itemId);
    $compositeJournal = build_composite_parent_journal_rows(
        $itemId,
        $students,
        $paLesson,
        $semester
    );
}
$success = flash_get('success');
$focusLessonId = isset($_GET['focus_lesson']) ? (int) $_GET['focus_lesson'] : 0;

$pageTitle = 'Электронный журнал — Панель преподавателя';
$showHeader = true;
$basePath = '../';
$currentTeacherTab = 'journal';
require __DIR__ . '/../includes/header.php';
?>

<div class="dashboard dashboard--wide">
    <section class="panel">
        <div class="panel__header">
            <div>
                <h1>Панель преподавателя</h1>
                <p class="text-muted">Электронный журнал по всем предметам учебного плана (в том числе при замещении)</p>
            </div>
        </div>
        <?php require __DIR__ . '/../includes/teacher_nav.php'; ?>
    </section>

    <section class="panel">
        <?php if ($success): ?>
            <div class="alert alert--success"><?= e($success) ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert--error"><?= e($error) ?></div>
        <?php endif; ?>

        <p class="text-muted">
            Учебный год <?= e($year) ?> · <?= e(semester_label($semester)) ?>
        </p>

        <?php if ($groups === []): ?>
            <p class="text-muted">
                В системе пока нет групп.
                Добавьте их в админ-панели во вкладке «Информация».
            </p>
        <?php elseif ($assignment !== null): ?>
            <div class="journal-step">
                <div class="panel__header panel__header--compact">
                    <h2><?= e($assignment['subject_name']) ?></h2>
                    <div class="journal-back-actions">
                        <?php
                        $backParentId = (int) ($assignment['parent_item_id'] ?? 0);
                        if ($backParentId <= 0 && $isAttestationOnly) {
                            $backParentId = $itemId;
                        }
                        $backSubjectsUrl = $backParentId > 0
                            ? $journalUrl(['group_id' => $groupId, 'parent_id' => $backParentId])
                            : $journalUrl(['group_id' => $groupId]);
                        ?>
                        <a
                            href="<?= e($backSubjectsUrl) ?>"
                            class="btn btn--ghost btn--sm"
                        >← <?= $backParentId > 0 && !$isAttestationOnly ? 'К разделам' : 'К предметам' ?></a>
                        <a href="<?= e($journalUrl()) ?>" class="btn btn--ghost btn--sm">← К группам</a>
                    </div>
                </div>

                <div class="journal-meta">
                    <div class="journal-meta__main">
                        <span class="journal-meta__group"><?= e($assignment['group_number']) ?></span>
                        <span class="journal-meta__subject"><?= e($assignment['subject_name']) ?></span>
                        <?php if ($isAttestationOnly): ?>
                            <span class="badge badge--role badge--semester-2">только ПА</span>
                        <?php elseif ($isJournalPart && !empty($assignment['parent_subject_name'])): ?>
                            <span class="badge badge--role">раздел: <?= e((string) $assignment['parent_subject_name']) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="journal-meta__side">
                        <span><?= e(semester_label($assignment['semester'])) ?></span>
                        <span><?= count($students) ?> студ.</span>
                        <?php if ($isAttestationOnly): ?>
                            <span><?= count($compositeJournal['children'] ?? []) ?> разд.</span>
                        <?php else: ?>
                            <span><?= count($lessons) ?> зан.</span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($isAttestationOnly): ?>
                    <p class="text-muted">
                        Итог = оценки внутренних разделов
                        (любая 2 → 2, иначе среднее) и ПА по этой дисциплине.
                        Текущие занятия ведутся только в журналах разделов.
                    </p>
                <?php elseif ($isJournalPart): ?>
                    <p class="text-muted">
                        Раздел составной дисциплины. ПА выставляется в журнале родителя
                        <?php if (!empty($assignment['parent_subject_name'])): ?>
                            «<?= e((string) $assignment['parent_subject_name']) ?>»
                        <?php endif; ?>.
                    </p>
                <?php endif; ?>
                <?php if ($journalSubgroup !== null): ?>
                    <p class="text-muted">
                        Подгруппа «<?= e((string) $journalSubgroup['name']) ?>» —
                        в журнале только ваши студенты (<?= count($students) ?>).
                        <a href="subgroup_roster.php?item_id=<?= (int) $itemId ?>&group_id=<?= (int) $groupId ?>&from=journal">
                            Состав подгруппы
                        </a>
                    </p>
                <?php elseif ($journalSubgroupBlocked): ?>
                    <p class="alert alert--error">
                        У предмета настроены подгруппы, но вы в них не назначены.
                        Обратитесь к завучу — иначе выставлять оценки нельзя.
                    </p>
                <?php endif; ?>

                <?php if (!$isAttestationOnly): ?>
                <nav class="journal-subtabs">
                    <a
                        href="<?= e($journalUrl(['group_id' => $groupId, 'item_id' => $itemId, 'tab' => 'journal'])) ?>"
                        class="journal-subtabs__item<?= $activeTab === 'journal' ? ' journal-subtabs__item--active' : '' ?>"
                    >Журнал</a>
                    <a
                        href="<?= e($journalUrl(['group_id' => $groupId, 'item_id' => $itemId, 'tab' => 'material'])) ?>"
                        class="journal-subtabs__item<?= $activeTab === 'material' ? ' journal-subtabs__item--active' : '' ?>"
                    >Пройденный материал</a>
                    <a
                        href="<?= e($journalUrl(['group_id' => $groupId, 'item_id' => $itemId, 'tab' => 'ktp'])) ?>"
                        class="journal-subtabs__item<?= $activeTab === 'ktp' ? ' journal-subtabs__item--active' : '' ?>"
                    >КТП</a>
                </nav>
                <?php endif; ?>

                <?php if ($isAttestationOnly && $compositeJournal !== null): ?>
                    <?php if ($students === []): ?>
                        <p class="text-muted">В группе пока нет студентов.</p>
                    <?php elseif ($paLesson === null): ?>
                        <p class="alert alert--error">Не удалось подготовить столбец ПА. Обновите страницу.</p>
                    <?php else: ?>
                        <div
                            class="journal-form"
                            data-journal
                            data-grading-system="composite"
                            data-save-url="grade_save.php"
                            data-csrf="<?= e(csrf_token()) ?>"
                        >
                            <div class="table-wrap journal-table-wrap">
                                <table class="table journal-table journal-table--composite">
                                    <thead>
                                        <tr>
                                            <th class="journal-table__student-col">Студенты</th>
                                            <?php foreach ($compositeJournal['children'] as $child): ?>
                                            <th class="journal-table__lesson-col">
                                                <span class="journal-lesson-topic" title="<?= e((string) $child['subject_name']) ?>">
                                                    <?= e((string) $child['subject_name']) ?>
                                                </span>
                                                <?php $childTeachers = curriculum_format_teachers_label($child); ?>
                                                <?php if ($childTeachers !== ''): ?>
                                                <span class="text-muted" style="display:block;font-size:0.75rem">
                                                    <?= e($childTeachers) ?>
                                                </span>
                                                <?php endif; ?>
                                            </th>
                                            <?php endforeach; ?>
                                            <th class="journal-table__total-col">Разделы</th>
                                            <th class="journal-table__lesson-col journal-table__lesson-col--attestation">ПА</th>
                                            <th class="journal-table__total-col">Итог</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($compositeJournal['rows'] as $rowIndex => $row): ?>
                                        <?php $studentId = (int) $row['student_id']; ?>
                                        <tr class="<?= $rowIndex % 2 === 1 ? 'journal-row--alt' : '' ?>">
                                            <td class="journal-table__student-col">
                                                <span class="journal-student-name"><?= e(person_last_first_name((string) $row['student']['full_name'])) ?></span>
                                            </td>
                                            <?php foreach ($row['parts'] as $part): ?>
                                            <td class="journal-table__cell journal-table__cell--readonly">
                                                <?= $part['grade'] !== null ? e((string) (int) $part['grade']) : '—' ?>
                                            </td>
                                            <?php endforeach; ?>
                                            <td class="journal-table__total-col">
                                                <?= $row['base_grade'] !== null ? e((string) (int) $row['base_grade']) : '—' ?>
                                            </td>
                                            <?php
                                            $paLessonId = (int) $row['pa_lesson_id'];
                                            $paMark = (string) $row['pa_mark'];
                                            ?>
                                            <td
                                                class="journal-table__cell journal-table__cell--attestation"
                                                data-journal-cell
                                                data-student-id="<?= $studentId ?>"
                                                data-lesson-id="<?= $paLessonId ?>"
                                                data-mark="<?= e($paMark) ?>"
                                                data-activity="0"
                                                data-late="0"
                                            >
                                                <div class="journal-mark">
                                                    <button
                                                        type="button"
                                                        class="journal-mark__trigger<?= $paMark !== '' ? ' journal-mark__trigger--set' : '' ?>"
                                                        data-mark-trigger
                                                        aria-haspopup="listbox"
                                                        aria-expanded="false"
                                                    ><?= e(render_journal_mark_label($paMark)) ?></button>
                                                    <div class="journal-mark__menu" data-mark-menu hidden>
                                                        <?php foreach (['', '5', '4', '3', '2'] as $option): ?>
                                                        <button
                                                            type="button"
                                                            class="journal-mark__option<?= $option === $paMark ? ' journal-mark__option--active' : '' ?>"
                                                            data-mark-option="<?= e($option) ?>"
                                                        ><?= e(render_journal_mark_label($option)) ?></button>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </div>
                                            </td>
                                            <td
                                                class="journal-table__total-col"
                                                data-journal-total="<?= $studentId ?>"
                                            ><?php
                                                $final = $row['final_grade'];
                                                echo $final !== null
                                                    ? '<span class="journal-total journal-total--grade-' . (int) $final . '">' . (int) $final . '</span>'
                                                    : '<span class="text-muted">—</span>';
                                            ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <p class="journal-status text-muted" data-journal-status>
                                ПА: 2 → итог 2; 3–5 → среднее с оценкой по разделам.
                                Если ПА нет — в ведомость идёт оценка по разделам.
                            </p>
                        </div>
                    <?php endif; ?>
                <?php elseif ($activeTab === 'ktp'): ?>
                    <?php if ($ktpProgress === []): ?>
                        <p class="text-muted">
                            КТП по этому предмету пока не заполнен.
                            Его составляет преподаватель, закреплённый в учебном плане, в личном кабинете.
                        </p>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="table ktp-view-table">
                                <thead>
                                    <tr>
                                        <th>№</th>
                                        <th>Тема</th>
                                        <th>Тип урока</th>
                                        <th>Часы</th>
                                        <th>Статус</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($ktpProgress as $index => $topic): ?>
                                    <?php
                                    $isSemesterMarker = ktp_is_semester_marker_type((string) ($topic['lesson_type'] ?? 'lecture'));
                                    $isNonJournal = !ktp_is_journal_selectable_type((string) ($topic['lesson_type'] ?? 'lecture'));
                                    $rowClass = !empty($topic['completed']) ? 'ktp-row--done' : '';
                                    if ($isSemesterMarker) {
                                        $rowClass .= ' ktp-row--semester-marker';
                                    } elseif ($isNonJournal) {
                                        $rowClass .= ' ktp-row--independent';
                                    }
                                    ?>
                                    <tr class="<?= trim($rowClass) ?>">
                                        <td><?php
                                            $topicNum = ktp_topic_display_number($ktpProgress, $index);
                                            echo $topicNum !== null ? (int) $topicNum : '';
                                        ?></td>
                                        <td><?= e($topic['title']) ?></td>
                                        <td><?= e(ktp_lesson_type_label((string) $topic['lesson_type'])) ?></td>
                                        <td><?= e(format_ktp_topic_hours($topic, $isProfessionality)) ?></td>
                                        <td>
                                            <?php if ($isSemesterMarker): ?>
                                                <span class="badge badge--semester-2">Разделитель</span>
                                            <?php elseif ($isNonJournal): ?>
                                                <span class="badge badge--inactive">Не для журнала</span>
                                            <?php elseif (!empty($topic['completed'])): ?>
                                                <span class="badge badge--success">Пройдена</span>
                                                <?php if (!empty($topic['first_lesson_date'])): ?>
                                                    <span class="text-muted">
                                                        <?= e(date('d.m.Y', (int) strtotime($topic['first_lesson_date']))) ?>
                                                    </span>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="text-muted">Не пройдена</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                <?php elseif ($activeTab === 'material'): ?>
                    <?php if ($lessons === []): ?>
                        <p class="text-muted">Пройденных занятий пока нет. Добавьте даты во вкладке «Журнал».</p>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="table covered-table">
                                <thead>
                                    <tr>
                                        <th>Дата</th>
                                        <th>Примечание</th>
                                        <th>Тема</th>
                                        <th>Тип оценки</th>
                                        <th>Тип урока</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($lessons as $lesson): ?>
                                    <tr>
                                        <td><?= e(date('d.m.Y', (int) strtotime($lesson['lesson_date']))) ?></td>
                                        <td><?= e(trim((string) ($lesson['note'] ?? '')) ?: '—') ?></td>
                                        <td><?= e($lesson['topic_title'] ?: '—') ?></td>
                                        <td>
                                            <span class="journal-lesson-type journal-lesson-type--<?= e($lesson['grade_type'] ?? 'current') ?>">
                                                <?= e(journal_grade_type_label((string) ($lesson['grade_type'] ?? 'current'))) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if (!empty($lesson['topic_lesson_type'])): ?>
                                                <?= e(ktp_lesson_type_label((string) $lesson['topic_lesson_type'])) ?>
                                            <?php else: ?>
                                                —
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <?php if ($coveredSummary !== null): ?>
                        <div class="covered-summary">
                            <h3>Сводка</h3>
                            <dl class="profile-list">
                                <dt>Уроков всего</dt>
                                <dd><?= (int) $coveredSummary['total_lessons'] ?></dd>
                                <dt>Часов лекций</dt>
                                <dd><?= e((string) $coveredSummary['lecture_hours']) ?></dd>
                                <dt>Часов практических</dt>
                                <dd><?= e((string) $coveredSummary['practice_hours']) ?></dd>
                                <dt>Часов всего</dt>
                                <dd><?= e((string) $coveredSummary['total_hours']) ?></dd>
                            </dl>
                        </div>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php elseif (empty($students)): ?>
                    <p class="text-muted">В группе пока нет студентов.</p>
                <?php else: ?>
                    <div class="journal-toolbar">
                        <button
                            type="button"
                            class="btn btn--primary"
                            data-lesson-modal-open
                            data-mode="add"
                            data-date="<?= e(date('Y-m-d')) ?>"
                            data-topic-id="<?= (int) ($defaultTopicId ?? 0) ?>"
                            data-grade-type="current"
                        >Добавить дату</button>
                    </div>

                    <div
                        class="journal-form"
                        data-journal
                        data-grading-system="<?= e($gradingConfig['system']) ?>"
                        data-save-url="grade_save.php"
                        data-csrf="<?= e(csrf_token()) ?>"
                        <?= $focusLessonId > 0 ? ' data-focus-lesson="' . (int) $focusLessonId . '"' : '' ?>
                    >
                        <div class="table-wrap journal-table-wrap">
                            <table class="table journal-table">
                                <thead>
                                    <tr>
                                        <th class="journal-table__student-col">Студенты</th>
                                        <?php foreach ($lessons as $index => $lesson): ?>
                                        <?php $gradeType = (string) ($lesson['grade_type'] ?? 'current'); ?>
                                        <th
                                            class="journal-table__lesson-col journal-table__lesson-col--<?= e($gradeType) ?><?= $index % 2 === 1 ? ' journal-table__lesson-col--alt' : '' ?>"
                                            data-journal-lesson-col="<?= (int) $lesson['id'] ?>"
                                        >
                                            <div class="journal-lesson-head">
                                                <div class="journal-lesson-meta">
                                                    <span class="journal-lesson-date"><?= e(format_journal_date($lesson['lesson_date'])) ?></span>
                                                    <span
                                                        class="journal-lesson-type journal-lesson-type--<?= e($gradeType) ?>"
                                                        title="<?= e(journal_grade_type_label($gradeType)) ?>"
                                                    ><?= e(journal_grade_type_short($gradeType)) ?></span>
                                                </div>
                                                <?php
                                                $lessonNote = trim((string) ($lesson['note'] ?? ''));
                                                if ($lessonNote !== ''):
                                                ?>
                                                <span class="journal-lesson-note" title="<?= e($lessonNote) ?>">
                                                    <?= e($lessonNote) ?>
                                                </span>
                                                <?php endif; ?>
                                                <?php if (!empty($lesson['topic_title'])): ?>
                                                <span class="journal-lesson-topic" title="<?= e($lesson['topic_title']) ?>">
                                                    <?= e($lesson['topic_title']) ?>
                                                </span>
                                                <?php endif; ?>
                                                <div class="journal-lesson-actions">
                                                    <button
                                                        type="button"
                                                        class="journal-icon-btn"
                                                        title="Редактировать"
                                                        data-lesson-modal-open
                                                        data-mode="edit"
                                                        data-lesson-id="<?= (int) $lesson['id'] ?>"
                                                        data-date="<?= e($lesson['lesson_date']) ?>"
                                                        data-topic-id="<?= (int) ($lesson['ktp_topic_id'] ?? 0) ?>"
                                                        data-grade-type="<?= e($gradeType) ?>"
                                                        data-note="<?= e($lessonNote) ?>"
                                                    >✎</button>
                                                    <form method="post" class="form-inline">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="delete_lesson">
                                                        <input type="hidden" name="lesson_id" value="<?= (int) $lesson['id'] ?>">
                                                        <button
                                                            type="submit"
                                                            class="journal-icon-btn journal-icon-btn--danger"
                                                            title="Удалить"
                                                            onclick="return confirm('Удалить столбец и все оценки за эту дату?')"
                                                        >×</button>
                                                    </form>
                                                </div>
                                            </div>
                                        </th>
                                        <?php endforeach; ?>
                                        <th class="journal-table__total-col">
                                            <?php if ($isBrs): ?>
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
                                    <?php $studentId = (int) $student['id']; ?>
                                    <tr class="<?= $rowIndex % 2 === 1 ? 'journal-row--alt' : '' ?>">
                                        <td class="journal-table__student-col">
                                            <span class="journal-student-name"><?= e(person_last_first_name((string) $student['full_name'])) ?></span>
                                        </td>
                                        <?php foreach ($lessons as $index => $lesson): ?>
                                        <?php
                                        $lessonId = (int) $lesson['id'];
                                        $gradeType = (string) ($lesson['grade_type'] ?? 'current');
                                        $entry = $grades[$studentId][$lessonId] ?? empty_journal_entry();
                                        $mark = (string) $entry['mark'];
                                        $present = $mark !== 'Н';
                                        $hasGrade = in_array($mark, ['2', '3', '4', '5'], true);
                                        $canActivity = $present && $hasGrade;
                                        $canLate = $present;
                                        $hasActivity = $canActivity && !empty($entry['activity']);
                                        $hasLate = $canLate && !empty($entry['late']);
                                        ?>
                                        <td
                                            class="journal-table__cell<?= $index % 2 === 1 ? ' journal-table__cell--alt' : '' ?><?= is_journal_weighted_control_type($gradeType) ? ' journal-table__cell--' . e($gradeType) : '' ?>"
                                            data-journal-cell
                                            data-student-id="<?= $studentId ?>"
                                            data-lesson-id="<?= $lessonId ?>"
                                            data-mark="<?= e($mark) ?>"
                                            data-activity="<?= $hasActivity ? '1' : '0' ?>"
                                            data-late="<?= $hasLate ? '1' : '0' ?>"
                                        >
                                            <div class="journal-mark">
                                                <button
                                                    type="button"
                                                    class="journal-mark__trigger<?= $mark !== '' ? ' journal-mark__trigger--set' : '' ?><?= $mark === 'Н' ? ' journal-mark__trigger--absent' : '' ?>"
                                                    data-mark-trigger
                                                    aria-haspopup="listbox"
                                                    aria-expanded="false"
                                                ><?= e(render_journal_mark_label($mark)) ?></button>
                                                <div class="journal-mark__menu" data-mark-menu hidden>
                                                    <?php foreach (journal_mark_options() as $option): ?>
                                                    <button
                                                        type="button"
                                                        class="journal-mark__option<?= $option === $mark ? ' journal-mark__option--active' : '' ?>"
                                                        data-mark-option="<?= e($option) ?>"
                                                    ><?= e(render_journal_mark_label($option)) ?></button>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                            <?php if ($isBrs): ?>
                                            <div class="journal-flags">
                                                <button
                                                    type="button"
                                                    class="journal-flag journal-flag--activity<?= $hasActivity ? ' journal-flag--on' : '' ?><?= $canActivity ? '' : ' journal-flag--disabled' ?>"
                                                    data-flag="activity"
                                                    title="<?= $canActivity ? 'Активность' : 'Активность доступна при оценке 2–5' ?>"
                                                    aria-pressed="<?= $hasActivity ? 'true' : 'false' ?>"
                                                    <?= $canActivity ? '' : 'disabled' ?>
                                                >А</button>
                                                <button
                                                    type="button"
                                                    class="journal-flag journal-flag--late<?= $hasLate ? ' journal-flag--on' : '' ?><?= $canLate ? '' : ' journal-flag--disabled' ?>"
                                                    data-flag="late"
                                                    title="<?= $canLate ? 'Опоздание' : 'Опоздание недоступно при пропуске (Н)' ?>"
                                                    aria-pressed="<?= $hasLate ? 'true' : 'false' ?>"
                                                    <?= $canLate ? '' : 'disabled' ?>
                                                >О</button>
                                            </div>
                                            <?php endif; ?>
                                        </td>
                                        <?php endforeach; ?>
                                        <td
                                            class="journal-table__total-col"
                                            data-journal-total="<?= $studentId ?>"
                                        ><?php
                                            $total = $totals[$studentId] ?? null;
                                            echo is_array($total) ? ($total['html'] ?? '') : e((string) $total);
                                        ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <?php if ($lessons === []): ?>
                        <p class="text-muted">Добавьте дату занятия, чтобы появились столбцы для отметок.</p>
                        <?php endif; ?>

                        <p class="journal-status text-muted" data-journal-status>
                            <?php if ($isBrs): ?>
                                БРС: оценки 2–5 или Н. Итого — сумма баллов (макс. 100) и оценка по шкале.
                                При наличии оценки за промежуточную аттестацию: 2 → итоговая 2;
                                3–5 → среднее арифметическое этой оценки и итога без п/а.
                                О — при присутствии; А — при оценке 2–5. Пересчёт сразу после изменения.
                            <?php else: ?>
                                Традиционная система: оценки 2–5, итог — средний балл.
                                Пропуски (Н) в среднем не учитываются.
                                При наличии оценки за промежуточную аттестацию: 2 → итоговая 2;
                                3–5 → среднее арифметическое этой оценки и итога без п/а.
                            <?php endif; ?>
                        </p>
                    </div>
                <?php endif; ?>
            </div>
        <?php elseif ($selectedGroup !== null && $selectedParent !== null): ?>
            <div class="journal-step">
                <div class="panel__header panel__header--compact">
                    <h2><?= e($selectedParent['subject_name']) ?></h2>
                    <a
                        href="<?= e($journalUrl(['group_id' => $groupId])) ?>"
                        class="btn btn--ghost btn--sm"
                    >← К предметам</a>
                </div>
                <?php $parentShowsPa = curriculum_item_has_attestation($selectedParent, $semester); ?>
                <p class="text-muted">
                    Группа <?= e($selectedGroup['group_number']) ?>
                    · <?= $parentShowsPa ? 'выберите раздел или ПА' : 'выберите раздел' ?>
                </p>
                <div class="journal-choice-grid">
                    <?php if (empty($selectedParent['virtual_parent']) && $parentShowsPa): ?>
                    <a
                        href="<?= e($journalUrl([
                            'group_id' => $groupId,
                            'item_id' => (int) $selectedParent['curriculum_item_id'],
                        ])) ?>"
                        class="journal-choice"
                    >
                        <?= render_journal_choice_icon('journal') ?>
                        <strong>ПА / итог</strong>
                        <span class="badge badge--role badge--semester-2">только ПА</span>
                        <span class="text-muted"><?= e(semester_label((string) ($selectedParent['semester'] ?? 'both'))) ?></span>
                        <span class="journal-choice__meta">Итог по разделам и промежуточная аттестация</span>
                    </a>
                    <?php endif; ?>
                    <?php foreach ($selectedParent['children'] as $part): ?>
                    <a
                        href="<?= e($journalUrl([
                            'group_id' => $groupId,
                            'item_id' => (int) $part['curriculum_item_id'],
                        ])) ?>"
                        class="journal-choice"
                    >
                        <?= render_journal_choice_icon('journal') ?>
                        <strong><?= e($part['subject_name']) ?></strong>
                        <span class="badge badge--role">раздел</span>
                        <span class="text-muted"><?= e(semester_label((string) ($part['semester'] ?? 'both'))) ?></span>
                        <?php $partTeachers = curriculum_format_teachers_label($part); ?>
                        <?php if ($partTeachers !== ''): ?>
                        <span class="journal-choice__meta">Преп.: <?= e($partTeachers) ?></span>
                        <?php else: ?>
                        <span class="journal-choice__meta">Преподаватель не назначен</span>
                        <?php endif; ?>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php elseif ($selectedGroup !== null): ?>
            <div class="journal-step">
                <div class="panel__header panel__header--compact">
                    <h2>Предметы группы <?= e($selectedGroup['group_number']) ?></h2>
                    <a href="<?= e($journalUrl()) ?>" class="btn btn--ghost btn--sm">← К группам</a>
                </div>
                <?php if ($subjectTree === []): ?>
                    <p class="text-muted">
                        В текущем семестре для этой группы нет предметов.
                        Администратор или завуч должен заполнить учебный план.
                    </p>
                <?php else: ?>
                    <div class="journal-choice-grid">
                        <?php foreach ($subjectTree as $subject): ?>
                            <?php
                            $children = $subject['children'] ?? [];
                            $hasParts = $children !== [];
                            $cardUrl = $hasParts
                                ? $journalUrl([
                                    'group_id' => $groupId,
                                    'parent_id' => (int) $subject['curriculum_item_id'],
                                ])
                                : $journalUrl([
                                    'group_id' => $groupId,
                                    'item_id' => (int) $subject['curriculum_item_id'],
                                ]);
                            ?>
                            <a href="<?= e($cardUrl) ?>" class="journal-choice">
                                <?= render_journal_choice_icon('journal') ?>
                                <strong><?= e($subject['subject_name']) ?></strong>
                                <?php if ($hasParts): ?>
                                    <span class="badge badge--role">разделы: <?= count($children) ?></span>
                                <?php endif; ?>
                                <span class="text-muted"><?= e(semester_label((string) ($subject['semester'] ?? 'both'))) ?></span>
                                <?php if ($hasParts): ?>
                                    <span class="journal-choice__meta">Открыть список разделов</span>
                                <?php else: ?>
                                    <?php $teachersLabel = curriculum_format_teachers_label($subject); ?>
                                    <?php if ($teachersLabel !== ''): ?>
                                        <span class="journal-choice__meta">Преп.: <?= e($teachersLabel) ?></span>
                                    <?php else: ?>
                                        <span class="journal-choice__meta">Преподаватель не назначен</span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="journal-step">
                <h2>Выберите группу</h2>
                <div class="journal-choice-grid">
                    <?php foreach ($groups as $group): ?>
                    <a
                        href="<?= e($journalUrl(['group_id' => (int) $group['group_id']])) ?>"
                        class="journal-choice"
                    >
                        <?= render_journal_choice_icon('group') ?>
                        <strong><?= e($group['group_number']) ?></strong>
                        <span class="text-muted"><?= e($group['specialty_name']) ?></span>
                        <span class="journal-choice__meta"><?= count(group_journal_subjects_tree($group['subjects'] ?? [])) ?> предм.</span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php if ($assignment !== null && !empty($students) && !$isAttestationOnly): ?>
<div class="modal" data-lesson-modal hidden>
    <div class="modal__backdrop" data-lesson-modal-close></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="lesson-modal-title">
        <div class="modal__header">
            <h2 id="lesson-modal-title" data-lesson-modal-title>Добавить дату</h2>
            <button type="button" class="modal__close" data-lesson-modal-close aria-label="Закрыть">&times;</button>
        </div>
        <form method="post" class="form" data-lesson-modal-form>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_lesson" data-lesson-action>
            <input type="hidden" name="lesson_id" value="" data-lesson-id>

            <div class="form__group">
                <label for="modal_lesson_date">Дата</label>
                <input
                    type="date"
                    id="modal_lesson_date"
                    name="lesson_date"
                    required
                    value="<?= e(date('Y-m-d')) ?>"
                    data-lesson-date
                >
            </div>

            <div class="form__group">
                <label for="modal_ktp_topic">Тема урока (КТП)</label>
                <select id="modal_ktp_topic" name="ktp_topic_id" data-lesson-topic>
                    <option value="">— Не выбрана —</option>
                    <?php foreach ($ktpProgress as $index => $topic): ?>
                    <?php
                    $isCompleted = !empty($topic['completed']);
                    $isIndependent = !ktp_is_journal_selectable_type((string) ($topic['lesson_type'] ?? 'lecture'));
                    $isDisabled = $isCompleted || $isIndependent;
                    $topicNum = ktp_topic_display_number($ktpProgress, $index);
                    ?>
                    <option
                        value="<?= (int) $topic['id'] ?>"
                        data-completed="<?= $isCompleted ? '1' : '0' ?>"
                        data-independent="<?= $isIndependent ? '1' : '0' ?>"
                        <?= $isDisabled ? 'disabled' : '' ?>
                    >
                        <?= $topicNum !== null ? ((int) $topicNum . '. ') : '' ?><?= e($topic['title']) ?>
                        · <?= e(ktp_lesson_type_label((string) ($topic['lesson_type'] ?? 'lecture'))) ?>
                        · <?= e(format_ktp_topic_hours($topic, $isProfessionality)) ?> ч.<?php
                        if ($isIndependent): ?> · не для журнала<?php
                        elseif ($isCompleted): ?> · пройдена<?php
                        endif; ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($ktpProgress === []): ?>
                <p class="text-muted form-hint">
                    Темы КТП пока не заполнены. Их добавляет преподаватель в личном кабинете.
                </p>
                <?php else: ?>
                <p class="text-muted form-hint">
                    Пройденные темы, самостоятельная работа и разделители семестра недоступны для выбора.
                    В журнал вносятся только занятия, которые отрабатывает преподаватель.
                </p>
                <?php endif; ?>
            </div>

            <div class="form__group">
                <label for="modal_grade_type">Тип оценки</label>
                <select id="modal_grade_type" name="grade_type" data-lesson-grade-type>
                    <?php if ($isAttestationOnly): ?>
                        <option value="attestation" selected>Промежуточная аттестация</option>
                    <?php else: ?>
                        <option value="current">Текущая</option>
                        <option value="control">Контрольная</option>
                        <?php if (!$isJournalPart): ?>
                            <option value="attestation">Промежуточная аттестация</option>
                        <?php endif; ?>
                    <?php endif; ?>
                </select>
            </div>

            <div class="form__group">
                <label for="modal_lesson_note">Примечание</label>
                <input
                    type="text"
                    id="modal_lesson_note"
                    name="note"
                    maxlength="255"
                    placeholder="Например: Практика №3 — Сборка схемы"
                    data-lesson-note
                >
                <p class="text-muted form-hint">
                    Краткое название работы — отображается в шапке столбца журнала.
                </p>
            </div>

            <div class="form__actions">
                <button type="submit" class="btn btn--primary" data-lesson-submit>Добавить</button>
                <button type="button" class="btn btn--ghost" data-lesson-modal-close>Отмена</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
