<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance.php';
require_once __DIR__ . '/../includes/gradebook.php';
require_once __DIR__ . '/../includes/educator/weekday_attendance.php';

require_educator_panel();

$activePeriod = get_active_gradebook_period();
$year = normalize_academic_year((string) ($_GET['year'] ?? '')) ?? $activePeriod['academic_year'];
$viewPeriod = (string) ($_GET['period'] ?? 'year');
if (!in_array($viewPeriod, ['1', '2', 'year'], true)) {
    $viewPeriod = 'year';
}
$sort = (string) ($_GET['sort'] ?? 'days');
if (!in_array($sort, ['days', 'hours', 'unexcused'], true)) {
    $sort = 'days';
}
$weekday = resolve_educator_weekday($_GET['weekday'] ?? null);
$yearOptions = get_last_academic_years($activePeriod['academic_year'], 4);
$weekdayOptions = educator_weekday_options();
$report = build_educator_weekday_attendance_report($weekday, $year, $viewPeriod, $sort);

$periodCaption = $viewPeriod === 'year'
    ? 'весь учебный год'
    : semester_label($viewPeriod);
$weekdayLower = mb_strtolower($report['weekday_label'], 'UTF-8');

$query = static function (array $overrides = []) use ($year, $viewPeriod, $weekday, $sort): string {
    return http_build_query(array_merge(
        ['year' => $year, 'period' => $viewPeriod, 'weekday' => $weekday, 'sort' => $sort],
        $overrides
    ));
};

$sortLabels = [
    'days' => 'по количеству ' . $weekdayLower,
    'hours' => 'по часам',
    'unexcused' => 'по неуважительным',
];

$pageTitle = 'Пропуски по дням недели — Панель воспитателя';
$currentEducatorTab = 'weekday_attendance';
$showHeader = true;
$basePath = '../';
require __DIR__ . '/../includes/header.php';
?>

<div class="dashboard dashboard--wide">
    <section class="panel">
        <div class="panel__header">
            <div>
                <h1>Панель воспитателя</h1>
                <p class="text-muted">
                    Пропуски за все <?= e($weekdayLower) ?>
                    · <?= e($year) ?> · <?= e($periodCaption) ?>
                </p>
            </div>
        </div>
        <?php require __DIR__ . '/../includes/educator_nav.php'; ?>
    </section>

    <section class="panel">
        <form method="get" class="form" style="display:flex;flex-wrap:wrap;gap:1rem;align-items:flex-end;margin-bottom:1.25rem;">
            <input type="hidden" name="sort" value="<?= e($sort) ?>">
            <label>
                <span class="text-muted">День недели</span>
                <select name="weekday">
                    <?php foreach ($weekdayOptions as $option): ?>
                        <option value="<?= (int) $option['value'] ?>"<?= (int) $option['value'] === $weekday ? ' selected' : '' ?>>
                            <?= e((string) $option['label']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                <span class="text-muted">Учебный год</span>
                <select name="year">
                    <?php foreach ($yearOptions as $optionYear): ?>
                        <option value="<?= e($optionYear) ?>"<?= $optionYear === $year ? ' selected' : '' ?>>
                            <?= e($optionYear) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                <span class="text-muted">Период</span>
                <select name="period">
                    <option value="year"<?= $viewPeriod === 'year' ? ' selected' : '' ?>>Весь год</option>
                    <option value="1"<?= $viewPeriod === '1' ? ' selected' : '' ?>><?= e(semester_label('1')) ?></option>
                    <option value="2"<?= $viewPeriod === '2' ? ' selected' : '' ?>><?= e(semester_label('2')) ?></option>
                </select>
            </label>
            <button type="submit" class="btn btn--primary">Показать</button>
        </form>

        <div class="admin-stat-grid" style="margin-bottom:1.25rem;">
            <div class="admin-stat-card">
                <div class="admin-stat-card__label">Дат с пропусками</div>
                <div class="admin-stat-card__value"><?= (int) $report['dates_count'] ?></div>
            </div>
            <div class="admin-stat-card">
                <div class="admin-stat-card__label">Студентов</div>
                <div class="admin-stat-card__value"><?= (int) $report['students_count'] ?></div>
            </div>
            <div class="admin-stat-card">
                <div class="admin-stat-card__label">Уважительные</div>
                <div class="admin-stat-card__value"><?= (int) $report['excused'] ?></div>
            </div>
            <div class="admin-stat-card">
                <div class="admin-stat-card__label">Неуважительные</div>
                <div class="admin-stat-card__value"><?= (int) $report['unexcused'] ?></div>
            </div>
        </div>

        <?php if ($report['days'] === []): ?>
            <p class="text-muted">
                За выбранный период нет пропусков по <?= e($weekdayLower) ?>.
            </p>
        <?php else: ?>
            <div style="margin-bottom:1.75rem;">
                <h2 style="margin:0 0 0.5rem;">Рейтинг студентов</h2>
                <p class="text-muted" style="margin:0 0 0.75rem;">
                    Сортировка: <?= e($sortLabels[$sort] ?? $sortLabels['days']) ?>.
                </p>

                <div class="summary-report-filters" style="margin-bottom:0.85rem;">
                    <div class="summary-report-filters__group">
                        <span class="summary-report-filters__label">Сортировать</span>
                        <div class="summary-report-filters__tabs">
                            <a href="weekday_attendance.php?<?= e($query(['sort' => 'days'])) ?>"
                               class="summary-report-filters__tab<?= $sort === 'days' ? ' is-active' : '' ?>">
                                По количеству <?= e($weekdayLower) ?>
                            </a>
                            <a href="weekday_attendance.php?<?= e($query(['sort' => 'hours'])) ?>"
                               class="summary-report-filters__tab<?= $sort === 'hours' ? ' is-active' : '' ?>">
                                По часам
                            </a>
                            <a href="weekday_attendance.php?<?= e($query(['sort' => 'unexcused'])) ?>"
                               class="summary-report-filters__tab<?= $sort === 'unexcused' ? ' is-active' : '' ?>">
                                По неуважительным
                            </a>
                        </div>
                    </div>
                </div>

                <div class="table-wrap">
                    <table class="table">
                        <thead>
                        <tr>
                            <th>#</th>
                            <th>Студент</th>
                            <th>Группа</th>
                            <th>Дней (<?= e($weekdayLower) ?>)</th>
                            <th>Даты пропусков</th>
                            <th>Часов</th>
                            <th>Уваж.</th>
                            <th>Неуваж.</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($report['rating'] as $row): ?>
                            <tr>
                                <td><?= (int) $row['rank'] ?></td>
                                <td><?= e((string) $row['full_name']) ?></td>
                                <td><?= e((string) $row['group_number']) ?></td>
                                <td<?= $sort === 'days' ? ' style="font-weight:700;"' : '' ?>><?= (int) $row['days'] ?></td>
                                <td><?= e((string) ($row['dates_text'] ?? '')) ?></td>
                                <td<?= $sort === 'hours' ? ' style="font-weight:700;"' : '' ?>><?= (int) $row['hours'] ?></td>
                                <td><?= (int) $row['excused'] ?></td>
                                <td<?= $sort === 'unexcused' ? ' style="font-weight:700;"' : '' ?>><?= (int) $row['unexcused'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <h2>Пропуски по датам</h2>
            <?php foreach ($report['days'] as $day): ?>
                <div style="margin-bottom:1.5rem;">
                    <h3 style="margin:0 0 0.5rem;">
                        <?= e((string) $day['date_label']) ?>
                        <span class="text-muted" style="font-weight:400;">
                            · <?= e($report['weekday_label']) ?>
                            · уваж. <?= (int) $day['excused'] ?>
                            · неуваж. <?= (int) $day['unexcused'] ?>
                        </span>
                    </h3>
                    <div class="table-wrap">
                        <table class="table">
                            <thead>
                            <tr>
                                <th>Группа</th>
                                <th>Студент</th>
                                <th>Уваж.</th>
                                <th>Неуваж.</th>
                                <th>Причина</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($day['entries'] as $entry): ?>
                                <tr>
                                    <td><?= e((string) $entry['group_number']) ?></td>
                                    <td><?= e((string) $entry['full_name']) ?></td>
                                    <td><?= (int) $entry['excused'] > 0 ? (int) $entry['excused'] : '—' ?></td>
                                    <td><?= (int) $entry['unexcused'] > 0 ? (int) $entry['unexcused'] : '—' ?></td>
                                    <td><?= e((string) ($entry['reason_name'] !== '' ? $entry['reason_name'] : '—')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
