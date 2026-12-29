<?php

declare(strict_types=1);

/**
 * Расчёт БРС для ручного ввода (формула как в журнале, без привязки к урокам).
 * Веса/шкала читаются из настроек приложения (только чтение).
 */

function manual_brs_weights(): array
{
    $defaults = [
        'weight_current' => 30.0,
        'weight_control' => 45.0,
        'weight_attendance' => 10.0,
        'weight_punctuality' => 5.0,
        'weight_activity' => 5.0,
        'scale_3' => 50.0,
        'scale_4' => 65.0,
        'scale_5' => 75.0,
    ];

    if (!function_exists('get_grading_config')) {
        return $defaults;
    }

    $config = get_grading_config();
    $brs = (isset($config['brs']) && is_array($config['brs'])) ? $config['brs'] : [];

    return [
        'weight_current' => (float) ($brs['weight_current'] ?? $defaults['weight_current']),
        'weight_control' => (float) ($brs['weight_control'] ?? $defaults['weight_control']),
        'weight_attendance' => (float) ($brs['weight_attendance'] ?? $defaults['weight_attendance']),
        'weight_punctuality' => (float) ($brs['weight_punctuality'] ?? $defaults['weight_punctuality']),
        'weight_activity' => (float) ($brs['weight_activity'] ?? $defaults['weight_activity']),
        'scale_3' => (float) ($brs['scale_3'] ?? $defaults['scale_3']),
        'scale_4' => (float) ($brs['scale_4'] ?? $defaults['scale_4']),
        'scale_5' => (float) ($brs['scale_5'] ?? $defaults['scale_5']),
    ];
}

/** Разбор строки оценок: «5453» / «5 4 3» / «5,4,3» / JSON. Только 2–5. */
function manual_brs_parse_marks(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return [];
    }

    if ($raw[0] === '[') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $marks = [];
            foreach ($decoded as $value) {
                $n = (int) $value;
                if ($n >= 2 && $n <= 5) {
                    $marks[] = $n;
                }
            }

            return $marks;
        }
    }

    $digitsOnly = preg_replace('/[^2-5]/u', '', $raw);
    if ($digitsOnly === null || $digitsOnly === '') {
        return [];
    }

    $marks = [];
    $len = strlen($digitsOnly);
    for ($i = 0; $i < $len; $i++) {
        $marks[] = (int) $digitsOnly[$i];
    }

    return $marks;
}

function manual_brs_marks_to_storage(array $marks): string
{
    $clean = [];
    foreach ($marks as $mark) {
        $n = (int) $mark;
        if ($n >= 2 && $n <= 5) {
            $clean[] = $n;
        }
    }

    return json_encode($clean, JSON_UNESCAPED_UNICODE);
}

function manual_brs_marks_to_input(array $marks): string
{
    $clean = [];
    foreach ($marks as $mark) {
        $n = (int) $mark;
        if ($n >= 2 && $n <= 5) {
            $clean[] = (string) $n;
        }
    }

    return implode('', $clean);
}

function manual_brs_average(array $marks): ?float
{
    if ($marks === []) {
        return null;
    }

    return round(array_sum($marks) / count($marks), 2);
}

function manual_brs_points_to_grade(float $points, ?array $brs = null): int
{
    $brs = $brs ?? manual_brs_weights();
    if (function_exists('brs_points_to_grade')) {
        return brs_points_to_grade($points, $brs);
    }

    $points = max(0.0, min(100.0, $points));
    if ($points >= (float) $brs['scale_5']) {
        return 5;
    }
    if ($points >= (float) $brs['scale_4']) {
        return 4;
    }
    if ($points >= (float) $brs['scale_3']) {
        return 3;
    }

    return 2;
}

/**
 * TEMPORARY: оценка → среднее баллов диапазона шкалы БРС.
 * Пример при порогах 50/65/75: 2→25, 3→57.5, 4→70, 5→87.5.
 * Удалить вместе с stage1_quick_grade.
 */
function manual_brs_grade_to_mid_points(int $grade, ?array $brs = null): float
{
    $brs = $brs ?? manual_brs_weights();
    $scale3 = (float) $brs['scale_3'];
    $scale4 = (float) $brs['scale_4'];
    $scale5 = (float) $brs['scale_5'];
    $grade = max(2, min(5, $grade));

    if ($grade === 5) {
        return round(($scale5 + 100.0) / 2.0, 1);
    }
    if ($grade === 4) {
        return round(($scale4 + $scale5) / 2.0, 1);
    }
    if ($grade === 3) {
        return round(($scale3 + $scale4) / 2.0, 1);
    }

    return round((0.0 + $scale3) / 2.0, 1);
}

function manual_brs_format_number(?float $value, int $decimals = 1): string
{
    if ($value === null) {
        return '';
    }
    if (function_exists('format_grading_number')) {
        return format_grading_number($value, $decimals);
    }

    $formatted = number_format($value, $decimals, '.', '');
    if (strpos($formatted, '.') !== false) {
        $formatted = rtrim(rtrim($formatted, '0'), '.');
    }

    return $formatted === '' ? '0' : $formatted;
}

/**
 * @param array{
 *   current_marks?: string|array,
 *   control_marks?: string|array,
 *   absent_count?: int,
 *   late_count?: int,
 *   activity_count?: int,
 *   lessons_total?: int
 * } $input
 */
function manual_brs_calculate(array $input, ?array $brs = null): array
{
    $brs = $brs ?? manual_brs_weights();

    $currentMarks = is_array($input['current_marks'] ?? null)
        ? array_values(array_filter(array_map('intval', $input['current_marks'])))
        : manual_brs_parse_marks((string) ($input['current_marks'] ?? ''));
    $controlMarks = is_array($input['control_marks'] ?? null)
        ? array_values(array_filter(array_map('intval', $input['control_marks'])))
        : manual_brs_parse_marks((string) ($input['control_marks'] ?? ''));

    $currentMarks = array_values(array_filter(
        $currentMarks,
        static function (int $n): bool {
            return $n >= 2 && $n <= 5;
        }
    ));
    $controlMarks = array_values(array_filter(
        $controlMarks,
        static function (int $n): bool {
            return $n >= 2 && $n <= 5;
        }
    ));

    $lessonsTotal = max(0, (int) ($input['lessons_total'] ?? 0));
    $absent = max(0, (int) ($input['absent_count'] ?? 0));
    $late = max(0, (int) ($input['late_count'] ?? 0));
    $activity = max(0, (int) ($input['activity_count'] ?? 0));

    if ($lessonsTotal > 0) {
        if ($absent > $lessonsTotal) {
            $absent = $lessonsTotal;
        }
        if ($late > $lessonsTotal) {
            $late = $lessonsTotal;
        }
        if ($activity > $lessonsTotal) {
            $activity = $lessonsTotal;
        }
    } else {
        $absent = 0;
        $late = 0;
        $activity = 0;
    }
    $attended = max(0, $lessonsTotal - $absent);
    if ($late > $attended) {
        $late = $attended;
    }
    if ($activity > $attended) {
        $activity = $attended;
    }
    $notLate = max(0, $attended - $late);

    $currentAvg = manual_brs_average($currentMarks);
    $controlAvg = manual_brs_average($controlMarks);

    $points = 0.0;
    // lessons_total само по себе не данные студента — иначе пустая строка
    // после снятия оценки КН снова превращается в «2».
    $hasData = $currentMarks !== [] || $controlMarks !== []
        || $absent > 0 || $late > 0 || $activity > 0;

    // Нет контрольных = не писал работу → считаем как «2».
    if ($controlAvg === null && $hasData) {
        $controlAvg = 2.0;
    }

    if ($currentAvg !== null) {
        $points += ($currentAvg / 5.0) * (float) $brs['weight_current'];
    }

    if ($controlAvg !== null) {
        $points += ($controlAvg / 5.0) * (float) $brs['weight_control'];
    }

    if ($lessonsTotal > 0) {
        $points += ((float) $brs['weight_attendance'] / $lessonsTotal) * $attended;
        if ($attended > 0) {
            $points += ((float) $brs['weight_punctuality'] / $attended) * $notLate;
            $points += ((float) $brs['weight_activity'] / $attended) * $activity;
        }
    }

    if (!$hasData) {
        return [
            'current_marks' => $currentMarks,
            'control_marks' => $controlMarks,
            'current_avg' => null,
            'control_avg' => null,
            'absent_count' => $absent,
            'late_count' => $late,
            'activity_count' => $activity,
            'lessons_total' => $lessonsTotal,
            'attended' => $attended,
            'points' => null,
            'grade' => null,
            'display' => '',
        ];
    }

    $points = round(max(0.0, min(100.0, $points)), 1);
    $grade = manual_brs_points_to_grade($points, $brs);

    return [
        'current_marks' => $currentMarks,
        'control_marks' => $controlMarks,
        'current_avg' => $currentAvg,
        'control_avg' => $controlAvg,
        'absent_count' => $absent,
        'late_count' => $late,
        'activity_count' => $activity,
        'lessons_total' => $lessonsTotal,
        'attended' => $attended,
        'points' => $points,
        'grade' => $grade,
        'display' => manual_brs_format_number($points, 1) . ' → ' . $grade,
    ];
}

/** Нормализация баллов ПА (0–100) или null. */
function manual_brs_normalize_pa_points(mixed $raw): ?float
{
    if ($raw === null || $raw === '') {
        return null;
    }
    if (!is_numeric($raw)) {
        return null;
    }
    $value = (float) $raw;
    if ($value < 0 || $value > 100) {
        return null;
    }

    return round($value, 1);
}

/**
 * Итог составной дисциплины: база по разделам (оценка) + ПА в баллах.
 * Раздел «2» → итог 2. ПА &lt; scale_3 → итог 2. Иначе среднее mid-баллов базы и ПА.
 */
function manual_brs_resolve_composite_with_pa_points(?int $baseGrade, ?float $paPoints, ?array $brs = null): ?int
{
    $brs = $brs ?? manual_brs_weights();
    $base = ($baseGrade !== null && $baseGrade >= 2 && $baseGrade <= 5) ? $baseGrade : null;
    $paPoints = manual_brs_normalize_pa_points($paPoints);
    $paFailThreshold = function_exists('brs_pass_threshold')
        ? brs_pass_threshold($brs)
        : (float) ($brs['scale_3'] ?? 60.0);

    if ($base === 2) {
        return 2;
    }
    if ($paPoints !== null && $paPoints < $paFailThreshold) {
        return 2;
    }
    if ($base !== null && $paPoints !== null) {
        $avg = (manual_brs_grade_to_mid_points($base, $brs) + $paPoints) / 2.0;

        return manual_brs_points_to_grade($avg, $brs);
    }
    if ($base !== null) {
        return $base;
    }
    if ($paPoints !== null) {
        return manual_brs_points_to_grade($paPoints, $brs);
    }

    return null;
}

/** Есть ли данные формы этапа (оценки / пропуски / опоздания / активность). */
function manual_brs_stage_has_data(array $stage): bool
{
    return trim((string) ($stage['current_input'] ?? '')) !== ''
        || trim((string) ($stage['control_input'] ?? '')) !== ''
        || (int) ($stage['absent_count'] ?? 0) > 0
        || (int) ($stage['late_count'] ?? 0) > 0
        || (int) ($stage['activity_count'] ?? 0) > 0;
}

/**
 * Баллы одного этапа семестра (контрольная неделя / вторая половина).
 *
 * @param array{current_input?:string,control_input?:string,absent_count?:int,late_count?:int,activity_count?:int} $stage
 */
function manual_brs_calculate_stage(array $stage, int $lessonsTotal, ?array $brs = null): array
{
    return manual_brs_calculate([
        'current_marks' => (string) ($stage['current_input'] ?? ''),
        'control_marks' => (string) ($stage['control_input'] ?? ''),
        'absent_count' => (int) ($stage['absent_count'] ?? 0),
        'late_count' => (int) ($stage['late_count'] ?? 0),
        'activity_count' => (int) ($stage['activity_count'] ?? 0),
        'lessons_total' => max(0, $lessonsTotal),
    ], $brs);
}

/**
 * Баллы периода до ПА: среднее половин семестра.
 * 1-я половина = форма КН, иначе mid-баллы быстрой оценки КН;
 * 2-я половина = форма после КН. ПА сюда не входит.
 *
 * @param array{1: array, 2: array} $stages
 * @return array{
 *   points:?float,grade:?int,display:string,half_points:list<float>,
 *   stage1_points:?float,stage2_points:?float,used_quick:bool,
 *   current_avg:?float,control_avg:?float,absent_count:int,late_count:int,activity_count:int,
 *   current_marks:list<int>,control_marks:list<int>
 * }
 */
function manual_brs_combine_semester_halves(
    array $stages,
    int $lessonsTotal,
    ?int $quickGrade = null,
    ?array $brs = null
): array {
    $brs = $brs ?? manual_brs_weights();
    $stage1 = $stages[1] ?? [];
    $stage2 = $stages[2] ?? [];
    $stage1Has = manual_brs_stage_has_data($stage1);
    $stage2Has = manual_brs_stage_has_data($stage2);

    $quick = ($quickGrade !== null && $quickGrade >= 2 && $quickGrade <= 5)
        ? $quickGrade
        : null;

    $stage1Calc = $stage1Has ? manual_brs_calculate_stage($stage1, $lessonsTotal, $brs) : null;
    $stage2Calc = $stage2Has ? manual_brs_calculate_stage($stage2, $lessonsTotal, $brs) : null;

    $stage1Points = null;
    $usedQuick = false;
    if ($stage1Has && $stage1Calc !== null && $stage1Calc['points'] !== null) {
        $stage1Points = (float) $stage1Calc['points'];
    } elseif (!$stage1Has && $quick !== null) {
        $stage1Points = manual_brs_grade_to_mid_points($quick, $brs);
        $usedQuick = true;
    }

    $stage2Points = ($stage2Calc !== null && $stage2Calc['points'] !== null)
        ? (float) $stage2Calc['points']
        : null;

    $halfPoints = [];
    if ($stage1Points !== null) {
        $halfPoints[] = $stage1Points;
    }
    if ($stage2Points !== null) {
        $halfPoints[] = $stage2Points;
    }

    $mergedCurrent = array_merge(
        is_array($stage1Calc['current_marks'] ?? null) ? $stage1Calc['current_marks'] : [],
        is_array($stage2Calc['current_marks'] ?? null) ? $stage2Calc['current_marks'] : []
    );
    $mergedControl = array_merge(
        is_array($stage1Calc['control_marks'] ?? null) ? $stage1Calc['control_marks'] : [],
        is_array($stage2Calc['control_marks'] ?? null) ? $stage2Calc['control_marks'] : []
    );
    $absent = (int) ($stage1['absent_count'] ?? 0) + (int) ($stage2['absent_count'] ?? 0);
    $late = (int) ($stage1['late_count'] ?? 0) + (int) ($stage2['late_count'] ?? 0);
    $activity = (int) ($stage1['activity_count'] ?? 0) + (int) ($stage2['activity_count'] ?? 0);

    if ($halfPoints === []) {
        return [
            'points' => null,
            'grade' => null,
            'display' => '',
            'half_points' => [],
            'stage1_points' => null,
            'stage2_points' => null,
            'used_quick' => $usedQuick,
            'stage1_quick_grade' => $usedQuick ? $quick : null,
            'current_avg' => null,
            'control_avg' => null,
            'absent_count' => $absent,
            'late_count' => $late,
            'activity_count' => $activity,
            'current_marks' => $mergedCurrent,
            'control_marks' => $mergedControl,
            'lessons_total' => max(0, $lessonsTotal),
            'attended' => 0,
        ];
    }

    $points = round(array_sum($halfPoints) / count($halfPoints), 1);
    $grade = $usedQuick && count($halfPoints) === 1
        ? $quick
        : manual_brs_points_to_grade($points, $brs);

    return [
        'points' => $points,
        'grade' => $grade,
        'display' => manual_brs_format_number($points, 1) . ' → ' . $grade,
        'half_points' => $halfPoints,
        'stage1_points' => $stage1Points,
        'stage2_points' => $stage2Points,
        'used_quick' => $usedQuick,
        'stage1_quick_grade' => $usedQuick ? $quick : null,
        'current_avg' => manual_brs_average($mergedCurrent),
        'control_avg' => manual_brs_average($mergedControl),
        'absent_count' => $absent,
        'late_count' => $late,
        'activity_count' => $activity,
        'current_marks' => $mergedCurrent,
        'control_marks' => $mergedControl,
        'lessons_total' => max(0, $lessonsTotal),
        'attended' => 0,
    ];
}

/**
 * Итог семестра: баллы периода + ПА в баллах (0–100).
 * Итоговые баллы = среднее(баллы семестра, ПА); если ПА &lt; 60 → оценка 2.
 * Второй период опционален (устаревшее усреднение).
 *
 * @param float|int|null $paPoints баллы ПА 0–100 (раньше сюда передавали оценку 2–5)
 */
function manual_brs_semester_total(
    ?float $pointsA,
    ?float $pointsB = null,
    $paPoints = null,
    ?array $brs = null,
    bool $isPass = false
): array {
    $brs = $brs ?? manual_brs_weights();
    $values = [];
    if ($pointsA !== null) {
        $values[] = $pointsA;
    }
    if ($pointsB !== null) {
        $values[] = $pointsB;
    }

    $semesterPoints = null;
    $brsGrade = null;
    if ($values !== []) {
        $semesterPoints = round(array_sum($values) / count($values), 1);
        $brsGrade = manual_brs_points_to_grade($semesterPoints, $brs);
    }

    $paPoints = manual_brs_normalize_pa_points($paPoints);
    // Порог «незачёта» ПА — баллы за «3» по шкале БРС (scale_3).
    $paFailThreshold = function_exists('brs_pass_threshold')
        ? brs_pass_threshold($brs)
        : (float) ($brs['scale_3'] ?? 60.0);

    if ($paPoints === null) {
        if ($brsGrade === null) {
            $result = [
                'points' => null,
                'grade' => null,
                'brs_grade' => null,
                'pa_grade' => null,
                'pa_points' => null,
                'display' => '',
            ];
        } else {
            $result = [
                'points' => $semesterPoints,
                'grade' => $brsGrade,
                'brs_grade' => $brsGrade,
                'pa_grade' => null,
                'pa_points' => null,
                'display' => manual_brs_format_number($semesterPoints, 1) . ' → ' . $brsGrade,
            ];
        }
    } else {
        $finalPoints = $semesterPoints !== null
            ? round(($semesterPoints + $paPoints) / 2.0, 1)
            : $paPoints;
        $finalGrade = $paPoints < $paFailThreshold
            ? 2
            : manual_brs_points_to_grade($finalPoints, $brs);
        $paAsGrade = $paPoints < $paFailThreshold
            ? 2
            : manual_brs_points_to_grade($paPoints, $brs);

        $result = [
            'points' => $finalPoints,
            'grade' => $finalGrade,
            'brs_grade' => $brsGrade,
            'pa_grade' => $paAsGrade,
            'pa_points' => $paPoints,
            'display' => manual_brs_format_number($finalPoints, 1) . ' → ' . $finalGrade,
        ];
    }

    $result['is_pass'] = $isPass;
    if ($isPass && $result['grade'] !== null) {
        $passLabel = function_exists('pass_fail_label_from_grade')
            ? pass_fail_label_from_grade((float) $result['grade'])
            : ((int) $result['grade'] >= 3 ? 'Зачтено' : 'Не зачтено');
        $result['display'] = $result['points'] !== null
            ? manual_brs_format_number((float) $result['points'], 1) . ' → ' . $passLabel
            : (string) $passLabel;
    }
    $result['html'] = manual_brs_render_semester_html(
        $result['grade'] !== null ? (int) $result['grade'] : null,
        $result['points'] !== null ? (float) $result['points'] : null,
        $isPass
    );

    return $result;
}

/**
 * Итог по «Отметкам по семестрам»: пусто → null (считать как раньше).
 * Любая 2 → 2, иначе среднее с математическим округлением.
 */
function manual_brs_grade_from_semester_marks(string $raw): ?int
{
    $marks = manual_brs_parse_marks($raw);
    if ($marks === []) {
        return null;
    }
    if (in_array(2, $marks, true)) {
        return 2;
    }
    $grade = (int) round(array_sum($marks) / count($marks));

    return max(2, min(5, $grade));
}

/** Если в поле есть отметки — подменить итог семестра. Рассчитанная 2 не повышается. */
function manual_brs_apply_semester_marks(array $sem, ?string $raw, bool $isPass = false): array
{
    $baseGrade = isset($sem['grade']) && $sem['grade'] !== null && $sem['grade'] !== ''
        ? (int) $sem['grade']
        : null;
    if ($baseGrade === 2) {
        return $sem;
    }

    $grade = manual_brs_grade_from_semester_marks((string) ($raw ?? ''));
    if ($grade === null) {
        return $sem;
    }

    $sem['grade'] = $grade;
    $sem['points'] = null;
    $sem['brs_grade'] = $grade;
    $isPass = $isPass || !empty($sem['is_pass']);
    $sem['is_pass'] = $isPass;
    if ($isPass) {
        $passLabel = function_exists('pass_fail_label_from_grade')
            ? pass_fail_label_from_grade((float) $grade)
            : ($grade >= 3 ? 'Зачтено' : 'Не зачтено');
        $sem['display'] = (string) $passLabel;
    } else {
        $sem['display'] = (string) $grade;
    }
    $sem['html'] = manual_brs_render_semester_html($grade, null, $isPass);

    return $sem;
}

function manual_brs_period_display(?float $points, ?int $grade): string
{
    if ($points === null || $grade === null) {
        return '';
    }

    return manual_brs_format_number($points, 1) . ' → ' . $grade;
}

/**
 * Статус ячеек 1/2 периода для таблицы преподавателя.
 *
 * @param array{1: array, 2: array}|null $stages
 * @return array{
 *   stage1_filled: bool,
 *   stage1_display: string,
 *   stage1_from_quick: bool,
 *   stage2_filled: bool,
 *   stage2_display: string
 * }
 */
function manual_brs_stages_status_from_calc(
    ?array $calc,
    ?array $stages = null,
    ?int $quickGrade = null,
    ?array $brs = null
): array {
    $empty = [
        'stage1_filled' => false,
        'stage1_display' => '',
        'stage1_from_quick' => false,
        'stage2_filled' => false,
        'stage2_display' => '',
    ];
    if ($calc === null) {
        return $empty;
    }

    $brs = $brs ?? manual_brs_weights();
    $stages = $stages ?? [1 => [], 2 => []];
    $stage1Has = manual_brs_stage_has_data($stages[1] ?? []);
    $stage2Has = manual_brs_stage_has_data($stages[2] ?? []);
    $usedQuick = !empty($calc['used_quick']);
    $quick = ($quickGrade !== null && $quickGrade >= 2 && $quickGrade <= 5)
        ? $quickGrade
        : null;

    $s1Points = isset($calc['stage1_points']) && $calc['stage1_points'] !== null
        ? (float) $calc['stage1_points']
        : null;
    $s2Points = isset($calc['stage2_points']) && $calc['stage2_points'] !== null
        ? (float) $calc['stage2_points']
        : null;

    $stage1Filled = $stage1Has || ($usedQuick && $s1Points !== null);
    $stage1FromQuick = !$stage1Has && $usedQuick && $s1Points !== null;
    $stage1Display = '';
    if ($stage1Filled && $s1Points !== null) {
        $grade = $stage1FromQuick && $quick !== null
            ? $quick
            : manual_brs_points_to_grade($s1Points, $brs);
        $stage1Display = manual_brs_period_display($s1Points, $grade);
        if ($stage1FromQuick && $stage1Display !== '') {
            $stage1Display .= ' (КН)';
        }
    }

    $stage2Display = '';
    if ($stage2Has && $s2Points !== null) {
        $stage2Display = manual_brs_period_display(
            $s2Points,
            manual_brs_points_to_grade($s2Points, $brs)
        );
    }

    return [
        'stage1_filled' => $stage1Filled,
        'stage1_display' => $stage1Display,
        'stage1_from_quick' => $stage1FromQuick,
        'stage2_filled' => $stage2Has && $s2Points !== null,
        'stage2_display' => $stage2Display,
    ];
}

/** HTML итога семестра в стиле электронного журнала. */
function manual_brs_render_semester_html(?int $grade, ?float $points, bool $isPass = false): string
{
    if ($grade === null) {
        return '<span class="text-muted">—</span>';
    }

    if ($isPass) {
        $passed = $grade >= 3;
        $gradeClass = $passed ? 5 : 2;
        $gradeLabel = htmlspecialchars(
            $passed ? 'Зачтено' : 'Не зачтено',
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
        $passClass = ' journal-total__grade--pass-text';
    } else {
        $gradeClass = max(2, min(5, $grade));
        $gradeLabel = htmlspecialchars((string) $grade, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $passClass = '';
    }
    $html = '<div class="journal-total">'
        . '<span class="journal-total__grade journal-total__grade--' . $gradeClass . $passClass . '">'
        . $gradeLabel
        . '</span>';

    if ($points !== null) {
        $pointsLabel = htmlspecialchars(manual_brs_format_number($points, 1), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html .= '<span class="journal-total__points">' . $pointsLabel . '</span>';
    }

    return $html . '</div>';
}
