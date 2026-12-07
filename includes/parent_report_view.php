<?php

declare(strict_types=1);

/** Ожидает: $report (из build_parent_student_report). */
$report = $report ?? null;
if (!is_array($report)) {
    return;
}
$student = $report['student'];
$group = $report['group'];
$period = $report['period'];
?>
<article class="parent-report" data-parent-report-print-area>
    <?php if ($report['org_name'] !== ''): ?>
        <h1 class="parent-report__org"><?= e($report['org_name']) ?></h1>
    <?php endif; ?>
    <h2 class="parent-report__title">Отчёт для родителей</h2>
    <p class="parent-report__meta">
        Студент: <strong><?= e((string) ($student['full_name'] ?? '')) ?></strong><br>
        Группа: <?= e((string) ($group['number'] ?? '')) ?>
        <?php if (!empty($group['specialty_name'])): ?>
            · <?= e((string) $group['specialty_name']) ?>
        <?php endif; ?><br>
        Период: <?= e(semester_label((string) $period['semester'])) ?>
        <?= e((string) $period['academic_year']) ?> учебного года<br>
        Источник оценок: <?= e(parent_report_source_label((string) $report['source'])) ?>
    </p>

    <div class="parent-report__body">
        <section class="parent-report__block parent-report__block--grades">
            <h3>Успеваемость</h3>
            <?php if ($report['subjects'] === []): ?>
                <p class="text-muted">Предметы за период не найдены.</p>
            <?php else: ?>
                <div class="table-wrap parent-report__grades-wrap">
                    <table class="table parent-report__grades-table">
                        <thead>
                            <tr>
                                <th>Предмет</th>
                                <th class="parent-report__grade-col">Оценка</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($report['subjects'] as $item): ?>
                            <tr>
                                <td><?= e($item['name']) ?></td>
                                <td class="parent-report__grade-col<?= ((int) ($item['grade'] ?? 0) === 2) ? ' parent-report__grade--two' : '' ?>">
                                    <?= $item['grade'] !== null ? e((string) $item['grade']) : '—' ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="parent-report__average">
                    Средний балл:
                    <strong><?= $report['average'] !== null ? e((string) $report['average']) : '—' ?></strong>
                </p>
            <?php endif; ?>
        </section>

        <section class="parent-report__block parent-report__block--attendance">
            <h3>Посещаемость</h3>
            <p class="parent-report__attendance-note text-muted">
                За <?= e(semester_label((string) $period['semester'])) ?> текущего учебного года.
            </p>
            <dl class="profile-list parent-report__summary parent-report__summary--attendance">
                <dt>Уважительные пропуски</dt>
                <dd><?= (int) $report['attendance']['excused'] ?></dd>
                <dt>Неуважительные пропуски</dt>
                <dd><?= (int) $report['attendance']['unexcused'] ?></dd>
                <dt>Всего пропусков</dt>
                <dd><?= (int) $report['attendance']['total'] ?></dd>
            </dl>
        </section>

        <?php
        $sanctions = is_array($report['sanctions'] ?? null) ? $report['sanctions'] : [];
        $debts = is_array($report['debts'] ?? null) ? $report['debts'] : [];
        ?>
        <section class="parent-report__block parent-report__block--sanctions">
            <h3>Дисциплинарные взыскания</h3>
            <p class="parent-report__attendance-note text-muted">
                За <?= e(semester_label((string) $period['semester'])) ?> отчётного периода.
            </p>
            <?php if ($sanctions === []): ?>
                <p class="text-muted">Взысканий за отчётный период нет.</p>
            <?php else: ?>
                <ul class="parent-report__list">
                    <?php foreach ($sanctions as $item): ?>
                        <li>
                            <strong><?= e((string) ($item['sanction_type_label'] ?? '')) ?></strong>
                            <?php if (!empty($item['issued_on_label'])): ?>
                                · <?= e((string) $item['issued_on_label']) ?>
                            <?php endif; ?>
                            <?php if (!empty($item['order_number'])): ?>
                                · приказ № <?= e((string) $item['order_number']) ?>
                            <?php endif; ?>
                            <?php if (trim((string) ($item['description'] ?? '')) !== ''): ?>
                                · <?= e((string) $item['description']) ?>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="parent-report__block parent-report__block--debts">
            <h3>Академическая задолженность</h3>
            <p class="parent-report__attendance-note text-muted">
                За прошедшие периоды (не включая текущий отчётный семестр).
            </p>
            <?php if ($debts === []): ?>
                <p class="text-muted">Академических задолженностей за прошедшие периоды нет.</p>
            <?php else: ?>
                <div class="table-wrap parent-report__grades-wrap">
                    <table class="table parent-report__grades-table">
                        <thead>
                            <tr>
                                <th>Предмет</th>
                                <th>Период</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($debts as $item): ?>
                            <tr>
                                <td><?= e((string) ($item['subject_name'] ?? '')) ?></td>
                                <td><?= e((string) ($item['period_label'] ?? '')) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>
</article>
