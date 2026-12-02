<?php

declare(strict_types=1);

require_once __DIR__ . '/../attendance.php';
require_once __DIR__ . '/../organization.php';
require_once __DIR__ . '/../students.php';
require_once __DIR__ . '/../pdf.php';

function curator_attendance_pdf_filename(string $groupNumber, string $month): string
{
    $safeGroup = preg_replace('/[^\w\-]+/u', '_', $groupNumber) ?: 'group';
    $safeMonth = preg_replace('/[^\d\-]+/', '', $month) ?: 'month';

    return 'propuski_gruppa_' . $safeGroup . '_' . $safeMonth . '.pdf';
}

function curator_attendance_pdf_styles(int $studentsOnSheet = 20): string
{
    // A4 landscape ≈ 285mm usable width; дата 16mm → остальное на колонки студентов.
    $usable = 285.0 - 16.0;
    $colMm = max(7.0, min(12.0, round($usable / max(1, $studentsOnSheet), 1)));
    $headerMm = 42.0;
    $textMm = 38.0;

    return <<<CSS
@page { size: A4 landscape; margin: 8mm 6mm 10mm; }

body {
    font-family: DejaVu Sans, sans-serif;
    font-size: 8pt;
    color: #111;
    line-height: 1.25;
}

.pdf-header-org {
    font-size: 8.5pt;
    text-align: center;
    margin: 0 0 1.5mm;
    color: #333;
}

.pdf-header-title {
    font-size: 12pt;
    font-weight: bold;
    text-align: center;
    margin: 0 0 2mm;
}

.pdf-header-meta {
    font-size: 8pt;
    text-align: center;
    margin: 0 0 4mm;
    color: #333;
}

.pdf-sheet {
    page-break-after: always;
}

.pdf-sheet:last-child {
    page-break-after: auto;
}

.pdf-table {
    width: auto;
    max-width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
    font-size: 7pt;
}

.pdf-table th,
.pdf-table td {
    border: 0.45pt solid #333;
    padding: 0.8mm 0.3mm;
    vertical-align: middle;
    word-wrap: break-word;
    overflow-wrap: break-word;
}

.pdf-table th {
    background: #f0f0f0;
    font-weight: bold;
}

.pdf-table__date {
    width: 16mm;
    max-width: 16mm;
    text-align: left;
    white-space: nowrap;
    font-size: 7pt;
    vertical-align: middle;
}

.pdf-table__student {
    width: {$colMm}mm;
    max-width: {$colMm}mm;
    height: {$headerMm}mm;
    vertical-align: bottom;
    text-align: left;
    overflow: visible;
    padding: 0.4mm 0.15mm;
}

.pdf-student-rot {
    width: {$textMm}mm;
    min-width: {$textMm}mm;
    margin-top: {$textMm}mm;
    margin-left: 1.2mm;
    transform: rotate(-90deg);
    transform-origin: top left;
}

.pdf-student-name {
    display: block;
    width: {$textMm}mm;
    min-width: {$textMm}mm;
    font-size: 6pt;
    line-height: 1.15;
    font-weight: bold;
    color: #111;
    white-space: nowrap;
}

.pdf-table__cell {
    width: {$colMm}mm;
    max-width: {$colMm}mm;
    text-align: center;
    font-size: 6.5pt;
}

.pdf-table__totals th,
.pdf-table__totals td {
    background: #e8e8e8;
    font-weight: bold;
}

.pdf-empty {
    color: #999;
}

.pdf-note {
    margin-top: 3mm;
    font-size: 7pt;
    color: #555;
}

.pdf-summary {
    margin-top: 4mm;
    font-size: 8pt;
}

.pdf-summary strong {
    font-weight: bold;
}

.pdf-unexcused {
    margin-top: 3mm;
    font-size: 7.5pt;
}

.pdf-unexcused ul {
    margin: 1mm 0 0;
    padding-left: 4mm;
}
CSS;
}

function curator_attendance_pdf_student_th(string $fullName): string
{
    $label = person_last_first_name($fullName);

    return '<th class="pdf-table__student"><div class="pdf-student-rot">'
        . '<span class="pdf-student-name">' . e($label) . '</span>'
        . '</div></th>';
}

/**
 * @param list<array<string,mixed>> $studentsChunk
 */
function curator_attendance_pdf_render_table_chunk(
    array $studentsChunk,
    array $journal,
    array $monthTotals
): string {
    $html = '<table class="pdf-table"><thead><tr>';
    $html .= '<th class="pdf-table__date">Дата</th>';
    foreach ($studentsChunk as $student) {
        $html .= curator_attendance_pdf_student_th((string) ($student['full_name'] ?? ''));
    }
    $html .= '</tr></thead><tbody>';

    foreach ($journal['days'] as $day) {
        $dayId = (int) $day['id'];
        $html .= '<tr>';
        $html .= '<td class="pdf-table__date"><strong>'
            . e(format_attendance_date((string) $day['attendance_date']))
            . '</strong></td>';
        foreach ($studentsChunk as $student) {
            $studentId = (int) $student['id'];
            $entry = $journal['entries'][$dayId][$studentId] ?? null;
            $html .= '<td class="pdf-table__cell">';
            if ($entry === null) {
                $html .= '<span class="pdf-empty">—</span>';
            } else {
                $excused = (int) ($entry['excused_lessons'] ?? 0);
                $unexcused = (int) ($entry['unexcused_lessons'] ?? 0);
                $html .= $excused . ' / ' . $unexcused;
                $reason = trim((string) ($entry['reason_name'] ?? ''));
                if ($excused > 0 && $reason !== '') {
                    $html .= '<br><span class="pdf-empty">'
                        . e(format_attendance_reason_short($reason))
                        . '</span>';
                }
            }
            $html .= '</td>';
        }
        $html .= '</tr>';
    }

    $html .= '<tr class="pdf-table__totals">';
    $html .= '<th class="pdf-table__date">Итого</th>';
    foreach ($studentsChunk as $student) {
        $studentId = (int) $student['id'];
        $total = $monthTotals[$studentId] ?? ['excused_lessons' => 0, 'unexcused_lessons' => 0];
        $excused = (int) ($total['excused_lessons'] ?? 0);
        $unexcused = (int) ($total['unexcused_lessons'] ?? 0);
        $html .= '<td class="pdf-table__cell">';
        if ($excused > 0 || $unexcused > 0) {
            $html .= $excused . ' / ' . $unexcused;
        } else {
            $html .= '<span class="pdf-empty">—</span>';
        }
        $html .= '</td>';
    }
    $html .= '</tr></tbody></table>';

    return $html;
}

/**
 * @param array<string,mixed> $group
 * @param list<array<string,mixed>> $students
 * @param array{days:list<array<string,mixed>>,entries:array} $journal
 * @param array<int,array<string,mixed>> $monthTotals
 * @param array<string,mixed>|null $monthSummary
 */
function curator_attendance_pdf_render_html(
    array $group,
    array $students,
    string $year,
    string $month,
    array $journal,
    array $monthTotals,
    ?array $monthSummary = null,
    string $curatorName = ''
): string {
    $orgName = trim((string) (get_organization()['name'] ?? ''));
    $groupNumber = (string) ($group['number'] ?? '');
    $specialty = trim((string) ($group['specialty_name'] ?? ''));
    $specialtyCode = trim((string) ($group['specialty_code'] ?? ''));
    $monthLabel = format_attendance_month($month);
    $curatorName = trim($curatorName);

    $metaParts = [
        'Группа ' . $groupNumber,
    ];
    if ($specialty !== '') {
        $metaParts[] = $specialty . ($specialtyCode !== '' ? ' (' . $specialtyCode . ')' : '');
    }
    $metaParts[] = 'учебный год ' . $year;
    $metaParts[] = $monthLabel;
    if ($curatorName !== '') {
        $metaParts[] = 'куратор: ' . person_last_first_name($curatorName);
    }
    $metaParts[] = 'студентов: ' . count($students);

    $studentCount = count($students);
    // С повёрнутыми ФИ на лист A4 landscape обычно вмещается вся группа ~20–25.
    $perSheet = 24;
    $chunks = $students === [] ? [] : array_chunk($students, $perSheet);
    $stylesFor = max(1, min($perSheet, max(1, $studentCount)));

    $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'
        . curator_attendance_pdf_styles($stylesFor)
        . '</style></head><body>';

    $header = '';
    if ($orgName !== '') {
        $header .= '<div class="pdf-header-org">' . e($orgName) . '</div>';
    }
    $header .= '<div class="pdf-header-title">Информация о пропусках занятий</div>';
    $header .= '<div class="pdf-header-meta">' . e(implode(' · ', $metaParts)) . '</div>';

    if ($students === [] || empty($journal['days'])) {
        $html .= $header;
        $html .= '<p>За ' . e($monthLabel) . ' записей о пропусках нет.</p></body></html>';

        return $html;
    }

    $sheetCount = count($chunks);

    foreach ($chunks as $sheetIndex => $chunk) {
        $html .= '<div class="pdf-sheet">';
        $html .= $header;
        if ($sheetCount > 1) {
            $from = $sheetIndex * $perSheet + 1;
            $to = $from + count($chunk) - 1;
            $html .= '<div class="pdf-header-meta">Лист '
                . ($sheetIndex + 1) . ' из ' . $sheetCount
                . ' (студенты ' . $from . '–' . $to . ')</div>';
        }
        $html .= curator_attendance_pdf_render_table_chunk($chunk, $journal, $monthTotals);
        $html .= '<div class="pdf-note">В ячейке: уважительные / неуважительные (уроки). '
            . 'Под числами — сокращение причины уважительного пропуска.</div>';
        $html .= '</div>';
    }

    $unexcusedStudents = [];
    foreach ($students as $student) {
        $studentId = (int) $student['id'];
        $unexcused = (int) ($monthTotals[$studentId]['unexcused_lessons'] ?? 0);
        if ($unexcused <= 0) {
            continue;
        }
        $unexcusedStudents[] = [
            'name' => person_last_first_name((string) $student['full_name']),
            'count' => $unexcused,
        ];
    }
    usort(
        $unexcusedStudents,
        static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['name'], $b['name'])
    );

    $html .= '<div class="pdf-sheet">';
    $html .= $header;
    $html .= '<div class="pdf-unexcused"><strong>Неуважительные пропуски за '
        . e($monthLabel) . '</strong>';
    if ($unexcusedStudents === []) {
        $html .= '<p>Студентов с неуважительными пропусками в этом месяце нет.</p>';
    } else {
        $html .= '<ul>';
        foreach ($unexcusedStudents as $row) {
            $html .= '<li>' . e($row['name']) . ' — ' . (int) $row['count'] . '</li>';
        }
        $html .= '</ul>';
    }
    $html .= '</div>';

    if ($monthSummary !== null) {
        $html .= '<div class="pdf-summary"><strong>Сводка за ' . e($monthLabel) . '</strong><br>';
        $html .= 'Всего пропусков: ' . (int) $monthSummary['total']
            . ' · уважительных: ' . (int) $monthSummary['excused']
            . ' · неуважительных: ' . (int) $monthSummary['unexcused'] . '<br>';
        $html .= 'На одного студента: всего ' . e((string) $monthSummary['per_student_total'])
            . ' · уважит. ' . e((string) $monthSummary['per_student_excused'])
            . ' · неуважит. ' . e((string) $monthSummary['per_student_unexcused'])
            . ' (÷ ' . (int) $monthSummary['student_count'] . ' студ.)';
        $html .= '</div>';
    }
    $html .= '</div>';

    $html .= '</body></html>';

    return $html;
}

function stream_curator_attendance_pdf(int $groupId, string $month): void
{
    $group = get_group_by_id($groupId);
    if ($group === null) {
        http_response_code(404);
        echo 'Группа не найдена.';
        exit;
    }

    $year = get_default_academic_year();
    $month = resolve_attendance_month($year, $month);
    $students = get_students_by_group($groupId);
    $journal = get_attendance_journal($groupId, $year, $month);
    $monthTotals = build_attendance_month_totals($students, $journal);
    $monthSummary = build_attendance_month_summary($students, $monthTotals);

    $curatorName = trim((string) ($group['curator_name'] ?? ''));
    if ($curatorName === '') {
        $curatorName = trim((string) (current_user()['full_name'] ?? ''));
    }

    $html = curator_attendance_pdf_render_html(
        $group,
        $students,
        $year,
        $month,
        $journal,
        $monthTotals,
        $monthSummary,
        $curatorName
    );
    $pdf = render_html_to_pdf($html, 'landscape');
    $filename = curator_attendance_pdf_filename((string) $group['number'], $month);

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . (string) strlen($pdf));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');
    echo $pdf;
    exit;
}
