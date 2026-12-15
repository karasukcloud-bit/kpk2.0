<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance.php';
require_once __DIR__ . '/../includes/teacher_digital_report.php';

require_teacher_panel();

$user = current_user();
$teacherId = (int) ($user['id'] ?? 0);
$teacherName = trim((string) ($user['full_name'] ?? ''));

$activePeriod = get_active_gradebook_period();
$year = normalize_academic_year((string) ($_GET['year'] ?? '')) ?? $activePeriod['academic_year'];
$viewSem = (string) ($_GET['sem'] ?? '');
if (!in_array($viewSem, ['1', '2', 'year'], true)) {
    $viewSem = normalize_gradebook_semester((string) $activePeriod['semester']);
}

$manualBrsAvailable = is_manual_brs_gradebook_active();
$source = $manualBrsAvailable
    ? resolve_grades_source(isset($_GET['source']) ? (string) $_GET['source'] : 'manual_brs')
    : 'journal';

$yearOptions = get_last_academic_years($activePeriod['academic_year'], 4);
$report = build_teacher_digital_report($teacherId, $year, $viewSem, $source);
$rows = $report['rows'];
$totals = $report['totals'];

$periodCaption = $viewSem === 'year'
    ? 'весь учебный год'
    : semester_label($viewSem);
$sourceLabel = $source === 'manual_brs'
    ? 'Оценки из модуля «Ручное БРС».'
    : 'Оценки из электронного журнала.';

$query = static function (array $overrides = []) use ($year, $viewSem, $source): string {
    return http_build_query(array_merge([
        'year' => $year,
        'sem' => $viewSem,
        'source' => $source,
    ], $overrides));
};

$pageTitle = 'Цифровой отчёт — Панель преподавателя';
$showHeader = true;
$basePath = '../';
$currentTeacherTab = 'digital_report';
require __DIR__ . '/../includes/header.php';
?>

<div class="dashboard dashboard--wide teacher-digital-report-page">
<script>
(() => {
    const KEY = 'kpk.teacher.digital_report';
    const keys = ['year', 'sem', 'source'];
    const params = new URLSearchParams(window.location.search);
    const hasExplicit = keys.some((k) => params.has(k));
    try {
        if (!hasExplicit) {
            const saved = JSON.parse(window.localStorage.getItem(KEY) || 'null');
            if (saved && typeof saved === 'object') {
                const next = new URLSearchParams();
                keys.forEach((k) => {
                    if (saved[k] != null && String(saved[k]) !== '') {
                        next.set(k, String(saved[k]));
                    }
                });
                if ([...next.keys()].length > 0) {
                    window.location.replace(window.location.pathname + '?' + next.toString());
                    return;
                }
            }
        }
    } catch (e) {}

    try {
        window.localStorage.setItem(KEY, JSON.stringify({
            year: <?= json_encode($year, JSON_UNESCAPED_UNICODE) ?>,
            sem: <?= json_encode($viewSem, JSON_UNESCAPED_UNICODE) ?>,
            source: <?= json_encode($source, JSON_UNESCAPED_UNICODE) ?>,
        }));
    } catch (e) {}
})();
</script>

    <section class="panel teacher-digital-no-print">
        <div class="panel__header">
            <div>
                <h1>Панель преподавателя</h1>
                <p class="text-muted">Сводка успеваемости по предметам, которые вы ведёте</p>
            </div>
        </div>
        <?php require __DIR__ . '/../includes/teacher_nav.php'; ?>
    </section>

    <section class="panel teacher-digital-print-header" hidden>
        <h2>Цифровой отчёт</h2>
        <p class="text-muted">
            <?= e($teacherName) ?> · <?= e($year) ?> · <?= e($periodCaption) ?>
        </p>
    </section>

    <section class="panel">
        <div class="panel__header panel__header--compact">
            <div>
                <h2>Цифровой отчёт</h2>
                <p class="text-muted">
                    <?= e($year) ?> · <?= e($periodCaption) ?>.
                    <?= e($sourceLabel) ?>
                    Данные обновляются автоматически при выставлении оценок.
                </p>
            </div>
            <div class="summary-export-actions teacher-digital-no-print">
                <button type="button" class="btn btn--ghost btn--sm" data-teacher-digital-print>Печать</button>
            </div>
        </div>

        <div class="summary-report-filters teacher-digital-no-print">
            <?php if ($manualBrsAvailable): ?>
            <div class="summary-report-filters__group">
                <span class="summary-report-filters__label">Источник оценок</span>
                <div class="summary-report-filters__tabs">
                    <a href="digital_report.php?<?= e($query(['source' => 'manual_brs'])) ?>"
                       class="summary-report-filters__tab<?= $source === 'manual_brs' ? ' is-active' : '' ?>">
                        Ручное БРС
                    </a>
                    <a href="digital_report.php?<?= e($query(['source' => 'journal'])) ?>"
                       class="summary-report-filters__tab<?= $source === 'journal' ? ' is-active' : '' ?>">
                        Электронный журнал
                    </a>
                </div>
            </div>
            <?php endif; ?>

            <div class="summary-report-filters__group">
                <span class="summary-report-filters__label">Учебный год</span>
                <div class="summary-report-filters__tabs">
                    <?php foreach ($yearOptions as $optYear): ?>
                    <a href="digital_report.php?<?= e($query(['year' => $optYear])) ?>"
                       class="summary-report-filters__tab<?= $year === $optYear ? ' is-active' : '' ?>">
                        <?= e($optYear) ?>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="summary-report-filters__group">
                <span class="summary-report-filters__label">Период</span>
                <div class="summary-report-filters__tabs">
                    <a href="digital_report.php?<?= e($query(['sem' => '1'])) ?>"
                       class="summary-report-filters__tab<?= $viewSem === '1' ? ' is-active' : '' ?>">
                        1 семестр
                    </a>
                    <a href="digital_report.php?<?= e($query(['sem' => '2'])) ?>"
                       class="summary-report-filters__tab<?= $viewSem === '2' ? ' is-active' : '' ?>">
                        2 семестр
                    </a>
                    <a href="digital_report.php?<?= e($query(['sem' => 'year'])) ?>"
                       class="summary-report-filters__tab<?= $viewSem === 'year' ? ' is-active' : '' ?>">
                        Весь год
                    </a>
                </div>
            </div>
        </div>
    </section>

    <?php if ($report['empty']): ?>
    <section class="panel">
        <p class="text-muted">
            Нет выставленных оценок по вашим предметам за выбранный период.
            Закрепите предметы в учебном плане и выставьте итоги в
            <?= $source === 'manual_brs' ? 'ручном БРС' : 'электронном журнале' ?>.
        </p>
    </section>
    <?php else: ?>
    <section class="panel panel--info">
        <h2>Сводка за период</h2>
        <div class="admin-stats-grid summary-college-kpis">
            <div class="admin-stat-card">
                <div class="admin-stat-card__value"><?= e((string) $totals['absolute_percent']) ?>%</div>
                <div class="admin-stat-card__label">Абс. успеваемость</div>
            </div>
            <div class="admin-stat-card">
                <div class="admin-stat-card__value"><?= e((string) $totals['quality_percent']) ?>%</div>
                <div class="admin-stat-card__label">Кач. успеваемость</div>
            </div>
            <div class="admin-stat-card">
                <div class="admin-stat-card__value"><?= e(number_format((float) $totals['average_grade'], 2, '.', '')) ?></div>
                <div class="admin-stat-card__label">Средний балл</div>
            </div>
            <div class="admin-stat-card">
                <div class="admin-stat-card__value"><?= (int) $totals['assessed'] ?></div>
                <div class="admin-stat-card__label">Оценок</div>
            </div>
        </div>
        <p class="text-muted">
            «5»: <?= (int) ($totals['grade_counts'][5] ?? 0) ?> ·
            «4»: <?= (int) ($totals['grade_counts'][4] ?? 0) ?> ·
            «3»: <?= (int) ($totals['grade_counts'][3] ?? 0) ?> ·
            «2»: <?= (int) ($totals['grade_counts'][2] ?? 0) ?>.
            Абсолютная — доля оценок «3» и выше; качественная — доля «4» и «5».
        </p>
    </section>

    <section class="panel">
        <div class="summary-table-toolbar">
            <h2>По предметам и группам</h2>
            <div
                class="summary-export-actions teacher-digital-no-print"
                data-teacher-digital-export
                data-export-url="digital_report_export.php"
                data-year="<?= e($year) ?>"
                data-sem="<?= e($viewSem) ?>"
                data-source="<?= e($source) ?>"
                data-csrf="<?= e(csrf_token()) ?>"
            >
                <button type="button" class="btn btn--secondary btn--sm" data-export-format="pdf">Скачать PDF</button>
                <button type="button" class="btn btn--secondary btn--sm" data-export-format="excel">Скачать Excel</button>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table summary-groups-table" data-teacher-digital-table>
                <thead>
                    <tr>
                        <th>№</th>
                        <th>Группа</th>
                        <th>Предмет</th>
                        <th>Оценок</th>
                        <th>«5»</th>
                        <th>«4»</th>
                        <th>«3»</th>
                        <th>«2»</th>
                        <th>Абс. усп.</th>
                        <th>Кач. усп.</th>
                        <th>Ср. балл</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $index => $row): ?>
                    <tr data-row-key="<?= e((string) $row['key']) ?>">
                        <td><?= $index + 1 ?></td>
                        <td><?= e((string) $row['group_number']) ?></td>
                        <td>
                            <?= e((string) $row['subject_name']) ?>
                            <?php if (!empty($row['is_part'])): ?>
                                <span class="badge badge--role">раздел</span>
                            <?php endif; ?>
                        </td>
                        <td><?= (int) $row['assessed'] ?></td>
                        <td><?= (int) ($row['grade_counts'][5] ?? 0) ?></td>
                        <td><?= (int) ($row['grade_counts'][4] ?? 0) ?></td>
                        <td><?= (int) ($row['grade_counts'][3] ?? 0) ?></td>
                        <td><?= (int) ($row['grade_counts'][2] ?? 0) ?></td>
                        <td><?= e((string) $row['absolute_percent']) ?>%</td>
                        <td><?= e((string) $row['quality_percent']) ?>%</td>
                        <td><?= e(number_format((float) $row['average_grade'], 2, '.', '')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th colspan="3">Итого</th>
                        <th><?= (int) $totals['assessed'] ?></th>
                        <th><?= (int) ($totals['grade_counts'][5] ?? 0) ?></th>
                        <th><?= (int) ($totals['grade_counts'][4] ?? 0) ?></th>
                        <th><?= (int) ($totals['grade_counts'][3] ?? 0) ?></th>
                        <th><?= (int) ($totals['grade_counts'][2] ?? 0) ?></th>
                        <th><?= e((string) $totals['absolute_percent']) ?>%</th>
                        <th><?= e((string) $totals['quality_percent']) ?>%</th>
                        <th><?= e(number_format((float) $totals['average_grade'], 2, '.', '')) ?></th>
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>
    <?php endif; ?>
</div>

<script>
document.querySelectorAll('[data-teacher-digital-print]').forEach((button) => {
    button.addEventListener('click', () => window.print());
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
