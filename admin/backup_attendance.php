<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/backup_merge.php';

require_admin();

$bak = db_backup();
$error = null;
$groupNumber = trim((string) ($_GET['group'] ?? ''));
$dayId = isset($_GET['day_id']) ? (int) $_GET['day_id'] : 0;
$sheet = null;
$selectedDay = null;

if ($bak === null) {
    $error = 'Снимок БД недоступен: ' . db_backup_error();
} elseif ($groupNumber === '') {
    $error = 'Не указана группа.';
} else {
    $stmt = $bak->prepare('SELECT id, number FROM study_groups WHERE number = ? LIMIT 1');
    $stmt->execute([$groupNumber]);
    $bakGroup = $stmt->fetch();
    if (!$bakGroup) {
        $error = 'Группа ' . $groupNumber . ' не найдена в снимке.';
    } else {
        $sheet = backup_merge_backup_attendance_sheet($bak, (int) $bakGroup['id']);
        if ($dayId > 0) {
            foreach ($sheet['day_rows'] as $dayRow) {
                if ((int) $dayRow['backup_day_id'] === $dayId) {
                    $selectedDay = $dayRow;
                    break;
                }
            }
            if ($selectedDay === null) {
                $error = 'День пропуска не найден в снимке этой группы.';
                $dayId = 0;
            }
        }
    }
}

$pageTitle = 'Пропуски из снимка БД';
$showHeader = true;
$basePath = '../';
$currentAdminTab = 'backup_merge';
require __DIR__ . '/../includes/header.php';

$backGroupUrl = 'backup_merge.php' . ($groupNumber !== '' ? ('?group=' . rawurlencode($groupNumber)) : '');
$formatDate = static function (string $date): string {
    $ts = strtotime($date);

    return $ts ? date('d.m.Y', $ts) : $date;
};
?>

<div class="dashboard dashboard--wide">
    <section class="panel">
        <div class="panel__header">
            <div>
                <h1>Пропуски из снимка</h1>
                <p class="text-muted">
                    Только просмотр данных второй БД
                    <?php if ($groupNumber !== ''): ?>
                        · группа <?= e($groupNumber) ?>
                    <?php endif; ?>
                    <?php if ($sheet): ?>
                        · период <?= e($formatDate($sheet['from_date'])) ?>
                        — <?= e($formatDate(date('Y-m-d', strtotime($sheet['to_date_exclusive'] . ' -1 day')))) ?>
                    <?php endif; ?>
                </p>
            </div>
            <a href="<?= e($backGroupUrl) ?>" class="btn btn--ghost">← К снимку группы</a>
        </div>
    </section>

    <?php if ($error): ?>
        <section class="panel">
            <div class="alert alert--error"><?= e($error) ?></div>
        </section>
    <?php elseif ($selectedDay !== null): ?>
        <section class="panel">
            <div class="panel__header">
                <div>
                    <h2><?= e($formatDate((string) $selectedDay['attendance_date'])) ?></h2>
                    <p class="text-muted">Записей: <?= (int) $selectedDay['entries_count'] ?></p>
                </div>
                <a class="btn btn--small"
                   href="backup_attendance.php?group=<?= rawurlencode($groupNumber) ?>">← Все дни</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th>Студент</th>
                        <th>Уваж.</th>
                        <th>Неуваж.</th>
                        <th>Причина</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if ($selectedDay['entries'] === []): ?>
                        <tr><td colspan="4" class="text-muted">Нет записей за этот день.</td></tr>
                    <?php else: ?>
                        <?php foreach ($selectedDay['entries'] as $entry): ?>
                            <tr>
                                <td><?= e((string) $entry['name']) ?></td>
                                <td><?= (int) $entry['excused'] ?></td>
                                <td><?= (int) $entry['unexcused'] ?></td>
                                <td><?= e((string) ($entry['reason_name'] !== '' ? $entry['reason_name'] : '—')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php elseif ($sheet !== null): ?>
        <section class="panel">
            <div class="panel__header panel__header--compact">
                <div>
                    <h2>Сводка по студентам</h2>
                    <p class="text-muted" style="margin:0.35rem 0 0;">
                        Дней: <?= (int) $sheet['days'] ?>,
                        записей: <?= (int) $sheet['entries'] ?>,
                        уваж. часов: <?= (int) $sheet['excused'] ?>,
                        неуваж.: <?= (int) $sheet['unexcused'] ?>.
                    </p>
                </div>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th>ФИО (снимок)</th>
                        <th>Дней</th>
                        <th>Уваж.</th>
                        <th>Неуваж.</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($sheet['students'] as $student): ?>
                        <?php if ((int) $student['days'] === 0 && (int) $student['excused'] === 0 && (int) $student['unexcused'] === 0) {
                            continue;
                        } ?>
                        <tr>
                            <td><?= e((string) $student['full_name']) ?></td>
                            <td><?= (int) $student['days'] ?></td>
                            <td><?= (int) $student['excused'] ?></td>
                            <td><?= (int) $student['unexcused'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($sheet['entries'] === 0): ?>
                        <tr><td colspan="4" class="text-muted">В снимке нет пропусков за выбранный период.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel" style="margin-top:1.5rem;">
            <div class="panel__header panel__header--compact">
                <h2>Дни пропусков</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th>Дата</th>
                        <th>Уч. год</th>
                        <th>Записей</th>
                        <th></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if ($sheet['day_rows'] === []): ?>
                        <tr><td colspan="4" class="text-muted">Нет дней в снимке.</td></tr>
                    <?php else: ?>
                        <?php foreach ($sheet['day_rows'] as $dayRow): ?>
                            <tr>
                                <td><?= e($formatDate((string) $dayRow['attendance_date'])) ?></td>
                                <td><?= e((string) $dayRow['academic_year']) ?></td>
                                <td><?= (int) $dayRow['entries_count'] ?></td>
                                <td>
                                    <a class="btn btn--small"
                                       href="backup_attendance.php?group=<?= rawurlencode($groupNumber) ?>&day_id=<?= (int) $dayRow['backup_day_id'] ?>">
                                        Открыть
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
