<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/organization.php';
require_once __DIR__ . '/pm_totals.php';

$pmPanel = $pmPanel ?? 'deputy';
require_login();

$canEdit = false;
if ($pmPanel === 'curator') {
    require_curator_panel();
} elseif ($pmPanel === 'admin') {
    require_admin();
    $canEdit = true;
} else {
    if (!can_use_deputy_panel()) {
        http_response_code(403);
        exit('Доступ запрещён. Требуются права завуча или администратора.');
    }
    $canEdit = true;
}

$groups = [];
$groupId = 0;
$group = null;
$curatorGroups = [];

if ($pmPanel === 'curator') {
    $ctx = resolve_curator_group_context(isset($_GET['group_id']) ? (int) $_GET['group_id'] : null);
    $curatorGroups = $ctx['groups'];
    $groupId = (int) $ctx['group_id'];
    $group = $ctx['group'];
    $groups = $curatorGroups;
} else {
    $groups = get_all_groups();
    $groupId = isset($_GET['group_id']) ? (int) $_GET['group_id'] : 0;
    $group = $groupId > 0 ? get_group_by_id($groupId) : null;
    if ($group === null) {
        $groupId = 0;
    }
}

$error = null;
$success = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canEdit && $group !== null) {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Сессия устарела. Обновите страницу.';
    } else {
        $moduleId = (int) ($_POST['module_id'] ?? 0);
        $grades = $_POST['grades'] ?? [];
        if (!is_array($grades) || $moduleId <= 0) {
            $error = 'Нет данных для сохранения.';
        } else {
            $ok = true;
            foreach ($grades as $studentId => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $studentId = (int) $studentId;
                if (array_key_exists('exam', $row)) {
                    $saved = save_pm_student_grade($groupId, $studentId, $moduleId, 'exam', 0, $row['exam']);
                    if (empty($saved['success'])) {
                        $error = (string) ($saved['error'] ?? 'Не удалось сохранить.');
                        $ok = false;
                        break;
                    }
                }
                foreach ($row['practice'] ?? [] as $itemId => $grade) {
                    $saved = save_pm_student_grade(
                        $groupId,
                        $studentId,
                        $moduleId,
                        'practice',
                        (int) $itemId,
                        $grade
                    );
                    if (empty($saved['success'])) {
                        $error = (string) ($saved['error'] ?? 'Не удалось сохранить.');
                        $ok = false;
                        break 2;
                    }
                }
            }
            if ($ok) {
                flash_set('success', 'Оценки практик и экзамена сохранены.');
                header('Location: pm_totals.php?group_id=' . $groupId . '#pm-' . $moduleId);
                exit;
            }
        }
    }
}

$success = flash_get('success');
$eligible = $group !== null && group_has_pm_structure($groupId);
$report = $eligible ? build_group_pm_totals($groupId) : null;
$period = get_active_gradebook_period();
$liveLabel = ($report['live_source'] ?? pm_live_grade_source()) === 'manual_brs'
    ? 'ручного БРС'
    : 'электронного журнала';

$pageTitle = 'Итоги ПМ';
$showHeader = true;
$basePath = '../';
if ($pmPanel === 'curator') {
    $currentCuratorTab = 'pm_totals';
    $curatorGroupId = $groupId;
    $pageTitle .= ' — Панель куратора';
} elseif ($pmPanel === 'admin') {
    $currentAdminTab = 'pm_totals';
    $pageTitle .= ' — Администрирование';
} else {
    $currentDeputyTab = 'pm_totals';
    $pageTitle .= ' — Панель завуча';
}
require __DIR__ . '/header.php';

$gradeCell = static function ($grade): string {
    if ($grade === null || $grade === '') {
        return '<span class="pm-totals-grade pm-totals-grade--empty">—</span>';
    }
    $value = (int) $grade;
    $cls = $value === 2 ? ' pm-totals-grade--2' : '';

    return '<span class="pm-totals-grade' . $cls . '">' . $value . '</span>';
};
?>

<div class="dashboard dashboard--wide<?= $pmPanel === 'curator' ? ' curator-page' : '' ?>">
    <?php if ($pmPanel === 'curator'): ?>
        <?php
        $curatorPageTitle = 'Итоги ПМ';
        $curatorPageSubtitle = $group
            ? ('Группа ' . (string) $group['number'])
            : 'Итоги МДК и профессиональных модулей';
        $curatorPageIcon = 'grades';
        require __DIR__ . '/curator_page_hero.php';
        ?>
    <?php else: ?>
    <section class="panel">
        <div class="panel__header">
            <div>
                <h1><?= $pmPanel === 'admin' ? 'Панель администратора' : 'Панель завуча' ?></h1>
                <p class="text-muted">Итоги МДК и профессиональных модулей</p>
            </div>
            <?php if ($group !== null): ?>
            <a href="pm_totals.php" class="btn btn--ghost">← К группам</a>
            <?php endif; ?>
        </div>
        <?php if ($pmPanel === 'admin'): ?>
            <?php require __DIR__ . '/admin_nav.php'; ?>
        <?php else: ?>
            <?php require __DIR__ . '/deputy_nav.php'; ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="panel">
        <?php if ($error): ?>
            <div class="alert alert--error"><?= e($error) ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="alert alert--success"><?= e($success) ?></div>
        <?php endif; ?>

        <?php if ($group === null): ?>
            <h2>Выберите группу</h2>
            <p class="text-muted">
                Итоги считаются для групп, у которых в учебном плане заведены ПМ и МДК.
                Практики модуля добавляются в таблицу ПМ, когда они указаны в структуре.
                Семестровый итог МДК берётся из сохранённой ведомости.
            </p>
            <?php if ($groups === []): ?>
                <p class="text-muted">Группы пока не добавлены.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Группа</th>
                                <th>Специальность</th>
                                <th>Структура ПМ</th>
                                <th class="table__actions-col">Действия</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($groups as $row): ?>
                            <?php
                            $gid = (int) $row['id'];
                            $structureLabel = group_pm_structure_label($gid);
                            $ready = $structureLabel !== '';
                            ?>
                            <tr>
                                <td><?= e((string) $row['number']) ?></td>
                                <td><?= e((string) ($row['specialty_name'] ?? '')) ?></td>
                                <td><?= $ready ? e($structureLabel) : 'нет' ?></td>
                                <td class="table__actions-col">
                                    <?php if ($ready): ?>
                                        <a href="pm_totals.php?group_id=<?= $gid ?>">Открыть</a>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php elseif (!$eligible): ?>
            <h2>Группа <?= e((string) $group['number']) ?></h2>
            <p class="text-muted">
                Для этой группы не заведены ПМ и МДК. Архивные МДК старого формата в расчёт не входят.
            </p>
            <?php if ($pmPanel !== 'curator'): ?>
                <p><a href="pm_totals.php">← К группам</a></p>
            <?php endif; ?>
        <?php else: ?>
            <h2>Группа <?= e((string) $group['number']) ?></h2>
            <p class="text-muted">
                Период ведомости: <?= e($period['academic_year']) ?> · <?= e(semester_label($period['semester'])) ?>.
                Прошлые семестры — из сохранённой ведомости, текущий до архивации — из <?= e($liveLabel) ?>.
                Итог МДК и ПМ ставится, когда заполнены все части: любая 2 даёт 2, иначе среднее с округлением.
            </p>

            <?php if ($report['students'] === []): ?>
                <div class="alert alert--error">В группе нет активных студентов, поэтому таблица итогов пустая.</div>
            <?php endif; ?>
            <?php if (group_pm_structure_label($groupId) === 'ПМ и МДК'): ?>
                <p class="text-muted">Практики ещё не добавлены в структуру ПМ. Итог ПМ считается по МДК и экзамену, пока практики не указаны.</p>
            <?php endif; ?>

            <?php foreach ($report['modules'] as $block): ?>
            <?php
            $module = $block['module'];
            $moduleId = (int) $module['id'];
            $mdks = $block['mdks'];
            $practices = $block['practices'];
            ?>
            <div class="pm-totals-module" id="pm-<?= $moduleId ?>">
                <h3><?= e((string) $module['code']) ?>. <?= e((string) $module['title']) ?></h3>

                <?php foreach ($mdks as $mdk): ?>
                <?php
                $start = (int) ($mdk['start_abs_semester'] ?? 0);
                $end = (int) ($mdk['end_abs_semester'] ?? 0);
                ?>
                <h4><?= e((string) $mdk['subject_name']) ?></h4>
                <p class="pm-totals-meta">
                    <?= e((string) ($mdk['start_label'] ?? '')) ?> — <?= e((string) ($mdk['end_label'] ?? '')) ?>
                </p>
                <div class="table-wrap">
                    <table class="table pm-totals-table">
                        <thead>
                            <tr>
                                <th>Студент</th>
                                <?php for ($abs = $start; $abs <= $end; $abs++): ?>
                                <?php $mapped = pm_period_for_abs($groupId, $abs); ?>
                                <th>
                                    <?= $abs ?> сем.
                                    <?php if ($mapped): ?>
                                        <div class="pm-totals-meta"><?= e($mapped['academic_year']) ?></div>
                                    <?php endif; ?>
                                </th>
                                <?php endfor; ?>
                                <th>Итог МДК</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($report['students'] as $student): ?>
                            <?php
                            $studentId = (int) $student['id'];
                            $mdkRow = $block['rows'][$studentId]['mdk'][(int) $mdk['id']] ?? ['semesters' => [], 'total' => null];
                            ?>
                            <tr>
                                <td><?= e(person_last_first_name((string) $student['full_name'])) ?></td>
                                <?php for ($abs = $start; $abs <= $end; $abs++): ?>
                                <?php $cell = $mdkRow['semesters'][$abs] ?? ['grade' => null, 'source' => 'missing']; ?>
                                <td class="pm-totals-cell" title="<?= e((string) ($cell['source'] ?? '')) ?>">
                                    <?= $gradeCell($cell['grade'] ?? null) ?>
                                </td>
                                <?php endfor; ?>
                                <td class="pm-totals-cell"><?= $gradeCell($mdkRow['total'] ?? null) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endforeach; ?>

                <h4>Итоговая таблица ПМ</h4>
                <form method="post" action="pm_totals.php?group_id=<?= $groupId ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="module_id" value="<?= $moduleId ?>">
                    <div class="table-wrap">
                        <table class="table pm-totals-table">
                            <thead>
                                <tr>
                                    <th>Студент</th>
                                    <?php foreach ($mdks as $mdk): ?>
                                        <th><?= e((string) $mdk['code']) ?></th>
                                    <?php endforeach; ?>
                                    <?php foreach ($practices as $practice): ?>
                                        <th><?= e((string) $practice['code']) ?></th>
                                    <?php endforeach; ?>
                                    <th>Экзамен</th>
                                    <th>Итог ПМ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($report['students'] as $student): ?>
                                <?php
                                $studentId = (int) $student['id'];
                                $row = $block['rows'][$studentId] ?? [
                                    'mdk' => [],
                                    'practices' => [],
                                    'exam' => null,
                                    'pm_total' => null,
                                ];
                                ?>
                                <tr>
                                    <td><?= e(person_last_first_name((string) $student['full_name'])) ?></td>
                                    <?php foreach ($mdks as $mdk): ?>
                                        <td class="pm-totals-cell"><?= $gradeCell($row['mdk'][(int) $mdk['id']]['total'] ?? null) ?></td>
                                    <?php endforeach; ?>
                                    <?php foreach ($practices as $practice): ?>
                                    <?php $pGrade = $row['practices'][(int) $practice['id']] ?? null; ?>
                                    <td class="pm-totals-cell">
                                        <?php if ($canEdit): ?>
                                            <select class="pm-totals-select" name="grades[<?= $studentId ?>][practice][<?= (int) $practice['id'] ?>]">
                                                <option value=""></option>
                                                <?php foreach ([2, 3, 4, 5] as $opt): ?>
                                                    <option value="<?= $opt ?>"<?= (int) $pGrade === $opt ? ' selected' : '' ?>><?= $opt ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php else: ?>
                                            <?= $gradeCell($pGrade) ?>
                                        <?php endif; ?>
                                    </td>
                                    <?php endforeach; ?>
                                    <td class="pm-totals-cell">
                                        <?php if ($canEdit): ?>
                                            <select class="pm-totals-select" name="grades[<?= $studentId ?>][exam]">
                                                <option value=""></option>
                                                <?php foreach ([2, 3, 4, 5] as $opt): ?>
                                                    <option value="<?= $opt ?>"<?= (int) ($row['exam'] ?? 0) === $opt ? ' selected' : '' ?>><?= $opt ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php else: ?>
                                            <?= $gradeCell($row['exam'] ?? null) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="pm-totals-cell"><?= $gradeCell($row['pm_total'] ?? null) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($canEdit): ?>
                        <p><button type="submit" class="btn">Сохранить практики и экзамен</button></p>
                    <?php endif; ?>
                </form>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
</div>

<?php require __DIR__ . '/footer.php'; ?>
