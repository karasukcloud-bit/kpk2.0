<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance.php';
require_once __DIR__ . '/../includes/gradebook.php';
require_once __DIR__ . '/../includes/educator/weekday_attendance.php';

require_educator_panel();

$activePeriod = get_active_gradebook_period();
$mode = resolve_educator_absence_search_mode($_GET['mode'] ?? null);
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
$selectedDate = resolve_educator_calendar_date($_GET['date'] ?? null);
$studentQuery = trim((string) ($_GET['q'] ?? ''));
$studentId = isset($_GET['student_id']) ? (int) $_GET['student_id'] : 0;

$yearOptions = get_last_academic_years($activePeriod['academic_year'], 4);
$weekdayOptions = educator_weekday_options();

$weekdayReport = null;
$dateReport = null;
$studentMatches = [];
$studentReport = null;

if ($mode === 'date') {
    $dateReport = build_educator_date_absences_report($selectedDate);
} elseif ($mode === 'student') {
    if ($studentId > 0) {
        $studentReport = build_educator_student_absences_report($studentId, $year, $viewPeriod);
    } elseif ($studentQuery !== '') {
        $studentMatches = search_educator_students_with_absences($studentQuery, $year, $viewPeriod);
        if (count($studentMatches) === 1 && (int) $studentMatches[0]['student_id'] > 0) {
            $studentId = (int) $studentMatches[0]['student_id'];
            $studentReport = build_educator_student_absences_report($studentId, $year, $viewPeriod);
            $studentMatches = [];
        }
    }
} else {
    $mode = 'weekday';
    $weekdayReport = build_educator_weekday_attendance_report($weekday, $year, $viewPeriod, $sort);
}

$periodCaption = $viewPeriod === 'year'
    ? 'весь учебный год'
    : semester_label($viewPeriod);

$query = static function (array $overrides = []) use (
    $mode,
    $year,
    $viewPeriod,
    $weekday,
    $sort,
    $selectedDate,
    $studentQuery,
    $studentId
): string {
    $base = [
        'mode' => $mode,
        'year' => $year,
        'period' => $viewPeriod,
        'weekday' => $weekday,
        'sort' => $sort,
        'date' => $selectedDate,
    ];
    if ($studentQuery !== '') {
        $base['q'] = $studentQuery;
    }
    if ($studentId > 0) {
        $base['student_id'] = $studentId;
    }

    return http_build_query(array_merge($base, $overrides));
};

$weekdayLower = $weekdayReport !== null
    ? mb_strtolower($weekdayReport['weekday_label'], 'UTF-8')
    : mb_strtolower(educator_weekday_label($weekday), 'UTF-8');

$sortLabels = [
    'days' => 'по количеству ' . $weekdayLower,
    'hours' => 'по часам',
    'unexcused' => 'по неуважительным',
];

$pageTitle = 'Поиск пропусков — Панель воспитателя';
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
                <p class="text-muted">Поиск пропусков: день недели, дата или студент</p>
            </div>
        </div>
        <?php require __DIR__ . '/../includes/educator_nav.php'; ?>
    </section>

    <section class="panel">
        <div class="summary-report-filters" style="margin-bottom:1.25rem;">
            <div class="summary-report-filters__group">
                <span class="summary-report-filters__label">Режим поиска</span>
                <div class="summary-report-filters__tabs">
                    <a href="weekday_attendance.php?<?= e($query(['mode' => 'weekday', 'student_id' => null, 'q' => null])) ?>"
                       class="summary-report-filters__tab<?= $mode === 'weekday' ? ' is-active' : '' ?>">
                        По дням недели
                    </a>
                    <a href="weekday_attendance.php?<?= e($query(['mode' => 'date', 'student_id' => null, 'q' => null])) ?>"
                       class="summary-report-filters__tab<?= $mode === 'date' ? ' is-active' : '' ?>">
                        По дате
                    </a>
                    <a href="weekday_attendance.php?<?= e($query(['mode' => 'student'])) ?>"
                       class="summary-report-filters__tab<?= $mode === 'student' ? ' is-active' : '' ?>">
                        По студенту
                    </a>
                </div>
            </div>
        </div>

        <?php if ($mode === 'weekday' && $weekdayReport !== null): ?>
            <form method="get" class="form" style="display:flex;flex-wrap:wrap;gap:1rem;align-items:flex-end;margin-bottom:1.25rem;">
                <input type="hidden" name="mode" value="weekday">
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
                    <div class="admin-stat-card__value"><?= (int) $weekdayReport['dates_count'] ?></div>
                </div>
                <div class="admin-stat-card">
                    <div class="admin-stat-card__label">Студентов</div>
                    <div class="admin-stat-card__value"><?= (int) $weekdayReport['students_count'] ?></div>
                </div>
                <div class="admin-stat-card">
                    <div class="admin-stat-card__label">Уважительные</div>
                    <div class="admin-stat-card__value"><?= (int) $weekdayReport['excused'] ?></div>
                </div>
                <div class="admin-stat-card">
                    <div class="admin-stat-card__label">Неуважительные</div>
                    <div class="admin-stat-card__value"><?= (int) $weekdayReport['unexcused'] ?></div>
                </div>
            </div>

            <?php if ($weekdayReport['days'] === []): ?>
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
                            <?php foreach ($weekdayReport['rating'] as $row): ?>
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
                <?php foreach ($weekdayReport['days'] as $day): ?>
                    <div style="margin-bottom:1.5rem;">
                        <h3 style="margin:0 0 0.5rem;">
                            <?= e((string) $day['date_label']) ?>
                            <span class="text-muted" style="font-weight:400;">
                                · <?= e($weekdayReport['weekday_label']) ?>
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

        <?php elseif ($mode === 'date' && $dateReport !== null): ?>
            <form method="get" class="form" style="display:flex;flex-wrap:wrap;gap:1rem;align-items:flex-end;margin-bottom:1.25rem;">
                <input type="hidden" name="mode" value="date">
                <label>
                    <span class="text-muted">Дата</span>
                    <input type="date" name="date" value="<?= e($selectedDate) ?>" required>
                </label>
                <button type="submit" class="btn btn--primary">Показать</button>
            </form>

            <p class="text-muted" style="margin-top:0;">
                <?= e($dateReport['date_label']) ?> · <?= e($dateReport['weekday_label']) ?>
            </p>

            <div class="admin-stat-grid" style="margin-bottom:1.25rem;">
                <div class="admin-stat-card">
                    <div class="admin-stat-card__label">Групп с пропусками</div>
                    <div class="admin-stat-card__value"><?= (int) $dateReport['groups_count'] ?></div>
                </div>
                <div class="admin-stat-card">
                    <div class="admin-stat-card__label">Студентов</div>
                    <div class="admin-stat-card__value"><?= (int) $dateReport['students_count'] ?></div>
                </div>
                <div class="admin-stat-card">
                    <div class="admin-stat-card__label">Уважительные</div>
                    <div class="admin-stat-card__value"><?= (int) $dateReport['excused'] ?></div>
                </div>
                <div class="admin-stat-card">
                    <div class="admin-stat-card__label">Неуважительные</div>
                    <div class="admin-stat-card__value"><?= (int) $dateReport['unexcused'] ?></div>
                </div>
            </div>

            <?php if ($dateReport['groups'] === []): ?>
                <p class="text-muted">За выбранную дату пропусков нет.</p>
            <?php else: ?>
                <h2 style="margin:0 0 0.75rem;">По группам</h2>
                <div class="table-wrap" style="margin-bottom:1.75rem;">
                    <table class="table">
                        <thead>
                        <tr>
                            <th>Группа</th>
                            <th>Студентов</th>
                            <th>Часов</th>
                            <th>Уваж.</th>
                            <th>Неуваж.</th>
                            <th>Причины</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($dateReport['groups'] as $group): ?>
                            <tr>
                                <td><?= e((string) $group['group_number']) ?></td>
                                <td><?= (int) $group['students_count'] ?></td>
                                <td><?= (int) $group['hours'] ?></td>
                                <td><?= (int) $group['excused'] > 0 ? (int) $group['excused'] : '—' ?></td>
                                <td><?= (int) $group['unexcused'] > 0 ? (int) $group['unexcused'] : '—' ?></td>
                                <td><?= e((string) $group['reasons_text']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <h2 style="margin:0 0 0.75rem;">Детализация</h2>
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
                        <?php foreach ($dateReport['entries'] as $entry): ?>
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
            <?php endif; ?>

        <?php else: ?>
            <form method="get" class="form" style="display:flex;flex-wrap:wrap;gap:1rem;align-items:flex-end;margin-bottom:1.25rem;">
                <input type="hidden" name="mode" value="student">
                <label style="min-width:16rem;flex:1;">
                    <span class="text-muted">ФИО студента</span>
                    <input type="text" name="q" value="<?= e($studentQuery) ?>" placeholder="Начните вводить фамилию…" required>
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
                <button type="submit" class="btn btn--primary">Найти</button>
            </form>

            <?php if ($studentMatches !== []): ?>
                <h2 style="margin:0 0 0.75rem;">Найденные студенты</h2>
                <p class="text-muted">Выберите студента, чтобы открыть все его пропуски за период.</p>
                <div class="table-wrap" style="margin-bottom:1.5rem;">
                    <table class="table">
                        <thead>
                        <tr>
                            <th>Студент</th>
                            <th>Группа</th>
                            <th>Записей пропусков</th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($studentMatches as $match): ?>
                            <tr>
                                <td><?= e((string) $match['full_name']) ?></td>
                                <td><?= e((string) $match['group_number']) ?></td>
                                <td><?= (int) $match['absences'] ?></td>
                                <td>
                                    <?php if ((int) $match['student_id'] > 0): ?>
                                        <a class="btn btn--primary btn--sm"
                                           href="weekday_attendance.php?<?= e($query([
                                               'mode' => 'student',
                                               'student_id' => (int) $match['student_id'],
                                               'q' => (string) $match['full_name'],
                                           ])) ?>">
                                            Открыть
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted">Нет id</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php elseif ($studentQuery !== '' && $studentId <= 0): ?>
                <p class="text-muted">Студенты с пропусками по запросу «<?= e($studentQuery) ?>» не найдены.</p>
            <?php endif; ?>

            <?php if ($studentReport !== null): ?>
                <?php if (!$studentReport['found']): ?>
                    <p class="text-muted">Студент не найден.</p>
                <?php else: ?>
                    <h2 style="margin:0 0 0.35rem;">
                        <?= e((string) $studentReport['full_name']) ?>
                        <?php if ($studentReport['group_number'] !== ''): ?>
                            <span class="text-muted" style="font-weight:400;">· группа <?= e((string) $studentReport['group_number']) ?></span>
                        <?php endif; ?>
                    </h2>
                    <p class="text-muted" style="margin-top:0;">
                        <?= e($year) ?> · <?= e($periodCaption) ?>
                    </p>

                    <div class="admin-stat-grid" style="margin-bottom:1.25rem;">
                        <div class="admin-stat-card">
                            <div class="admin-stat-card__label">Дней с пропусками</div>
                            <div class="admin-stat-card__value"><?= (int) $studentReport['days_count'] ?></div>
                        </div>
                        <div class="admin-stat-card">
                            <div class="admin-stat-card__label">Часов</div>
                            <div class="admin-stat-card__value"><?= (int) $studentReport['hours'] ?></div>
                        </div>
                        <div class="admin-stat-card">
                            <div class="admin-stat-card__label">Уважительные</div>
                            <div class="admin-stat-card__value"><?= (int) $studentReport['excused'] ?></div>
                        </div>
                        <div class="admin-stat-card">
                            <div class="admin-stat-card__label">Неуважительные</div>
                            <div class="admin-stat-card__value"><?= (int) $studentReport['unexcused'] ?></div>
                        </div>
                    </div>

                    <?php if ($studentReport['entries'] === []): ?>
                        <p class="text-muted">За выбранный период пропусков нет.</p>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="table">
                                <thead>
                                <tr>
                                    <th>Дата</th>
                                    <th>День недели</th>
                                    <th>Группа</th>
                                    <th>Уваж.</th>
                                    <th>Неуваж.</th>
                                    <th>Причина</th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($studentReport['entries'] as $entry): ?>
                                    <tr>
                                        <td><?= e((string) $entry['date_label']) ?></td>
                                        <td><?= e((string) $entry['weekday_label']) ?></td>
                                        <td><?= e((string) $entry['group_number']) ?></td>
                                        <td><?= (int) $entry['excused'] > 0 ? (int) $entry['excused'] : '—' ?></td>
                                        <td><?= (int) $entry['unexcused'] > 0 ? (int) $entry['unexcused'] : '—' ?></td>
                                        <td><?= e((string) ($entry['reason_name'] !== '' ? $entry['reason_name'] : '—')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            <?php elseif ($studentQuery === '' && $studentId <= 0): ?>
                <p class="text-muted">Введите ФИО студента и выберите период.</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
