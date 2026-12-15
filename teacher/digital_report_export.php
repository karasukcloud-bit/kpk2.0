<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/teacher_digital_report.php';

require_teacher_panel();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Метод не поддерживается.');
}

if (!verify_csrf($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Ошибка безопасности.');
}

$format = (string) ($_POST['format'] ?? 'pdf');
if (!in_array($format, ['pdf', 'excel'], true)) {
    $format = 'pdf';
}

$user = current_user();
$teacherId = (int) ($user['id'] ?? 0);
$teacherName = trim((string) ($user['full_name'] ?? ''));

$manualBrsAvailable = is_manual_brs_gradebook_active();
$source = $manualBrsAvailable
    ? normalize_grades_source((string) ($_POST['source'] ?? 'manual_brs'))
    : 'journal';

$activePeriod = get_active_gradebook_period();
$year = normalize_academic_year((string) ($_POST['year'] ?? '')) ?? $activePeriod['academic_year'];
$viewSem = (string) ($_POST['sem'] ?? '');
if (!in_array($viewSem, ['1', '2', 'year'], true)) {
    http_response_code(400);
    exit('Некорректный период.');
}

$report = build_teacher_digital_report($teacherId, $year, $viewSem, $source);
$rows = $report['rows'];
if ($rows === []) {
    http_response_code(404);
    exit('Нет данных для экспорта.');
}

$orderRaw = (string) ($_POST['order'] ?? '');
$orderKeys = array_values(array_filter(
    array_map('trim', preg_split('/\|/', $orderRaw) ?: []),
    static fn (string $key): bool => $key !== ''
));
$rows = teacher_digital_report_order_rows($rows, $orderKeys);

$periodCaption = $viewSem === 'year'
    ? 'весь учебный год'
    : semester_label($viewSem);
$sourceLabel = $source === 'manual_brs'
    ? 'Оценки из модуля «Ручное БРС»'
    : 'Оценки из электронного журнала';
$caption = $year . ' · ' . $periodCaption . '. ' . $sourceLabel;
$title = 'Цифровой отчёт преподавателя';

stream_teacher_digital_report_export(
    $rows,
    $report['totals'],
    $format,
    $title,
    $caption,
    $teacherName
);
