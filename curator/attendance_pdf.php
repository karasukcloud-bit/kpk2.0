<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/students.php';
require_once __DIR__ . '/../includes/attendance/curator_attendance_pdf.php';

require_curator_panel();

$ctx = resolve_curator_group_context(isset($_GET['group_id']) ? (int) $_GET['group_id'] : null);
$groupId = (int) ($ctx['group_id'] ?? 0);
$group = $ctx['group'] ?? null;

if ($group === null || $groupId < 1) {
    flash_set('error', 'Выберите группу для выгрузки PDF.');
    header('Location: attendance.php');
    exit;
}

$year = get_default_academic_year();
$month = resolve_attendance_month($year, $_GET['month'] ?? null);

stream_curator_attendance_pdf($groupId, $month);
