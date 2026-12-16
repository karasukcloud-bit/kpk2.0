<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/students.php';
require_once __DIR__ . '/../includes/curriculum.php';
require_once __DIR__ . '/../includes/curriculum_subgroups.php';
require_once __DIR__ . '/../includes/gradebook.php';

require_teacher_panel();
ensure_curriculum_subgroups_schema();

$user = current_user();
$teacherId = (int) ($user['id'] ?? 0);
$itemId = isset($_GET['item_id']) ? (int) $_GET['item_id'] : (int) ($_POST['item_id'] ?? 0);
$groupId = isset($_GET['group_id']) ? (int) $_GET['group_id'] : (int) ($_POST['group_id'] ?? 0);
$error = null;
$success = flash_get('success');

$item = $itemId > 0 ? get_curriculum_item_by_id($itemId) : null;
$rootId = $item !== null ? curriculum_subgroup_root_item_id($item) : 0;
$subgroup = $rootId > 0 ? get_teacher_curriculum_subgroup($rootId, $teacherId) : null;

if ($item !== null && $groupId <= 0) {
    $groupId = (int) ($item['group_id'] ?? 0);
}

$from = (string) ($_GET['from'] ?? $_POST['from'] ?? 'journal');
$backUrl = $from === 'manual_brs'
    ? 'manual_brs.php?group_id=' . $groupId . '&item_id=' . $itemId
    : 'journal.php?group_id=' . $groupId . '&item_id=' . $itemId;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Ошибка безопасности. Обновите страницу.';
    } elseif ($subgroup === null) {
        $error = 'Подгруппа не найдена или вы не назначены её преподавателем.';
    } elseif (($_POST['action'] ?? '') === 'save_subgroup_students') {
        $sgId = (int) ($_POST['subgroup_id'] ?? 0);
        if ($sgId !== (int) $subgroup['id']) {
            $error = 'Можно править только свою подгруппу.';
        } else {
            $ids = isset($_POST['student_ids']) && is_array($_POST['student_ids'])
                ? array_map('intval', $_POST['student_ids'])
                : [];
            $result = save_curriculum_subgroup_students($sgId, $ids);
            if ($result['success']) {
                flash_set('success', 'Состав подгруппы сохранён.');
                header('Location: subgroup_roster.php?item_id=' . $itemId
                    . '&group_id=' . $groupId . '&from=' . urlencode($from), true, 303);
                exit;
            }
            $error = $result['error'] ?? 'Не удалось сохранить.';
        }
    }
}

$students = [];
$mine = [];
$otherMap = [];
if ($subgroup !== null && $groupId > 0) {
    $students = get_students_by_group($groupId);
    $mine = array_fill_keys(get_curriculum_subgroup_student_ids((int) $subgroup['id']), true);
    $assignMap = get_curriculum_item_student_subgroup_map($rootId);
    foreach (get_curriculum_subgroups($rootId) as $sg) {
        if ((int) $sg['id'] === (int) $subgroup['id']) {
            continue;
        }
        foreach (get_curriculum_subgroup_student_ids((int) $sg['id']) as $sid) {
            $otherMap[$sid] = (string) $sg['name'];
        }
    }
}

$pageTitle = 'Состав подгруппы — Панель преподавателя';
$showHeader = true;
$basePath = '../';
$currentTeacherTab = 'journal';
require __DIR__ . '/../includes/header.php';
?>

<div class="dashboard dashboard--wide">
    <section class="panel">
        <div class="panel__header">
            <div>
                <h1>Состав подгруппы</h1>
                <p class="text-muted">
                    Отметьте, кто ходит к вам. Куратор может распределить всю группу целиком.
                </p>
            </div>
            <a href="<?= e($backUrl) ?>" class="btn btn--ghost">← Назад</a>
        </div>
        <?php require __DIR__ . '/../includes/teacher_nav.php'; ?>
    </section>

    <?php if ($success): ?>
        <div class="alert alert--success"><?= e($success) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert--error"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($item === null): ?>
        <section class="panel">
            <p class="text-muted">Предмет не найден.</p>
        </section>
    <?php elseif ($subgroup === null): ?>
        <section class="panel">
            <p class="alert alert--error">
                У предмета нет вашей подгруппы. Обратитесь к завучу.
            </p>
        </section>
    <?php else: ?>
        <section class="panel">
            <h2>
                <?= e((string) ($item['subject_name'] ?? '')) ?>
                · <?= e((string) $subgroup['name']) ?>
            </h2>
            <p class="text-muted">
                Группа <?= e((string) ($item['group_number'] ?? '')) ?>
                · выбрано: <strong data-mine-count><?= count($mine) ?></strong>
            </p>

            <div class="subgroup-assign-toolbar">
                <button type="button" class="btn btn--ghost btn--sm" data-check-unassigned>
                    Отметить неназначенных
                </button>
                <button type="button" class="btn btn--ghost btn--sm" data-check-none>
                    Снять все
                </button>
            </div>

            <form method="post" class="form" data-teacher-roster-form>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_subgroup_students">
                <input type="hidden" name="subgroup_id" value="<?= (int) $subgroup['id'] ?>">
                <input type="hidden" name="item_id" value="<?= (int) $itemId ?>">
                <input type="hidden" name="group_id" value="<?= (int) $groupId ?>">
                <input type="hidden" name="from" value="<?= e($from) ?>">

                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th style="width:3rem"></th>
                                <th>Студент</th>
                                <th>Сейчас</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($students as $student): ?>
                                <?php
                                $sid = (int) $student['id'];
                                $isMine = isset($mine[$sid]);
                                $other = $otherMap[$sid] ?? null;
                                ?>
                                <tr>
                                    <td>
                                        <input type="checkbox"
                                               name="student_ids[]"
                                               value="<?= $sid ?>"
                                               <?= $isMine ? ' checked' : '' ?>
                                               data-unassigned="<?= ($other === null && !$isMine) ? '1' : '0' ?>">
                                    </td>
                                    <td><?= e(person_last_first_name((string) $student['full_name'])) ?></td>
                                    <td class="text-muted">
                                        <?php if ($isMine): ?>
                                            ваша подгруппа
                                        <?php elseif ($other !== null): ?>
                                            <?= e($other) ?>
                                        <?php else: ?>
                                            не назначен
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="form__actions">
                    <button type="submit" class="btn btn--primary">Сохранить состав</button>
                </div>
            </form>
        </section>
        <script>
        (function () {
            var form = document.querySelector('[data-teacher-roster-form]');
            if (!form) return;
            var countEl = document.querySelector('[data-mine-count]');
            function refresh() {
                if (countEl) {
                    countEl.textContent = String(form.querySelectorAll('input[type="checkbox"]:checked').length);
                }
            }
            form.addEventListener('change', refresh);
            var mark = document.querySelector('[data-check-unassigned]');
            if (mark) {
                mark.addEventListener('click', function () {
                    form.querySelectorAll('input[data-unassigned="1"]').forEach(function (el) {
                        el.checked = true;
                    });
                    refresh();
                });
            }
            var none = document.querySelector('[data-check-none]');
            if (none) {
                none.addEventListener('click', function () {
                    form.querySelectorAll('input[type="checkbox"]').forEach(function (el) {
                        el.checked = false;
                    });
                    refresh();
                });
            }
        })();
        </script>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
