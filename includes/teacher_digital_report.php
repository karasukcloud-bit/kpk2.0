<?php

declare(strict_types=1);

require_once __DIR__ . '/profile.php';
require_once __DIR__ . '/gradebook.php';
require_once __DIR__ . '/students.php';
require_once __DIR__ . '/organization.php';
require_once __DIR__ . '/pdf.php';
require_once __DIR__ . '/summary_table_export.php';
require_once __DIR__ . '/curriculum_subgroups.php';

/**
 * Цифровой отчёт преподавателя: сводка успеваемости по закреплённым предметам.
 * Считается «на лету» из оценок (ручное БРС / журнал) — без отдельного сохранения.
 *
 * @return array{
 *   rows: list<array<string,mixed>>,
 *   totals: array<string,mixed>,
 *   source: string,
 *   empty: bool
 * }
 */
function build_teacher_digital_report(
    int $teacherId,
    string $academicYear,
    string $viewSem,
    ?string $source = null
): array {
    $manualBrs = is_manual_brs_gradebook_active();
    if ($source === null || $source === '') {
        $source = $manualBrs ? 'manual_brs' : 'journal';
    }
    $source = normalize_grades_source($source);

    $isYear = $viewSem === 'year' || $viewSem === 'both';
    $semesters = $isYear ? ['1', '2'] : [normalize_gradebook_semester($viewSem)];

    $assignments = get_teacher_assigned_subjects($teacherId, $academicYear);
    $emptyTotals = teacher_digital_report_empty_bucket();

    if ($assignments === []) {
        return [
            'rows' => [],
            'totals' => teacher_digital_report_finalize_bucket($emptyTotals),
            'source' => $source,
            'empty' => true,
        ];
    }

    /** @var array<string, array<string,mixed>> $buckets */
    $buckets = [];
    /** @var array<int, array<string, list<array<string,mixed>>>> $itemsByGroupSem */
    $itemsByGroupSem = [];

    foreach ($assignments as $item) {
        $itemId = (int) ($item['curriculum_item_id'] ?? 0);
        $groupId = (int) ($item['group_id'] ?? 0);
        if ($itemId <= 0 || $groupId <= 0) {
            continue;
        }

        $itemSem = (string) ($item['semester'] ?? 'both');
        foreach ($semesters as $sem) {
            if (!$isYear && $itemSem !== 'both' && $itemSem !== $sem) {
                continue;
            }
            if ($isYear && $itemSem !== 'both' && $itemSem !== $sem) {
                continue;
            }
            $itemsByGroupSem[$groupId][$sem][] = $item;
        }
    }

    foreach ($itemsByGroupSem as $groupId => $bySem) {
        foreach ($bySem as $sem => $items) {
            $neededIds = [];
            foreach ($items as $item) {
                $neededIds[] = (int) ($item['curriculum_item_id'] ?? 0);
            }
            $grades = teacher_digital_report_grades_for_items(
                (int) $groupId,
                $academicYear,
                (string) $sem,
                $source,
                $neededIds
            );
            $allStudents = get_students_by_group((int) $groupId);
            if ($allStudents === []) {
                continue;
            }

            foreach ($items as $item) {
                $itemId = (int) ($item['curriculum_item_id'] ?? 0);
                $parentId = (int) ($item['parent_item_id'] ?? 0);
                $rootId = curriculum_subgroup_root_item_id($item);
                $subgroup = get_teacher_curriculum_subgroup($rootId, $teacherId);
                $students = $allStudents;
                if (curriculum_item_has_subgroups($rootId)) {
                    if ($subgroup === null) {
                        continue;
                    }
                    $students = filter_students_for_curriculum_teacher(
                        $allStudents,
                        $rootId,
                        $teacherId
                    );
                }
                $rowKey = $groupId . ':' . $itemId
                    . ($subgroup !== null ? ':sg' . (int) $subgroup['id'] : '');
                if (!isset($buckets[$rowKey])) {
                    $subjectName = (string) ($item['subject_name'] ?? 'Без названия');
                    if ($parentId > 0) {
                        $parent = get_curriculum_item_by_id($parentId);
                        $parentName = trim((string) ($parent['subject_name'] ?? ''));
                        if ($parentName !== '' && $parentName !== $subjectName) {
                            $subjectName = $parentName . ' — ' . $subjectName;
                        }
                    }
                    if ($subgroup !== null) {
                        $subjectName .= ' · ' . (string) $subgroup['name'];
                    }
                    $buckets[$rowKey] = array_merge(teacher_digital_report_empty_bucket(), [
                        'key' => $rowKey,
                        'group_id' => (int) $groupId,
                        'group_number' => (string) ($item['group_number'] ?? ''),
                        'specialty_name' => (string) ($item['specialty_name'] ?? ''),
                        'curriculum_item_id' => $itemId,
                        'subject_name' => $subjectName,
                        'semester' => (string) ($item['semester'] ?? 'both'),
                        'is_part' => $parentId > 0,
                    ]);
                }

                foreach ($students as $student) {
                    $studentId = (int) ($student['id'] ?? 0);
                    if ($studentId <= 0 || !isset($grades[$studentId][$itemId])) {
                        continue;
                    }
                    $grade = (int) $grades[$studentId][$itemId];
                    if ($grade < 2 || $grade > 5) {
                        continue;
                    }
                    teacher_digital_report_add_grade($buckets[$rowKey], $grade);
                }
            }
        }
    }

    $rows = [];
    $totals = teacher_digital_report_empty_bucket();
    foreach ($buckets as $bucket) {
        if ((int) $bucket['assessed'] <= 0) {
            continue;
        }
        $row = teacher_digital_report_finalize_bucket($bucket);
        $rows[] = $row;
        teacher_digital_report_merge_bucket($totals, $bucket);
    }

    usort($rows, static function (array $a, array $b): int {
        $g = strcmp((string) $a['group_number'], (string) $b['group_number']);
        if ($g !== 0) {
            return $g;
        }

        return strcmp((string) $a['subject_name'], (string) $b['subject_name']);
    });

    return [
        'rows' => $rows,
        'totals' => teacher_digital_report_finalize_bucket($totals),
        'source' => $source,
        'empty' => $rows === [],
    ];
}

/**
 * Оценки по нужным позициям УП, включая разделы (дети), которых нет в обычной ведомости.
 *
 * @param list<int> $neededItemIds
 * @return array<int, array<int, int>> student_id => item_id => grade
 */
function teacher_digital_report_grades_for_items(
    int $groupId,
    string $academicYear,
    string $semester,
    string $source,
    array $neededItemIds
): array {
    $neededItemIds = array_values(array_unique(array_filter(
        array_map('intval', $neededItemIds),
        static fn (int $id): bool => $id > 0
    )));
    if ($neededItemIds === [] || $groupId <= 0) {
        return [];
    }

    $students = get_students_by_group($groupId);
    if ($students === []) {
        return [];
    }

    if ($source === 'manual_brs' && is_manual_brs_gradebook_active()) {
        return teacher_digital_report_grades_manual_brs(
            $groupId,
            $academicYear,
            $semester,
            $neededItemIds,
            $students
        );
    }

    return teacher_digital_report_grades_journal(
        $academicYear,
        $semester,
        $neededItemIds,
        $students
    );
}

/**
 * @param list<int> $neededItemIds
 * @param list<array<string,mixed>> $students
 * @return array<int, array<int, int>>
 */
function teacher_digital_report_grades_manual_brs(
    int $groupId,
    string $academicYear,
    string $semester,
    array $neededItemIds,
    array $students
): array {
    require_once __DIR__ . '/../modules/manual_brs/bootstrap.php';
    require_once __DIR__ . '/../modules/manual_brs/includes/gradebook.php';
    require_once __DIR__ . '/../modules/manual_brs/includes/data.php';
    require_once __DIR__ . '/curriculum_composites.php';
    require_once __DIR__ . '/grading.php';
    manual_brs_ensure_schema();

    $subjects = get_group_curriculum_subjects($groupId, $academicYear, $semester);
    $byId = [];
    foreach ($subjects as $subject) {
        $id = (int) ($subject['curriculum_item_id'] ?? 0);
        if ($id > 0) {
            $byId[$id] = $subject;
        }
    }

    foreach ($neededItemIds as $itemId) {
        if (isset($byId[$itemId])) {
            continue;
        }
        $meta = get_curriculum_item_by_id($itemId);
        if ($meta === null) {
            continue;
        }
        $parentId = (int) ($meta['parent_item_id'] ?? 0);
        if ($parentId > 0) {
            if (!isset($byId[$parentId])) {
                $parent = get_curriculum_item_by_id($parentId);
                if ($parent !== null) {
                    $byId[$parentId] = [
                        'curriculum_item_id' => $parentId,
                        'subject_name' => (string) ($parent['subject_name'] ?? ''),
                    ];
                }
            }
            continue;
        }
        $byId[$itemId] = [
            'curriculum_item_id' => $itemId,
            'subject_name' => (string) ($meta['subject_name'] ?? ''),
        ];
    }

    $ctx = manual_brs_build_grade_batch_context(
        $academicYear,
        $semester,
        array_values($byId)
    );
    $result = [];

    foreach ($neededItemIds as $itemId) {
        $item = $ctx['items'][$itemId] ?? get_curriculum_item_by_id($itemId);
        $hasChildren = isset($ctx['children'][$itemId]) && $ctx['children'][$itemId] !== [];
        if (!$hasChildren && $item !== null) {
            $hasChildren = curriculum_item_has_children($itemId, $semester);
        }

        foreach ($students as $student) {
            $studentId = (int) ($student['id'] ?? 0);
            if ($studentId <= 0) {
                continue;
            }

            if ($hasChildren) {
                $sem = manual_brs_resolve_from_batch($itemId, $studentId, $ctx);
            } else {
                $points = $ctx['calc'][$itemId][$studentId]['points'] ?? null;
                $pa = null;
                if ($item !== null && curriculum_item_has_attestation($item)) {
                    $pa = $ctx['pa'][$itemId][$studentId] ?? null;
                }
                $isPass = $item !== null && curriculum_item_is_pass_mode($item);
                $sem = manual_brs_semester_total(
                    $points !== null ? (float) $points : null,
                    null,
                    $pa,
                    null,
                    $isPass
                );
            }

            if (($sem['grade'] ?? null) === null) {
                continue;
            }
            $isPass = !empty($sem['is_pass'])
                || ($item !== null && curriculum_item_is_pass_mode($item));
            $grade = gradebook_countable_grade($sem['grade'], $isPass);
            if ($grade !== null) {
                $result[$studentId][$itemId] = $grade;
            }
        }
    }

    return $result;
}

/**
 * @param list<int> $neededItemIds
 * @param list<array<string,mixed>> $students
 * @return array<int, array<int, int>>
 */
function teacher_digital_report_grades_journal(
    string $academicYear,
    string $semester,
    array $neededItemIds,
    array $students
): array {
    require_once __DIR__ . '/journal.php';
    require_once __DIR__ . '/grading.php';
    require_once __DIR__ . '/curriculum_composites.php';

    $config = get_grading_config();
    $result = [];

    foreach ($neededItemIds as $itemId) {
        $item = get_curriculum_item_by_id($itemId);
        if ($item === null) {
            continue;
        }
        $hasChildren = curriculum_item_has_children($itemId, $semester);
        $isPass = curriculum_item_is_pass_mode($item);

        if ($hasChildren) {
            foreach ($students as $student) {
                $studentId = (int) ($student['id'] ?? 0);
                if ($studentId <= 0) {
                    continue;
                }
                $grade = resolve_composite_parent_grade_from_journal($itemId, $studentId, $semester);
                if ($grade === null) {
                    continue;
                }
                $countable = gradebook_countable_grade($grade, $isPass);
                if ($countable !== null) {
                    $result[$studentId][$itemId] = $countable;
                }
            }
            continue;
        }

        $lessons = get_journal_lessons($itemId);
        $journalGrades = get_journal_grades($itemId);
        $totals = build_journal_totals($students, $lessons, $journalGrades, $config, $isPass);
        foreach ($totals as $studentId => $total) {
            $grade = resolve_journal_final_grade_for_gradebook($total);
            if ($grade !== null) {
                $result[(int) $studentId][$itemId] = $grade;
            }
        }
    }

    return $result;
}

/** @return array<string,mixed> */
function teacher_digital_report_empty_bucket(): array
{
    return [
        'assessed' => 0,
        'absolute' => 0,
        'quality' => 0,
        'grade_sum' => 0,
        'grade_counts' => [2 => 0, 3 => 0, 4 => 0, 5 => 0],
    ];
}

/** @param array<string,mixed> $bucket */
function teacher_digital_report_add_grade(array &$bucket, int $grade): void
{
    $bucket['assessed']++;
    $bucket['grade_sum'] += $grade;
    $bucket['grade_counts'][$grade] = (int) ($bucket['grade_counts'][$grade] ?? 0) + 1;
    if ($grade >= 3) {
        $bucket['absolute']++;
    }
    if ($grade >= 4) {
        $bucket['quality']++;
    }
}

/** @param array<string,mixed> $target @param array<string,mixed> $source */
function teacher_digital_report_merge_bucket(array &$target, array $source): void
{
    $target['assessed'] += (int) $source['assessed'];
    $target['absolute'] += (int) $source['absolute'];
    $target['quality'] += (int) $source['quality'];
    $target['grade_sum'] += (int) $source['grade_sum'];
    foreach ([2, 3, 4, 5] as $g) {
        $target['grade_counts'][$g] = (int) ($target['grade_counts'][$g] ?? 0)
            + (int) ($source['grade_counts'][$g] ?? 0);
    }
}

/**
 * @param array<string,mixed> $bucket
 * @return array<string,mixed>
 */
function teacher_digital_report_finalize_bucket(array $bucket): array
{
    $assessed = (int) ($bucket['assessed'] ?? 0);
    $absolute = (int) ($bucket['absolute'] ?? 0);
    $quality = (int) ($bucket['quality'] ?? 0);
    $gradeSum = (int) ($bucket['grade_sum'] ?? 0);
    $counts = $bucket['grade_counts'] ?? [2 => 0, 3 => 0, 4 => 0, 5 => 0];

    $bucket['assessed'] = $assessed;
    $bucket['absolute'] = $absolute;
    $bucket['quality'] = $quality;
    $bucket['grade_counts'] = [
        2 => (int) ($counts[2] ?? 0),
        3 => (int) ($counts[3] ?? 0),
        4 => (int) ($counts[4] ?? 0),
        5 => (int) ($counts[5] ?? 0),
    ];
    $bucket['absolute_percent'] = gradebook_percent_from_counts($absolute, $assessed);
    $bucket['quality_percent'] = gradebook_percent_from_counts($quality, $assessed);
    $bucket['average_grade'] = $assessed > 0 ? round($gradeSum / $assessed, 2) : 0.0;

    return $bucket;
}

/**
 * @param list<array<string,mixed>> $rows
 * @param list<string> $orderKeys
 * @return list<array<string,mixed>>
 */
function teacher_digital_report_order_rows(array $rows, array $orderKeys): array
{
    if ($orderKeys === []) {
        return $rows;
    }

    $byKey = [];
    foreach ($rows as $row) {
        $key = (string) ($row['key'] ?? '');
        if ($key !== '') {
            $byKey[$key] = $row;
        }
    }

    $ordered = [];
    foreach ($orderKeys as $key) {
        if (isset($byKey[$key])) {
            $ordered[] = $byKey[$key];
            unset($byKey[$key]);
        }
    }
    foreach ($byKey as $row) {
        $ordered[] = $row;
    }

    return $ordered;
}

/**
 * @param list<array<string,mixed>> $rows
 * @param array<string,mixed> $totals
 */
function build_teacher_digital_report_pdf_html(
    array $rows,
    array $totals,
    string $title,
    string $caption,
    string $teacherName
): string {
    $org = get_organization();
    $orgName = trim((string) ($org['name'] ?? ''));
    $caption = str_replace(['Оценки', 'оценки'], ['Отметки', 'отметки'], $caption);

    $body = '';
    foreach ($rows as $index => $row) {
        $body .= '<tr>'
            . '<td class="num">' . ($index + 1) . '</td>'
            . '<td>' . e((string) $row['group_number']) . '</td>'
            . '<td>' . e((string) $row['subject_name']) . '</td>'
            . '<td class="num">' . (int) $row['assessed'] . '</td>'
            . '<td class="num">' . (int) ($row['grade_counts'][5] ?? 0) . '</td>'
            . '<td class="num">' . (int) ($row['grade_counts'][4] ?? 0) . '</td>'
            . '<td class="num">' . (int) ($row['grade_counts'][3] ?? 0) . '</td>'
            . '<td class="num">' . (int) ($row['grade_counts'][2] ?? 0) . '</td>'
            . '<td class="num">' . e(summary_export_format_percent((float) $row['absolute_percent'])) . '</td>'
            . '<td class="num">' . e(summary_export_format_percent((float) $row['quality_percent'])) . '</td>'
            . '<td class="num">' . e(number_format((float) $row['average_grade'], 2, '.', '')) . '</td>'
            . '</tr>';
    }

    $totalsRow = '<tr class="totals">'
        . '<td class="num" colspan="3">Итого</td>'
        . '<td class="num">' . (int) ($totals['assessed'] ?? 0) . '</td>'
        . '<td class="num">' . (int) ($totals['grade_counts'][5] ?? 0) . '</td>'
        . '<td class="num">' . (int) ($totals['grade_counts'][4] ?? 0) . '</td>'
        . '<td class="num">' . (int) ($totals['grade_counts'][3] ?? 0) . '</td>'
        . '<td class="num">' . (int) ($totals['grade_counts'][2] ?? 0) . '</td>'
        . '<td class="num">' . e(summary_export_format_percent((float) ($totals['absolute_percent'] ?? 0))) . '</td>'
        . '<td class="num">' . e(summary_export_format_percent((float) ($totals['quality_percent'] ?? 0))) . '</td>'
        . '<td class="num">' . e(number_format((float) ($totals['average_grade'] ?? 0), 2, '.', '')) . '</td>'
        . '</tr>';

    return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>
        body{font-family:DejaVu Sans,sans-serif;font-size:9px;color:#1f2937;margin:0}
        h1{font-size:14px;margin:0 0 4px;text-align:center}
        .meta{color:#64748b;margin:0 0 8px;font-size:8px;text-align:center}
        table{width:100%;border-collapse:collapse}
        th,td{border:1px solid #cbd5e1;padding:3px 4px;vertical-align:middle}
        th{background:#e2e8f0;font-size:8px;text-transform:uppercase}
        td.num{text-align:center;white-space:nowrap}
        tr:nth-child(even) td{background:#f8fafc}
        tr.totals td{font-weight:700;background:#e2e8f0}
    </style></head><body>'
        . ($orgName !== '' ? '<div class="meta">' . e($orgName) . '</div>' : '')
        . '<h1>' . e($title) . '</h1>'
        . '<p class="meta">' . e($caption)
        . ($teacherName !== '' ? ' · Преподаватель: ' . e($teacherName) : '')
        . '.</p>'
        . '<table><thead><tr>'
        . '<th>№</th><th>Группа</th><th>Предмет</th><th>Отметок</th>'
        . '<th>«5»</th><th>«4»</th><th>«3»</th><th>«2»</th>'
        . '<th>Абс. усп.</th><th>Кач. усп.</th><th>Ср. балл</th>'
        . '</tr></thead><tbody>' . $body . $totalsRow . '</tbody></table></body></html>';
}

/**
 * @param list<array<string,mixed>> $rows
 * @param array<string,mixed> $totals
 */
function build_teacher_digital_report_excel_xml(
    array $rows,
    array $totals,
    string $title,
    string $caption,
    string $teacherName
): string {
    $org = get_organization();
    $orgName = trim((string) ($org['name'] ?? ''));
    $esc = static function (string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    };

    $headerMeta = $caption;
    if ($teacherName !== '') {
        $headerMeta .= ' · Преподаватель: ' . $teacherName;
    }
    if ($orgName !== '') {
        $headerMeta = $orgName . ' — ' . $headerMeta;
    }

    $rowsXml = '';
    foreach ($rows as $index => $row) {
        $rowsXml .= '<Row>'
            . '<Cell ss:StyleID="Cell"><Data ss:Type="Number">' . ($index + 1) . '</Data></Cell>'
            . '<Cell ss:StyleID="Cell"><Data ss:Type="String">' . $esc((string) $row['group_number']) . '</Data></Cell>'
            . '<Cell ss:StyleID="Cell"><Data ss:Type="String">' . $esc((string) $row['subject_name']) . '</Data></Cell>'
            . '<Cell ss:StyleID="Cell"><Data ss:Type="Number">' . (int) $row['assessed'] . '</Data></Cell>'
            . '<Cell ss:StyleID="Cell"><Data ss:Type="Number">' . (int) ($row['grade_counts'][5] ?? 0) . '</Data></Cell>'
            . '<Cell ss:StyleID="Cell"><Data ss:Type="Number">' . (int) ($row['grade_counts'][4] ?? 0) . '</Data></Cell>'
            . '<Cell ss:StyleID="Cell"><Data ss:Type="Number">' . (int) ($row['grade_counts'][3] ?? 0) . '</Data></Cell>'
            . '<Cell ss:StyleID="Cell"><Data ss:Type="Number">' . (int) ($row['grade_counts'][2] ?? 0) . '</Data></Cell>'
            . '<Cell ss:StyleID="Cell"><Data ss:Type="String">'
            . $esc(summary_export_format_percent((float) $row['absolute_percent'])) . '</Data></Cell>'
            . '<Cell ss:StyleID="Cell"><Data ss:Type="String">'
            . $esc(summary_export_format_percent((float) $row['quality_percent'])) . '</Data></Cell>'
            . '<Cell ss:StyleID="Cell"><Data ss:Type="Number">'
            . number_format((float) $row['average_grade'], 2, '.', '') . '</Data></Cell>'
            . '</Row>';
    }

    $rowsXml .= '<Row>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String"></Data></Cell>'
        . '<Cell ss:StyleID="Header" ss:MergeAcross="1"><Data ss:Type="String">Итого</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="Number">' . (int) ($totals['assessed'] ?? 0) . '</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="Number">' . (int) ($totals['grade_counts'][5] ?? 0) . '</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="Number">' . (int) ($totals['grade_counts'][4] ?? 0) . '</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="Number">' . (int) ($totals['grade_counts'][3] ?? 0) . '</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="Number">' . (int) ($totals['grade_counts'][2] ?? 0) . '</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String">'
        . $esc(summary_export_format_percent((float) ($totals['absolute_percent'] ?? 0))) . '</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String">'
        . $esc(summary_export_format_percent((float) ($totals['quality_percent'] ?? 0))) . '</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="Number">'
        . number_format((float) ($totals['average_grade'] ?? 0), 2, '.', '') . '</Data></Cell>'
        . '</Row>';

    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<?mso-application progid="Excel.Sheet"?>'
        . '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"'
        . ' xmlns:o="urn:schemas-microsoft-com:office:office"'
        . ' xmlns:x="urn:schemas-microsoft-com:office:excel"'
        . ' xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"'
        . ' xmlns:html="http://www.w3.org/TR/REC-html40">'
        . '<Styles>'
        . '<Style ss:ID="Title"><Font ss:Bold="1" ss:Size="14"/></Style>'
        . '<Style ss:ID="Meta"><Font ss:Color="#64748B" ss:Size="10"/></Style>'
        . '<Style ss:ID="Header"><Font ss:Bold="1" ss:Size="10"/><Interior ss:Color="#E2E8F0" ss:Pattern="Solid"/>'
        . '<Alignment ss:Horizontal="Center" ss:Vertical="Center" ss:WrapText="1"/></Style>'
        . '<Style ss:ID="Cell"><Alignment ss:Vertical="Center"/></Style>'
        . '</Styles>'
        . '<Worksheet ss:Name="Цифровой отчёт">'
        . '<Table>'
        . '<Column ss:Width="28"/><Column ss:Width="55"/><Column ss:Width="220"/>'
        . '<Column ss:Width="50"/><Column ss:Width="36"/><Column ss:Width="36"/>'
        . '<Column ss:Width="36"/><Column ss:Width="36"/><Column ss:Width="55"/>'
        . '<Column ss:Width="55"/><Column ss:Width="55"/>'
        . '<Row><Cell ss:StyleID="Title" ss:MergeAcross="10"><Data ss:Type="String">'
        . $esc($title) . '</Data></Cell></Row>'
        . '<Row><Cell ss:StyleID="Meta" ss:MergeAcross="10"><Data ss:Type="String">'
        . $esc($headerMeta) . '</Data></Cell></Row>'
        . '<Row/>'
        . '<Row>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String">№</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String">Группа</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String">Предмет</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String">Оценок</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String">«5»</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String">«4»</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String">«3»</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String">«2»</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String">Абс. усп.</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String">Кач. усп.</Data></Cell>'
        . '<Cell ss:StyleID="Header"><Data ss:Type="String">Ср. балл</Data></Cell>'
        . '</Row>'
        . $rowsXml
        . '</Table></Worksheet></Workbook>';
}

/**
 * @param list<array<string,mixed>> $rows
 * @param array<string,mixed> $totals
 */
function stream_teacher_digital_report_export(
    array $rows,
    array $totals,
    string $format,
    string $title,
    string $caption,
    string $teacherName
): void {
    $safeBase = 'cifrovoy_otchet_' . date('Y-m-d_H-i');

    if ($format === 'excel') {
        $xml = build_teacher_digital_report_excel_xml($rows, $totals, $title, $caption, $teacherName);
        $filename = $safeBase . '.xls';
        header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
        header(
            'Content-Disposition: attachment; filename="' . $filename . '"; filename*=UTF-8\'\''
            . rawurlencode($filename)
        );
        header('Cache-Control: private, max-age=0, must-revalidate');
        echo $xml;
        exit;
    }

    $html = build_teacher_digital_report_pdf_html($rows, $totals, $title, $caption, $teacherName);
    $pdf = render_html_to_pdf($html, 'landscape');
    send_gradebook_pdf_download($safeBase . '.pdf', $pdf);
}
