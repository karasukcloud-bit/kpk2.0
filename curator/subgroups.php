<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/students.php';
require_once __DIR__ . '/../includes/curriculum.php';
require_once __DIR__ . '/../includes/curriculum_subgroups.php';
require_once __DIR__ . '/../includes/gradebook.php';

require_curator_panel();
ensure_curriculum_subgroups_schema();

$ctx = resolve_curator_group_context(isset($_GET['group_id']) ? (int) $_GET['group_id'] : null);
$groups = $ctx['groups'];
$groupId = $ctx['group_id'];
$group = $ctx['group'];
$error = flash_get('error') ?: $ctx['error'];
$success = flash_get('success');

$period = get_active_gradebook_period();
$academicYear = normalize_academic_year($_GET['year'] ?? $period['academic_year'] ?? '')
    ?? get_default_academic_year();
$itemId = isset($_GET['item_id']) ? (int) $_GET['item_id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $group !== null) {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        flash_set('error', 'Ошибка безопасности. Обновите страницу.');
    } elseif (($_POST['action'] ?? '') === 'save_item_assignments') {
        $postItemId = (int) ($_POST['item_id'] ?? 0);
        $item = get_curriculum_item_by_id($postItemId);
        if ($item === null || (int) ($item['group_id'] ?? 0) !== $groupId) {
            flash_set('error', 'Предмет не относится к этой группе.');
        } else {
            $raw = isset($_POST['assign']) && is_array($_POST['assign']) ? $_POST['assign'] : [];
            $assignments = [];
            foreach ($raw as $sid => $sgId) {
                $assignments[(int) $sid] = (int) $sgId;
            }
            $result = save_curriculum_item_subgroup_assignments($postItemId, $assignments);
            if ($result['success']) {
                flash_set('success', 'Распределение сохранено (' . (int) ($result['count'] ?? 0) . ' студ.).');
            } else {
                flash_set('error', $result['error'] ?? 'Не удалось сохранить.');
            }
            $itemId = $postItemId;
        }
    }
    header(
        'Location: subgroups.php?group_id=' . $groupId
        . '&year=' . urlencode($academicYear)
        . ($itemId > 0 ? '&item_id=' . $itemId : ''),
        true,
        303
    );
    exit;
}

$subjectsWithSg = $group !== null
    ? get_group_curriculum_items_with_subgroups($groupId, $academicYear)
    : [];
if ($itemId > 0) {
    $found = false;
    foreach ($subjectsWithSg as $row) {
        if ((int) $row['curriculum_item_id'] === $itemId) {
            $found = true;
            break;
        }
    }
    if (!$found) {
        $itemId = 0;
    }
}
if ($itemId <= 0 && count($subjectsWithSg) === 1) {
    $itemId = (int) $subjectsWithSg[0]['curriculum_item_id'];
}

$subgroups = $itemId > 0 ? get_curriculum_subgroups($itemId) : [];
$selectedItem = $itemId > 0 ? get_curriculum_item_by_id($itemId) : null;
$students = ($group !== null && $itemId > 0) ? get_students_by_group($groupId) : [];
$assignMap = $itemId > 0 ? get_curriculum_item_student_subgroup_map($itemId) : [];
$unassignedCount = 0;
foreach ($students as $student) {
    if (!isset($assignMap[(int) $student['id']])) {
        $unassignedCount++;
    }
}

$pageTitle = 'Подгруппы — Панель куратора';
$showHeader = true;
$basePath = '../';
$currentCuratorTab = 'subgroups';
$curatorGroupId = $groupId;
$curatorGroups = $groups;
require __DIR__ . '/../includes/header.php';
?>

<div class="dashboard dashboard--wide">
    <?php if ($success): ?>
        <div class="alert alert--success"><?= e($success) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert--error"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($groups === []): ?>
        <section class="panel">
            <p class="text-muted">Вам ещё не назначена группа.</p>
        </section>
    <?php else: ?>
        <section class="panel">
            <div class="panel__header">
                <div>
                    <h1>Подгруппы</h1>
                    <p class="text-muted">
                        Для каждого студента выберите одну подгруппу. Структуру задаёт завуч в УП.
                    </p>
                </div>
            </div>
            <?php require __DIR__ . '/../includes/curator_nav.php'; ?>
        </section>

        <?php if ($group === null): ?>
            <section class="panel">
                <p class="text-muted">Выберите группу.</p>
            </section>
        <?php elseif ($subjectsWithSg === []): ?>
            <section class="panel">
                <p class="text-muted">
                    В учебном плане <?= e($academicYear) ?> нет предметов с подгруппами.
                </p>
            </section>
        <?php else: ?>
            <section class="panel">
                <form method="get" class="form form--inline">
                    <input type="hidden" name="group_id" value="<?= (int) $groupId ?>">
                    <div class="form__group">
                        <label for="sg_item">Предмет</label>
                        <select id="sg_item" name="item_id" onchange="this.form.submit()">
                            <?php foreach ($subjectsWithSg as $row): ?>
                                <option value="<?= (int) $row['curriculum_item_id'] ?>"
                                    <?= (int) $row['curriculum_item_id'] === $itemId ? ' selected' : '' ?>>
                                    <?= e((string) $row['subject_name']) ?>
                                    (<?= e(semester_label((string) $row['semester'])) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </form>

                <?php if ($selectedItem !== null && $subgroups !== []): ?>
                    <h2><?= e((string) $selectedItem['subject_name']) ?></h2>

                    <div class="subgroup-assign-summary" data-subgroup-summary>
                        <?php foreach ($subgroups as $sg): ?>
                            <span class="badge badge--role" data-sg-count="<?= (int) $sg['id'] ?>">
                                <?= e((string) $sg['name']) ?>:
                                <strong>0</strong>
                            </span>
                        <?php endforeach; ?>
                        <span class="badge badge--role" data-sg-count="0">
                            Не назначены: <strong><?= (int) $unassignedCount ?></strong>
                        </span>
                    </div>

                    <?php if ($unassignedCount > 0): ?>
                        <p class="alert alert--error" data-unassigned-alert>
                            Не назначены: <?= (int) $unassignedCount ?> студ. — ведомость по ним будет пустой.
                        </p>
                    <?php endif; ?>

                    <div class="subgroup-assign-toolbar">
                        <?php foreach ($subgroups as $sg): ?>
                            <button type="button" class="btn btn--ghost btn--sm"
                                    data-assign-all="<?= (int) $sg['id'] ?>">
                                Все → <?= e((string) $sg['name']) ?>
                            </button>
                        <?php endforeach; ?>
                        <button type="button" class="btn btn--ghost btn--sm" data-assign-all="0">
                            Сбросить всех
                        </button>
                    </div>

                    <form method="post" class="form" data-subgroup-assign-form>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="save_item_assignments">
                        <input type="hidden" name="item_id" value="<?= (int) $itemId ?>">
                        <input type="hidden" name="group_id" value="<?= (int) $groupId ?>">
                        <input type="hidden" name="year" value="<?= e($academicYear) ?>">

                        <div class="table-wrap">
                            <table class="table subgroup-assign-table">
                                <thead>
                                    <tr>
                                        <th>Студент</th>
                                        <?php foreach ($subgroups as $sg): ?>
                                            <th class="subgroup-assign-table__col">
                                                <?= e((string) $sg['name']) ?>
                                                <?php if (trim((string) ($sg['teacher_name'] ?? '')) !== ''): ?>
                                                    <div class="text-muted subgroup-assign-table__teacher">
                                                        <?= e((string) $sg['teacher_name']) ?>
                                                    </div>
                                                <?php endif; ?>
                                            </th>
                                        <?php endforeach; ?>
                                        <th class="subgroup-assign-table__col">Не назначен</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($students as $student): ?>
                                        <?php
                                        $sid = (int) $student['id'];
                                        $current = (int) ($assignMap[$sid] ?? 0);
                                        ?>
                                        <tr>
                                            <td><?= e(person_last_first_name((string) $student['full_name'])) ?></td>
                                            <?php foreach ($subgroups as $sg): ?>
                                                <?php $sgId = (int) $sg['id']; ?>
                                                <td class="subgroup-assign-table__col">
                                                    <label class="subgroup-assign-radio">
                                                        <input type="radio"
                                                               name="assign[<?= $sid ?>]"
                                                               value="<?= $sgId ?>"
                                                               <?= $current === $sgId ? ' checked' : '' ?>>
                                                    </label>
                                                </td>
                                            <?php endforeach; ?>
                                            <td class="subgroup-assign-table__col">
                                                <label class="subgroup-assign-radio">
                                                    <input type="radio"
                                                           name="assign[<?= $sid ?>]"
                                                           value="0"
                                                           <?= $current === 0 ? ' checked' : '' ?>>
                                                </label>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="form__actions">
                            <button type="submit" class="btn btn--primary">Сохранить распределение</button>
                        </div>
                    </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</div>
<script>
(function () {
    var form = document.querySelector('[data-subgroup-assign-form]');
    if (!form) return;

    function refreshCounts() {
        var counts = { 0: 0 };
        form.querySelectorAll('input[type="radio"]:checked').forEach(function (el) {
            var v = String(el.value);
            counts[v] = (counts[v] || 0) + 1;
        });
        document.querySelectorAll('[data-sg-count]').forEach(function (badge) {
            var key = String(badge.getAttribute('data-sg-count'));
            var n = counts[key] || 0;
            var strong = badge.querySelector('strong');
            if (strong) strong.textContent = String(n);
        });
        var alertEl = document.querySelector('[data-unassigned-alert]');
        if (alertEl) {
            var u = counts[0] || 0;
            alertEl.style.display = u > 0 ? '' : 'none';
            alertEl.textContent = 'Не назначены: ' + u + ' студ. — ведомость по ним будет пустой.';
        }
    }

    form.addEventListener('change', refreshCounts);
    refreshCounts();

    document.querySelectorAll('[data-assign-all]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var val = String(btn.getAttribute('data-assign-all') || '0');
            form.querySelectorAll('tbody tr').forEach(function (row) {
                var radio = row.querySelector('input[type="radio"][value="' + val + '"]');
                if (radio) radio.checked = true;
            });
            refreshCounts();
        });
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
