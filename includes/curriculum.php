<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/organization.php';
require_once __DIR__ . '/auth.php';

const CURRICULUM_SEMESTERS = ['1', '2', 'both'];

function semester_label(string $semester): string
{
    if ($semester === '1') {
        return '1 семестр';
    }
    if ($semester === '2') {
        return '2 семестр';
    }
    if ($semester === 'both') {
        return '1 и 2 семестр';
    }

    return $semester;
}

function normalize_academic_year(string $year): ?string
{
    $year = trim($year);

    if (!preg_match('/^\d{4}-\d{4}$/', $year)) {
        return null;
    }

    [$start, $end] = array_map('intval', explode('-', $year));

    if ($end !== $start + 1) {
        return null;
    }

    return $start . '-' . $end;
}

function get_default_academic_year(): string
{
    $month = (int) date('n');
    $year = (int) date('Y');

    if ($month >= 9) {
        return $year . '-' . ($year + 1);
    }

    return ($year - 1) . '-' . $year;
}

function get_academic_years_from_db(): array
{
    $stmt = db()->query(
        'SELECT DISTINCT academic_year FROM curriculum_plans ORDER BY academic_year DESC'
    );

    return array_column($stmt->fetchAll(), 'academic_year');
}

function get_academic_year_options(
    ?string $selected = null,
    int $fromStartYear = 2000,
    ?int $toStartYear = null
): array {
    $selected = normalize_academic_year((string) ($selected ?? '')) ?? get_default_academic_year();
    $default = get_default_academic_year();
    $currentStart = (int) explode('-', $default)[0];
    if ($toStartYear === null) {
        require_once __DIR__ . '/gradebook.php';
        $toStartYear = function_exists('get_academic_year_to_start_year')
            ? get_academic_year_to_start_year()
            : ($currentStart + 20);
    }
    if ($toStartYear < $fromStartYear) {
        $toStartYear = $fromStartYear;
    }

    $years = [];
    for ($start = $toStartYear; $start >= $fromStartYear; $start--) {
        $years[] = $start . '-' . ($start + 1);
    }

    foreach (get_academic_years_from_db() as $year) {
        $normalized = normalize_academic_year((string) $year);
        if ($normalized !== null) {
            $years[] = $normalized;
        }
    }

    $years[] = $selected;
    $years[] = $default;

    $years = array_values(array_unique($years));
    rsort($years, SORT_STRING);

    return $years;
}

function validate_semester(string $semester): bool
{
    return in_array($semester, CURRICULUM_SEMESTERS, true);
}

function find_subject_by_name(string $name): ?array
{
    $name = trim($name);
    $stmt = db()->prepare('SELECT * FROM subjects WHERE name = ? LIMIT 1');
    $stmt->execute([$name]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function get_or_create_subject(string $name): array
{
    $name = trim(preg_replace('/\s+/u', ' ', str_replace("\xc2\xa0", ' ', $name)) ?? '');

    if ($name === '') {
        return ['success' => false, 'error' => 'Укажите название предмета.'];
    }

    $existing = find_subject_by_name($name);
    if ($existing) {
        return ['success' => true, 'subject_id' => (int) $existing['id']];
    }

    try {
        $stmt = db()->prepare('INSERT INTO subjects (name) VALUES (?)');
        $stmt->execute([$name]);
    } catch (PDOException $e) {
        // Параллельная вставка с тем же названием — читаем уже созданную запись.
        if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
            throw $e;
        }
    }

    $created = find_subject_by_name($name);
    if ($created === null) {
        return ['success' => false, 'error' => 'Не удалось сохранить название предмета.'];
    }

    return ['success' => true, 'subject_id' => (int) $created['id']];
}

function get_all_subject_names(): array
{
    $stmt = db()->query('SELECT name FROM subjects ORDER BY name ASC');

    return array_column($stmt->fetchAll(), 'name');
}

function get_curriculum_plan(int $groupId, string $academicYear): ?array
{
    $academicYear = normalize_academic_year($academicYear);
    if ($academicYear === null) {
        return null;
    }

    $stmt = db()->prepare(
        'SELECT * FROM curriculum_plans WHERE group_id = ? AND academic_year = ? LIMIT 1'
    );
    $stmt->execute([$groupId, $academicYear]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function get_or_create_curriculum_plan(int $groupId, string $academicYear): array
{
    if (get_group_by_id($groupId) === null) {
        return ['success' => false, 'error' => 'Группа не найдена.'];
    }

    $academicYear = normalize_academic_year($academicYear);
    if ($academicYear === null) {
        return ['success' => false, 'error' => 'Некорректный учебный год. Формат: 2025-2026.'];
    }

    $plan = get_curriculum_plan($groupId, $academicYear);
    if ($plan) {
        return ['success' => true, 'plan_id' => (int) $plan['id'], 'plan' => $plan];
    }

    $stmt = db()->prepare(
        'INSERT INTO curriculum_plans (group_id, academic_year) VALUES (?, ?)'
    );
    $stmt->execute([$groupId, $academicYear]);
    $planId = (int) db()->lastInsertId();

    return [
        'success' => true,
        'plan_id' => $planId,
        'plan'    => get_curriculum_plan_by_id($planId),
    ];
}

function get_curriculum_plan_by_id(int $planId): ?array
{
    $stmt = db()->prepare(
        'SELECT cp.*, g.number AS group_number, g.specialty_id,
                s.name AS specialty_name, s.code AS specialty_code
         FROM curriculum_plans cp
         INNER JOIN study_groups g ON g.id = cp.group_id
         INNER JOIN specialties s ON s.id = g.specialty_id
         WHERE cp.id = ?
         LIMIT 1'
    );
    $stmt->execute([$planId]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function get_groups_with_curriculum_stats(string $academicYear): array
{
    $academicYear = normalize_academic_year($academicYear);
    if ($academicYear === null) {
        return [];
    }

    $stmt = db()->prepare(
        'SELECT g.id, g.number, g.course, s.name AS specialty_name, s.code AS specialty_code,
                cp.id AS plan_id
         FROM study_groups g
         INNER JOIN specialties s ON s.id = g.specialty_id
         LEFT JOIN curriculum_plans cp
            ON cp.group_id = g.id AND cp.academic_year = ?
         ORDER BY g.number ASC'
    );
    $stmt->execute([$academicYear]);
    $rows = $stmt->fetchAll();

    foreach ($rows as &$row) {
        $planId = (int) ($row['plan_id'] ?? 0);
        if ($planId <= 0) {
            $row['subjects_count'] = 0;
            continue;
        }

        $row['subjects_count'] = count(get_curriculum_subjects_with_mdk(
            $planId,
            (int) $row['id'],
            get_group_course($row)
        ));
    }
    unset($row);

    return $rows;
}

function get_curriculum_items(int $planId, $itemType = 'subject'): array
{
    $typeCol = curriculum_items_has_column('item_type');
    $sql = 'SELECT ci.id, ci.curriculum_plan_id, ci.subject_id, ci.teacher_id, ci.semester, ci.sort_order,
                   sub.name AS subject_name,
                   u.full_name AS teacher_name';
    $parentCol = curriculum_items_has_column('parent_item_id');
    $gradingModeCol = curriculum_items_has_column('grading_mode');
    if ($typeCol) {
        $sql .= ', ci.item_type, ci.module_id, ci.practice_kind, ci.component_index,
                  ci.start_abs_semester, ci.end_abs_semester';
    }
    if ($parentCol) {
        $sql .= ', ci.parent_item_id';
    }
    if ($gradingModeCol) {
        $sql .= ', ci.grading_mode';
    }
    if (curriculum_items_has_column('attestation_form')) {
        $sql .= ', ci.attestation_form';
    }
    if (curriculum_items_has_column('grading_mode_2')) {
        $sql .= ', ci.grading_mode_2';
    }
    if (curriculum_items_has_column('attestation_form_2')) {
        $sql .= ', ci.attestation_form_2';
    }
    $hasTeacher2 = curriculum_items_has_column('teacher2_id');
    if ($hasTeacher2) {
        $sql .= ', ci.teacher2_id, u2.full_name AS teacher2_name';
    }
    $sql .= ' FROM curriculum_items ci
         INNER JOIN subjects sub ON sub.id = ci.subject_id
         LEFT JOIN users u ON u.id = ci.teacher_id';
    if ($hasTeacher2) {
        $sql .= ' LEFT JOIN users u2 ON u2.id = ci.teacher2_id';
    }
    $sql .= ' WHERE ci.curriculum_plan_id = ?';
    $params = [$planId];
    if ($typeCol && $itemType !== null) {
        if (is_array($itemType)) {
            $types = array_values(array_filter($itemType, 'is_string'));
            if ($types !== []) {
                $placeholders = implode(',', array_fill(0, count($types), '?'));
                $sql .= ' AND ci.item_type IN (' . $placeholders . ')';
                foreach ($types as $type) {
                    $params[] = $type;
                }
            }
        } else {
            $sql .= ' AND ci.item_type = ?';
            $params[] = $itemType;
        }
    }
    $sql .= ' ORDER BY ci.sort_order ASC, sub.name ASC';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    if ($parentCol) {
        foreach ($rows as &$row) {
            $row['parent_item_id'] = isset($row['parent_item_id']) ? (int) $row['parent_item_id'] : 0;
        }
        unset($row);
    }

    return $rows;
}

/**
 * Предметы плана + МДК группы, актуальные для текущего курса (для списка учебного плана).
 */
function get_curriculum_subjects_with_mdk(int $planId, int $groupId, int $course): array
{
    require_once __DIR__ . '/curriculum_composites.php';
    $items = get_curriculum_items($planId, ['subject', 'mdk', 'composite']);
    $seen = [];
    foreach ($items as $item) {
        $seen[(int) $item['id']] = true;
    }

    require_once __DIR__ . '/curriculum_modules.php';
    foreach (get_group_mdk_for_period($groupId, $course, null) as $mdk) {
        $id = (int) ($mdk['curriculum_item_id'] ?? $mdk['id'] ?? 0);
        if ($id < 1 || isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $items[] = [
            'id' => $id,
            'curriculum_plan_id' => (int) ($mdk['curriculum_plan_id'] ?? 0),
            'subject_id' => (int) ($mdk['subject_id'] ?? 0),
            'teacher_id' => $mdk['teacher_id'] ?? null,
            'semester' => (string) ($mdk['semester'] ?? 'both'),
            'sort_order' => (int) ($mdk['sort_order'] ?? 0),
            'subject_name' => (string) ($mdk['subject_name'] ?? ''),
            'teacher_name' => $mdk['teacher_name'] ?? null,
            'item_type' => 'mdk',
            'module_id' => $mdk['module_id'] ?? null,
            'parent_item_id' => (int) ($mdk['parent_item_id'] ?? 0),
            'practice_kind' => null,
            'component_index' => $mdk['component_index'] ?? null,
            'start_abs_semester' => $mdk['start_abs_semester'] ?? null,
            'end_abs_semester' => $mdk['end_abs_semester'] ?? null,
            'attestation_form' => $mdk['attestation_form'] ?? null,
            'grading_mode' => $mdk['grading_mode'] ?? null,
            'teacher2_id' => $mdk['teacher2_id'] ?? null,
            'teacher2_name' => $mdk['teacher2_name'] ?? null,
        ];
    }

    // В списке УП сверху — только родители; дети подгружаются отдельно
    $top = array_values(array_filter(
        $items,
        static fn (array $item): bool => (int) ($item['parent_item_id'] ?? 0) === 0
    ));

    return sort_curriculum_items_by_order($top);
}

function curriculum_list_item_in_semester(array $item, string $semester, int $course): bool
{
    if (!in_array($semester, ['1', '2'], true)) {
        return false;
    }

    $type = (string) ($item['item_type'] ?? 'subject');
    if ($type === 'mdk' && (int) ($item['start_abs_semester'] ?? 0) > 0) {
        require_once __DIR__ . '/curriculum_modules.php';

        return curriculum_item_covers_course_semester($item, $course, $semester);
    }

    return $item['semester'] === $semester || $item['semester'] === 'both';
}

function get_curriculum_item_by_id(int $itemId): ?array
{
    $stmt = db()->prepare(
        'SELECT ci.*, sub.name AS subject_name, cp.group_id, cp.academic_year,
                g.number AS group_number, g.specialty_id AS group_specialty_id, g.is_professionality,
                s.code AS specialty_code, s.name AS specialty_name,
                u.full_name AS teacher_name,
                u.email AS teacher_email,
                u.phone AS teacher_phone,
                u.position AS teacher_position
         FROM curriculum_items ci
         INNER JOIN subjects sub ON sub.id = ci.subject_id
         INNER JOIN curriculum_plans cp ON cp.id = ci.curriculum_plan_id
         INNER JOIN study_groups g ON g.id = cp.group_id
         INNER JOIN specialties s ON s.id = g.specialty_id
         LEFT JOIN users u ON u.id = ci.teacher_id
         WHERE ci.id = ?
         LIMIT 1'
    );
    $stmt->execute([$itemId]);
    $row = $stmt->fetch();
    if ($row) {
        $row['parent_item_id'] = isset($row['parent_item_id']) ? (int) $row['parent_item_id'] : 0;
        $row['curriculum_item_id'] = (int) $row['id'];
    }

    return $row ?: null;
}

/**
 * Предметы учебного плана группы за год — для ведомостей и других модулей.
 */
function get_group_curriculum_subjects(int $groupId, string $academicYear, ?string $semester = null): array
{
    $plan = get_curriculum_plan($groupId, $academicYear);
    if ($plan === null) {
        return [];
    }

    require_once __DIR__ . '/organization.php';
    require_once __DIR__ . '/curriculum_modules.php';

    $course = get_group_course($groupId);
    require_once __DIR__ . '/curriculum_composites.php';
    $items = get_curriculum_items((int) $plan['id'], ['subject', 'composite']);

    if ($semester !== null) {
        if (!validate_semester($semester)) {
            return [];
        }
        $items = array_values(array_filter(
            $items,
            static function (array $item) use ($semester): bool {
                return $item['semester'] === $semester || $item['semester'] === 'both';
            }
        ));

        foreach (get_group_mdk_for_period($groupId, $course, $semester) as $mdk) {
            $mdkPlanId = (int) ($mdk['curriculum_plan_id'] ?? 0);
            if ($mdkPlanId !== (int) $plan['id']) {
                continue;
            }
            $items[] = $mdk;
        }
    } else {
        foreach (get_group_mdk_for_period($groupId, $course, null) as $mdk) {
            $mdkPlanId = (int) ($mdk['curriculum_plan_id'] ?? 0);
            if ($mdkPlanId !== (int) $plan['id']) {
                continue;
            }
            $items[] = $mdk;
        }
    }

    $items = enrich_curriculum_items(sort_curriculum_items_by_order($items), $plan);

    return filter_curriculum_items_for_gradebook($items);
}

function sort_curriculum_items_by_order(array $items): array
{
    usort($items, static function (array $a, array $b): int {
        $cmp = ((int) ($a['sort_order'] ?? 0)) <=> ((int) ($b['sort_order'] ?? 0));
        if ($cmp !== 0) {
            return $cmp;
        }

        $nameCmp = strcmp((string) ($a['subject_name'] ?? ''), (string) ($b['subject_name'] ?? ''));
        if ($nameCmp !== 0) {
            return $nameCmp;
        }

        return ((int) ($a['id'] ?? $a['curriculum_item_id'] ?? 0))
            <=> ((int) ($b['id'] ?? $b['curriculum_item_id'] ?? 0));
    });

    return $items;
}

function enrich_curriculum_items(array $items, array $plan): array
{
    foreach ($items as &$item) {
        $item['curriculum_plan_id'] = (int) $plan['id'];
        $item['group_id'] = (int) $plan['group_id'];
        $item['academic_year'] = $plan['academic_year'];
        $item['curriculum_item_id'] = (int) $item['id'];
    }
    unset($item);

    return $items;
}

function curriculum_items_has_column(string $column): bool
{
    static $cache = [];
    if (array_key_exists($column, $cache)) {
        return $cache[$column];
    }
    $stmt = db()->query(
        'SHOW COLUMNS FROM curriculum_items LIKE ' . db()->quote($column)
    );
    $cache[$column] = (bool) $stmt->fetch();

    return $cache[$column];
}

function normalize_curriculum_grading_mode($value): string
{
    return $value === 'pass' || $value === true || $value === 1 || $value === '1'
        ? 'pass'
        : 'grade';
}

/** @return list<array{code:string,label:string,active:bool}> */
function default_curriculum_attestation_forms(): array
{
    return [
        ['code' => 'none', 'label' => 'Без ПА', 'active' => true],
        ['code' => 'credit', 'label' => 'Зачёт', 'active' => true],
        ['code' => 'diff_credit', 'label' => 'Дифф. зачёт', 'active' => true],
        ['code' => 'exam', 'label' => 'Экзамен', 'active' => true],
    ];
}

/**
 * Справочник видов ПА (из настроек админа).
 *
 * @return list<array{code:string,label:string,active:bool}>
 */
function get_curriculum_attestation_forms(): array
{
    require_once __DIR__ . '/gradebook.php';
    ensure_app_settings_value_column();
    $raw = get_app_setting('curriculum_attestation_forms');
    if ($raw === null || $raw === '') {
        return default_curriculum_attestation_forms();
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || $decoded === []) {
        return default_curriculum_attestation_forms();
    }

    $out = [];
    $seen = [];
    foreach ($decoded as $row) {
        if (!is_array($row)) {
            continue;
        }
        $code = normalize_curriculum_attestation_form_code((string) ($row['code'] ?? ''));
        $label = trim((string) ($row['label'] ?? ''));
        if ($code === null || $label === '' || isset($seen[$code])) {
            continue;
        }
        $seen[$code] = true;
        $out[] = [
            'code' => $code,
            'label' => mb_substr($label, 0, 80),
            'active' => !empty($row['active']),
        ];
    }

    return $out !== [] ? $out : default_curriculum_attestation_forms();
}

/** Код вида ПА: латиница, цифры, _ ; 1–32 символа. */
function normalize_curriculum_attestation_form_code(string $code): ?string
{
    $code = strtolower(trim($code));
    if ($code === '' || !preg_match('/^[a-z][a-z0-9_]{0,31}$/', $code)) {
        return null;
    }

    return $code;
}

/**
 * @param list<array{code?:string,label?:string,active?:mixed}>|array $rows
 * @return array{success:bool,error?:string,forms?:list}
 */
function save_curriculum_attestation_forms(array $rows): array
{
    require_once __DIR__ . '/gradebook.php';
    ensure_app_settings_value_column();

    $out = [];
    $seen = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $code = normalize_curriculum_attestation_form_code((string) ($row['code'] ?? ''));
        $label = trim((string) ($row['label'] ?? ''));
        if ($code === null) {
            return ['success' => false, 'error' => 'Некорректный код вида ПА (латиница, например credit).'];
        }
        if ($label === '') {
            return ['success' => false, 'error' => 'Укажите название для «' . $code . '».'];
        }
        if (isset($seen[$code])) {
            return ['success' => false, 'error' => 'Код «' . $code . '» повторяется.'];
        }
        $seen[$code] = true;
        $out[] = [
            'code' => $code,
            'label' => mb_substr($label, 0, 80),
            'active' => !empty($row['active']),
        ];
    }
    if ($out === []) {
        return ['success' => false, 'error' => 'Нужен хотя бы один вид ПА.'];
    }

    set_app_setting('curriculum_attestation_forms', json_encode($out, JSON_UNESCAPED_UNICODE));

    return ['success' => true, 'forms' => $out];
}

/**
 * @return array{success:bool,error?:string}
 */
function add_curriculum_attestation_form(string $label, string $code = ''): array
{
    $label = trim($label);
    if ($label === '') {
        return ['success' => false, 'error' => 'Укажите название вида ПА.'];
    }
    $code = trim($code);
    if ($code === '') {
        $code = curriculum_attestation_form_code_from_label($label);
    }
    $norm = normalize_curriculum_attestation_form_code($code);
    if ($norm === null) {
        return ['success' => false, 'error' => 'Код: латиница с маленькой буквы (например kursovoy).'];
    }
    $forms = get_curriculum_attestation_forms();
    foreach ($forms as $form) {
        if ($form['code'] === $norm) {
            return ['success' => false, 'error' => 'Такой код уже есть.'];
        }
    }
    $forms[] = ['code' => $norm, 'label' => mb_substr($label, 0, 80), 'active' => true];

    return save_curriculum_attestation_forms($forms);
}

/**
 * @return array{success:bool,error?:string}
 */
function update_curriculum_attestation_form(string $code, string $label, bool $active): array
{
    $norm = normalize_curriculum_attestation_form_code($code);
    if ($norm === null) {
        return ['success' => false, 'error' => 'Вид ПА не найден.'];
    }
    $label = trim($label);
    if ($label === '') {
        return ['success' => false, 'error' => 'Укажите название.'];
    }
    $forms = get_curriculum_attestation_forms();
    $found = false;
    foreach ($forms as &$form) {
        if ($form['code'] === $norm) {
            $form['label'] = mb_substr($label, 0, 80);
            $form['active'] = $active;
            $found = true;
            break;
        }
    }
    unset($form);
    if (!$found) {
        return ['success' => false, 'error' => 'Вид ПА не найден.'];
    }

    return save_curriculum_attestation_forms($forms);
}

/**
 * @return array{success:bool,error?:string,deactivated?:bool}
 */
function delete_curriculum_attestation_form(string $code): array
{
    $norm = normalize_curriculum_attestation_form_code($code);
    if ($norm === null) {
        return ['success' => false, 'error' => 'Вид ПА не найден.'];
    }
    if ($norm === 'none') {
        return ['success' => false, 'error' => '«Без ПА» удалять нельзя — можно отключить.'];
    }
    $forms = get_curriculum_attestation_forms();
    $inUse = curriculum_attestation_form_is_used($norm);
    if ($inUse) {
        $currentLabel = curriculum_attestation_form_label($norm);
        $result = update_curriculum_attestation_form($norm, $currentLabel, false);
        if ($result['success']) {
            $result['deactivated'] = true;
        }

        return $result;
    }
    $next = [];
    foreach ($forms as $form) {
        if ($form['code'] !== $norm) {
            $next[] = $form;
        }
    }
    if ($next === []) {
        return ['success' => false, 'error' => 'Нельзя удалить последний вид ПА.'];
    }

    return save_curriculum_attestation_forms($next);
}

function curriculum_attestation_form_is_used(string $code): bool
{
    if (!curriculum_items_has_column('attestation_form')) {
        return false;
    }
    $sql = 'SELECT 1 FROM curriculum_items WHERE attestation_form = ?';
    $params = [$code];
    if (curriculum_items_has_column('attestation_form_2')) {
        $sql .= ' OR attestation_form_2 = ?';
        $params[] = $code;
    }
    $sql .= ' LIMIT 1';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    return (bool) $stmt->fetch();
}

function curriculum_attestation_form_code_from_label(string $label): string
{
    $map = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
        'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm',
        'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
        'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '',
        'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
    ];
    $label = mb_strtolower(trim($label), 'UTF-8');
    $out = '';
    $len = mb_strlen($label, 'UTF-8');
    for ($i = 0; $i < $len; $i++) {
        $ch = mb_substr($label, $i, 1, 'UTF-8');
        if (isset($map[$ch])) {
            $out .= $map[$ch];
        } elseif (preg_match('/[a-z0-9]/', $ch)) {
            $out .= $ch;
        } else {
            $out .= '_';
        }
    }
    $out = trim(preg_replace('/_+/', '_', $out) ?? '', '_');
    if ($out === '' || !preg_match('/^[a-z]/', $out)) {
        $out = 'pa_' . substr(md5($label), 0, 6);
    }

    return substr($out, 0, 32);
}

/** Коды активных видов ПА (для select в УП). */
function curriculum_attestation_form_values(bool $activeOnly = true): array
{
    $codes = [];
    foreach (get_curriculum_attestation_forms() as $form) {
        if ($activeOnly && !$form['active']) {
            continue;
        }
        $codes[] = $form['code'];
    }

    return $codes;
}

function curriculum_attestation_form_label(?string $form): string
{
    if ($form === null || $form === '') {
        return 'По умолчанию';
    }
    foreach (get_curriculum_attestation_forms() as $row) {
        if ($row['code'] === $form) {
            return $row['label'];
        }
    }
    $legacy = [
        'none' => 'Без ПА',
        'credit' => 'Зачёт',
        'diff_credit' => 'Дифф. зачёт',
        'exam' => 'Экзамен',
    ];

    return $legacy[$form] ?? $form;
}

/**
 * @return ?string null (legacy / пусто), иначе код из справочника
 */
function normalize_curriculum_attestation_form($value): ?string
{
    if ($value === null || $value === '' || $value === 'default' || $value === 'legacy') {
        return null;
    }
    $value = (string) $value;
    foreach (get_curriculum_attestation_forms() as $form) {
        if ($form['code'] === $value) {
            return $value;
        }
    }
    // Уже сохранённые в УП коды, даже если вид отключили.
    if (normalize_curriculum_attestation_form_code($value) === $value) {
        return $value;
    }

    return null;
}

/** Нормализация семестра для выбора режима (1|2). */
function curriculum_resolve_mode_semester(?string $semester, ?array $item = null): string
{
    $itemSem = (string) ($item['semester'] ?? 'both');
    if ($itemSem === '1' || $itemSem === '2') {
        return $itemSem;
    }

    $sem = (string) ($semester ?? '');
    if ($sem === '2') {
        return '2';
    }
    if ($sem === '1') {
        return '1';
    }
    if (function_exists('get_active_gradebook_period')) {
        $active = get_active_gradebook_period();
        return ((string) ($active['semester'] ?? '1')) === '2' ? '2' : '1';
    }

    return '1';
}

/** Режим итога (grade|pass) с учётом семестра для предметов «1 и 2». */
function curriculum_item_grading_mode_for_semester(array $item, ?string $semester = null): string
{
    $base = normalize_curriculum_grading_mode($item['grading_mode'] ?? 'grade');
    if ((string) ($item['semester'] ?? 'both') !== 'both') {
        return $base;
    }
    if (curriculum_resolve_mode_semester($semester, $item) !== '2') {
        return $base;
    }
    if (!curriculum_items_has_column('grading_mode_2')) {
        return $base;
    }
    $mode2 = $item['grading_mode_2'] ?? null;
    if ($mode2 === null || $mode2 === '') {
        return $base;
    }

    return normalize_curriculum_grading_mode($mode2);
}

/** Форма ПА с учётом семестра для предметов «1 и 2». */
function curriculum_item_attestation_form_for_semester(array $item, ?string $semester = null): ?string
{
    $base = normalize_curriculum_attestation_form($item['attestation_form'] ?? null);
    if ((string) ($item['semester'] ?? 'both') !== 'both') {
        return $base;
    }
    if (curriculum_resolve_mode_semester($semester, $item) !== '2') {
        return $base;
    }
    if (!curriculum_items_has_column('attestation_form_2')) {
        return $base;
    }
    if (!array_key_exists('attestation_form_2', $item)) {
        return $base;
    }
    $form2 = $item['attestation_form_2'];
    if ($form2 === null || $form2 === '') {
        return $base;
    }

    return normalize_curriculum_attestation_form($form2);
}

/**
 * Сохранить настройки 2 семестра (только для semester=both; иначе сброс).
 */
function curriculum_set_semester2_modes(
    int $itemId,
    string $semester,
    ?string $gradingMode2 = null,
    $attestationForm2 = null
): void {
    if ($itemId <= 0) {
        return;
    }
    require_once __DIR__ . '/curriculum_composites.php';
    ensure_curriculum_composites_schema();
    $hasMode2 = curriculum_items_has_column('grading_mode_2');
    $hasForm2 = curriculum_items_has_column('attestation_form_2');
    if (!$hasMode2 && !$hasForm2) {
        return;
    }

    if ($semester !== 'both') {
        $gradingMode2 = null;
        $attestationForm2 = null;
    } else {
        $gradingMode2 = $gradingMode2 !== null && $gradingMode2 !== ''
            ? normalize_curriculum_grading_mode($gradingMode2)
            : null;
        $attestationForm2 = normalize_curriculum_attestation_form($attestationForm2);
    }

    if ($hasMode2 && $hasForm2) {
        db()->prepare('UPDATE curriculum_items SET grading_mode_2 = ?, attestation_form_2 = ? WHERE id = ?')
            ->execute([$gradingMode2, $attestationForm2, $itemId]);
        return;
    }
    if ($hasMode2) {
        db()->prepare('UPDATE curriculum_items SET grading_mode_2 = ? WHERE id = ?')
            ->execute([$gradingMode2, $itemId]);
    }
    if ($hasForm2) {
        db()->prepare('UPDATE curriculum_items SET attestation_form_2 = ? WHERE id = ?')
            ->execute([$attestationForm2, $itemId]);
    }
}

/**
 * Есть ли ПА у позиции УП.
 * NULL (не задано) — старые правила: у раздела нет, у предмета/родителя есть.
 * $semester — для предметов «1 и 2» (иначе берётся активный период).
 */
function curriculum_item_has_attestation(?array $item, ?string $semester = null): bool
{
    if ($item === null) {
        return false;
    }
    $form = curriculum_item_attestation_form_for_semester($item, $semester);
    if ($form === 'none') {
        return false;
    }
    if ($form !== null && $form !== '') {
        return true;
    }

    return (int) ($item['parent_item_id'] ?? 0) <= 0;
}

/**
 * После смены формы ПА: если у родителя ПА выключена, а у раздела включена —
 * перенести баллы ручного БРС с родителя на раздел(ы).
 *
 * @return array{transferred:int,targets:list<int>,deleted_parent:int}|null
 */
function curriculum_transfer_manual_brs_pa_if_needed(int $parentItemId): ?array
{
    if ($parentItemId <= 0) {
        return null;
    }
    $bootstrap = __DIR__ . '/../modules/manual_brs/bootstrap.php';
    $dataFile = __DIR__ . '/../modules/manual_brs/includes/data.php';
    if (!is_file($bootstrap) || !is_file($dataFile)) {
        return null;
    }
    require_once __DIR__ . '/gradebook.php';
    if (!is_manual_brs_gradebook_active()) {
        return null;
    }
    require_once $bootstrap;
    require_once $dataFile;
    manual_brs_ensure_schema();

    return manual_brs_transfer_parent_pa_to_parts($parentItemId);
}

function render_curriculum_attestation_form_options(?string $selected = null): string
{
    $selected = normalize_curriculum_attestation_form($selected);
    $html = '<option value=""' . ($selected === null ? ' selected' : '') . '>'
        . 'По умолчанию (как сейчас)</option>';
    $codes = curriculum_attestation_form_values(true);
    if ($selected !== null && !in_array($selected, $codes, true)) {
        $codes[] = $selected;
    }
    foreach ($codes as $value) {
        $html .= '<option value="' . e($value) . '"'
            . ($selected === $value ? ' selected' : '') . '>'
            . e(curriculum_attestation_form_label($value)) . '</option>';
    }

    return $html;
}

function add_curriculum_item(
    int $planId,
    string $subjectName,
    string $semester,
    ?int $teacherId = null,
    string $gradingMode = 'grade',
    $attestationForm = null,
    ?string $gradingMode2 = null,
    $attestationForm2 = null
): array {
    $plan = get_curriculum_plan_by_id($planId);
    if ($plan === null) {
        return ['success' => false, 'error' => 'Учебный план не найден.'];
    }

    if (!validate_semester($semester)) {
        return ['success' => false, 'error' => 'Выберите семестр: 1, 2 или 1 и 2.'];
    }

    $subjectResult = get_or_create_subject($subjectName);
    if (!$subjectResult['success']) {
        return $subjectResult;
    }

    $teacherCheck = normalize_curriculum_teacher_id($teacherId);
    if (!$teacherCheck['success']) {
        return $teacherCheck;
    }
    $teacherId = $teacherCheck['teacher_id'];
    $gradingMode = normalize_curriculum_grading_mode($gradingMode);
    $attestationForm = normalize_curriculum_attestation_form($attestationForm);

    $subjectId = (int) $subjectResult['subject_id'];

    $stmt = db()->prepare(
        'SELECT id FROM curriculum_items
         WHERE curriculum_plan_id = ? AND subject_id = ?
         LIMIT 1'
    );
    $stmt->execute([$planId, $subjectId]);
    if ($stmt->fetch()) {
        return ['success' => false, 'error' => 'Этот предмет уже есть в учебном плане группы.'];
    }

    $sortOrder = get_next_curriculum_sort_order($planId);
    $gradingModeCol = db()->query("SHOW COLUMNS FROM curriculum_items LIKE 'grading_mode'")->fetch();

    try {
        $typeCol = db()->query("SHOW COLUMNS FROM curriculum_items LIKE 'item_type'")->fetch();
        if ($typeCol && $gradingModeCol) {
            $stmt = db()->prepare(
                'INSERT INTO curriculum_items
                    (curriculum_plan_id, subject_id, item_type, teacher_id, semester, grading_mode, sort_order)
                 VALUES (?, ?, \'subject\', ?, ?, ?, ?)'
            );
            $stmt->execute([$planId, $subjectId, $teacherId, $semester, $gradingMode, $sortOrder]);
        } elseif ($typeCol) {
            $stmt = db()->prepare(
                'INSERT INTO curriculum_items (curriculum_plan_id, subject_id, item_type, teacher_id, semester, sort_order)
                 VALUES (?, ?, \'subject\', ?, ?, ?)'
            );
            $stmt->execute([$planId, $subjectId, $teacherId, $semester, $sortOrder]);
        } elseif ($gradingModeCol) {
            $stmt = db()->prepare(
                'INSERT INTO curriculum_items
                    (curriculum_plan_id, subject_id, teacher_id, semester, grading_mode, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$planId, $subjectId, $teacherId, $semester, $gradingMode, $sortOrder]);
        } else {
            $stmt = db()->prepare(
                'INSERT INTO curriculum_items (curriculum_plan_id, subject_id, teacher_id, semester, sort_order)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$planId, $subjectId, $teacherId, $semester, $sortOrder]);
        }
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
            return ['success' => false, 'error' => 'Этот предмет уже есть в учебном плане группы.'];
        }
        throw $e;
    }

    $newId = (int) db()->lastInsertId();
    if ($newId <= 0) {
        $lookup = db()->prepare(
            'SELECT id FROM curriculum_items
             WHERE curriculum_plan_id = ? AND subject_id = ?
             ORDER BY id DESC
             LIMIT 1'
        );
        $lookup->execute([$planId, $subjectId]);
        $newId = (int) ($lookup->fetchColumn() ?: 0);
    }
    if ($newId <= 0) {
        return ['success' => false, 'error' => 'Предмет не сохранился. Попробуйте ещё раз.'];
    }

    $attCol = db()->query("SHOW COLUMNS FROM curriculum_items LIKE 'attestation_form'")->fetch();
    if ($attCol) {
        db()->prepare('UPDATE curriculum_items SET attestation_form = ? WHERE id = ?')
            ->execute([$attestationForm, $newId]);
    }
    curriculum_set_semester2_modes($newId, $semester, $gradingMode2, $attestationForm2);

    return ['success' => true, 'id' => $newId];
}

function update_curriculum_item(
    int $itemId,
    string $subjectName,
    string $semester,
    ?int $teacherId = null,
    string $gradingMode = 'grade',
    $attestationForm = null,
    ?int $teacher2Id = null,
    ?string $gradingMode2 = null,
    $attestationForm2 = null
): array {
    $item = get_curriculum_item_by_id($itemId);
    if ($item === null) {
        return ['success' => false, 'error' => 'Запись не найдена.'];
    }

    if (!validate_semester($semester)) {
        return ['success' => false, 'error' => 'Выберите семестр: 1, 2 или 1 и 2.'];
    }

    $subjectResult = get_or_create_subject($subjectName);
    if (!$subjectResult['success']) {
        return $subjectResult;
    }

    $teacherCheck = normalize_curriculum_teacher_id($teacherId);
    if (!$teacherCheck['success']) {
        return $teacherCheck;
    }
    $teacherId = $teacherCheck['teacher_id'];
    $gradingMode = normalize_curriculum_grading_mode($gradingMode);
    $attestationForm = normalize_curriculum_attestation_form($attestationForm);

    $subjectId = $subjectResult['subject_id'];
    $planId = (int) $item['curriculum_plan_id'];

    $stmt = db()->prepare(
        'SELECT id FROM curriculum_items
         WHERE curriculum_plan_id = ? AND subject_id = ? AND id <> ?
         LIMIT 1'
    );
    $stmt->execute([$planId, $subjectId, $itemId]);
    if ($stmt->fetch()) {
        return ['success' => false, 'error' => 'Этот предмет уже есть в учебном плане группы.'];
    }

    $gradingModeCol = db()->query("SHOW COLUMNS FROM curriculum_items LIKE 'grading_mode'")->fetch();
    $attCol = db()->query("SHOW COLUMNS FROM curriculum_items LIKE 'attestation_form'")->fetch();
    if ($gradingModeCol && $attCol) {
        $stmt = db()->prepare(
            'UPDATE curriculum_items
             SET subject_id = ?, teacher_id = ?, semester = ?, grading_mode = ?, attestation_form = ?
             WHERE id = ?'
        );
        $stmt->execute([$subjectId, $teacherId, $semester, $gradingMode, $attestationForm, $itemId]);
    } elseif ($gradingModeCol) {
        $stmt = db()->prepare(
            'UPDATE curriculum_items
             SET subject_id = ?, teacher_id = ?, semester = ?, grading_mode = ?
             WHERE id = ?'
        );
        $stmt->execute([$subjectId, $teacherId, $semester, $gradingMode, $itemId]);
    } elseif ($attCol) {
        $stmt = db()->prepare(
            'UPDATE curriculum_items
             SET subject_id = ?, teacher_id = ?, semester = ?, attestation_form = ?
             WHERE id = ?'
        );
        $stmt->execute([$subjectId, $teacherId, $semester, $attestationForm, $itemId]);
    } else {
        $stmt = db()->prepare(
            'UPDATE curriculum_items SET subject_id = ?, teacher_id = ?, semester = ? WHERE id = ?'
        );
        $stmt->execute([$subjectId, $teacherId, $semester, $itemId]);
    }

    $t2 = curriculum_set_teacher2($itemId, $teacher2Id);
    if (!$t2['success']) {
        return $t2;
    }

    curriculum_set_semester2_modes($itemId, $semester, $gradingMode2, $attestationForm2);
    curriculum_transfer_manual_brs_pa_if_needed($itemId);

    return ['success' => true];
}

function normalize_curriculum_teacher_id(?int $teacherId): array
{
    if ($teacherId === null || $teacherId === 0) {
        return ['success' => true, 'teacher_id' => null];
    }

    $stmt = db()->prepare(
        "SELECT id FROM users WHERE id = ? AND role = 'teacher' AND is_active = 1 LIMIT 1"
    );
    $stmt->execute([$teacherId]);
    if (!$stmt->fetch()) {
        return ['success' => false, 'error' => 'Преподаватель не найден.'];
    }

    return ['success' => true, 'teacher_id' => $teacherId];
}

/** Сохранить второго преподавателя (тот же, что первый — сбрасывается). */
function curriculum_set_teacher2(int $itemId, ?int $teacher2Id): array
{
    if ($itemId <= 0) {
        return ['success' => true];
    }
    require_once __DIR__ . '/curriculum_composites.php';
    ensure_curriculum_composites_schema();
    if (!curriculum_items_has_column('teacher2_id')) {
        return ['success' => true];
    }

    $check = normalize_curriculum_teacher_id($teacher2Id);
    if (!$check['success']) {
        return $check;
    }
    $teacher2Id = $check['teacher_id'];
    $item = get_curriculum_item_by_id($itemId);
    if ($item === null) {
        return ['success' => false, 'error' => 'Запись не найдена.'];
    }
    if ($teacher2Id !== null && (int) ($item['teacher_id'] ?? 0) === $teacher2Id) {
        $teacher2Id = null;
    }

    db()->prepare('UPDATE curriculum_items SET teacher2_id = ? WHERE id = ?')
        ->execute([$teacher2Id, $itemId]);

    return ['success' => true];
}

function curriculum_item_is_assigned_teacher(?array $item, int $userId): bool
{
    if ($item === null || $userId <= 0) {
        return false;
    }

    if ((int) ($item['teacher_id'] ?? 0) === $userId
        || (int) ($item['teacher2_id'] ?? 0) === $userId
    ) {
        return true;
    }

    $itemId = (int) ($item['curriculum_item_id'] ?? $item['id'] ?? 0);
    if ($itemId <= 0) {
        return false;
    }
    if (!function_exists('get_teacher_curriculum_subgroup')) {
        require_once __DIR__ . '/curriculum_subgroups.php';
    }

    return get_teacher_curriculum_subgroup($itemId, $userId) !== null;
}

/** Подпись преподавателей для карточек журнала / УП. */
function curriculum_format_teachers_label(array $item): string
{
    $names = [];
    $t1 = trim((string) ($item['teacher_name'] ?? ''));
    $t2 = trim((string) ($item['teacher2_name'] ?? ''));
    if ($t1 !== '') {
        $names[] = $t1;
    }
    if ($t2 !== '' && $t2 !== $t1) {
        $names[] = $t2;
    }

    return implode(', ', $names);
}

/** Краткая подпись режима оценивания + формы ПА для одного семестра. */
function curriculum_item_pa_label_for_semester(array $item, string $semesterKey): string
{
    $mode = curriculum_item_grading_mode_for_semester($item, $semesterKey);
    $form = curriculum_item_attestation_form_for_semester($item, $semesterKey);
    $parts = [];
    if ($mode === 'pass') {
        $parts[] = 'зачёт (без оценки)';
    }
    if ($form !== null && $form !== 'none') {
        $parts[] = curriculum_attestation_form_label($form);
    } elseif ($form === 'none') {
        $parts[] = 'без ПА';
    }
    if ($parts === []) {
        return 'оценка';
    }

    return implode(' · ', $parts);
}

/**
 * Информативный блок карточки предмета в УП.
 */
function render_curriculum_item_meta_block(array $item, string $listSemester = '1'): string
{
    $itemId = (int) ($item['id'] ?? $item['curriculum_item_id'] ?? 0);
    $semester = (string) ($item['semester'] ?? 'both');
    $rows = [];

    $rows[] = '<div class="curriculum-item__meta-row">'
        . '<span class="curriculum-item__meta-label">Семестр</span>'
        . '<span class="curriculum-item__meta-value">' . e(semester_label($semester)) . '</span>'
        . '</div>';

    if ($semester === 'both') {
        $pa1 = curriculum_item_pa_label_for_semester($item, '1');
        $pa2 = curriculum_item_pa_label_for_semester($item, '2');
        if ($pa1 === $pa2) {
            $rows[] = '<div class="curriculum-item__meta-row">'
                . '<span class="curriculum-item__meta-label">ПА</span>'
                . '<span class="curriculum-item__meta-value">' . e($pa1) . '</span>'
                . '</div>';
        } else {
            $rows[] = '<div class="curriculum-item__meta-row">'
                . '<span class="curriculum-item__meta-label">ПА</span>'
                . '<span class="curriculum-item__meta-value">'
                . '1 сем.: ' . e($pa1) . '<br>2 сем.: ' . e($pa2)
                . '</span></div>';
        }
    } else {
        $semKey = $semester === '2' ? '2' : '1';
        $rows[] = '<div class="curriculum-item__meta-row">'
            . '<span class="curriculum-item__meta-label">ПА</span>'
            . '<span class="curriculum-item__meta-value">'
            . e(curriculum_item_pa_label_for_semester($item, $semKey))
            . '</span></div>';
    }

    $subgroups = [];
    if ($itemId > 0) {
        if (!function_exists('get_curriculum_subgroups')) {
            $sgFile = __DIR__ . '/curriculum_subgroups.php';
            if (is_file($sgFile)) {
                require_once $sgFile;
            }
        }
        if (function_exists('get_curriculum_subgroups')) {
            $subgroups = get_curriculum_subgroups($itemId);
        }
    }

    if ($subgroups !== []) {
        $sgHtml = '<ul class="curriculum-item__subgroups">';
        foreach ($subgroups as $sg) {
            $teacher = trim((string) ($sg['teacher_name'] ?? ''));
            $sgHtml .= '<li><strong>' . e((string) $sg['name']) . '</strong>'
                . ' · ' . e($teacher !== '' ? $teacher : 'преподаватель не назначен')
                . ' · студ.: ' . (int) ($sg['student_count'] ?? 0)
                . '</li>';
        }
        $sgHtml .= '</ul>';
        $rows[] = '<div class="curriculum-item__meta-row curriculum-item__meta-row--block">'
            . '<span class="curriculum-item__meta-label">Подгруппы</span>'
            . '<span class="curriculum-item__meta-value">' . $sgHtml . '</span>'
            . '</div>';
    } else {
        $teacherName = curriculum_format_teachers_label($item);
        $rows[] = '<div class="curriculum-item__meta-row">'
            . '<span class="curriculum-item__meta-label">Преподаватель</span>'
            . '<span class="curriculum-item__meta-value">'
            . e($teacherName !== '' ? $teacherName : 'не назначен')
            . '</span></div>';
    }

    $childrenCount = 0;
    if (function_exists('get_curriculum_item_children')) {
        $childrenCount = count(get_curriculum_item_children($itemId, $listSemester));
    }
    if ($childrenCount > 0) {
        $rows[] = '<div class="curriculum-item__meta-row">'
            . '<span class="curriculum-item__meta-label">Разделы</span>'
            . '<span class="curriculum-item__meta-value">' . $childrenCount . '</span>'
            . '</div>';
    }

    return '<div class="curriculum-item__meta">' . implode('', $rows) . '</div>';
}

function delete_curriculum_item(int $itemId): array
{
    if (get_curriculum_item_by_id($itemId) === null) {
        return ['success' => false, 'error' => 'Запись не найдена.'];
    }

    $stmt = db()->prepare('DELETE FROM curriculum_items WHERE id = ?');
    $stmt->execute([$itemId]);

    return ['success' => true];
}

function get_next_curriculum_sort_order(int $planId): int
{
    $stmt = db()->prepare(
        'SELECT COALESCE(MAX(sort_order), 0) + 1 FROM curriculum_items WHERE curriculum_plan_id = ?'
    );
    $stmt->execute([$planId]);

    return (int) $stmt->fetchColumn();
}

function move_curriculum_item(
    int $planId,
    int $itemId,
    string $direction,
    string $listSemester,
    int $course
): array {
    if (!in_array($direction, ['up', 'down'], true)) {
        return ['success' => false, 'error' => 'Некорректное направление.'];
    }
    if (!in_array($listSemester, ['1', '2'], true)) {
        return ['success' => false, 'error' => 'Некорректный семестр списка.'];
    }

    $plan = get_curriculum_plan_by_id($planId);
    if ($plan === null) {
        return ['success' => false, 'error' => 'Учебный план не найден.'];
    }

    $item = get_curriculum_item_by_id($itemId);
    if ($item === null || (int) $item['group_id'] !== (int) $plan['group_id']) {
        return ['success' => false, 'error' => 'Запись не найдена.'];
    }

    $groupId = (int) $plan['group_id'];
    $full = get_curriculum_subjects_with_mdk($planId, $groupId, $course);
    $list = array_values(array_filter(
        $full,
        static function (array $row) use ($listSemester, $course): bool {
            return curriculum_list_item_in_semester($row, $listSemester, $course);
        }
    ));

    $index = null;
    foreach ($list as $i => $row) {
        if ((int) $row['id'] === $itemId) {
            $index = $i;
            break;
        }
    }
    if ($index === null) {
        return ['success' => false, 'error' => 'Предмет не найден в списке семестра.'];
    }

    $swapIndex = $direction === 'up' ? $index - 1 : $index + 1;
    if ($swapIndex < 0 || $swapIndex >= count($list)) {
        return ['success' => true];
    }

    $idA = (int) $list[$index]['id'];
    $idB = (int) $list[$swapIndex]['id'];
    $posA = null;
    $posB = null;
    foreach ($full as $i => $row) {
        $id = (int) $row['id'];
        if ($id === $idA) {
            $posA = $i;
        }
        if ($id === $idB) {
            $posB = $i;
        }
    }
    if ($posA === null || $posB === null) {
        return ['success' => false, 'error' => 'Не удалось определить порядок предметов.'];
    }

    $tmp = $full[$posA];
    $full[$posA] = $full[$posB];
    $full[$posB] = $tmp;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('UPDATE curriculum_items SET sort_order = ? WHERE id = ?');
        foreach ($full as $i => $row) {
            $stmt->execute([$i + 1, (int) $row['id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();

        return ['success' => false, 'error' => 'Не удалось сохранить порядок предметов.'];
    }

    return ['success' => true];
}

function render_semester_options(string $selected = '1'): string
{
    $html = '';

    foreach (CURRICULUM_SEMESTERS as $semester) {
        $isSelected = $semester === $selected ? ' selected' : '';
        $html .= '<option value="' . e($semester) . '"' . $isSelected . '>'
            . e(semester_label($semester)) . '</option>';
    }

    return $html;
}

function render_curriculum_semester_table(
    array $items,
    int $groupId,
    string $academicYear,
    string $listSemester = '1',
    int $managePartsItemId = 0
): string {
    if ($items === []) {
        return '<p class="text-muted">Нет предметов.</p>';
    }

    require_once __DIR__ . '/curriculum_composites.php';
    $teachers = function_exists('get_all_teachers') ? get_all_teachers() : [];
    $teacherOptions = '<option value="">— Не назначен —</option>';
    foreach ($teachers as $teacher) {
        if (!(int) ($teacher['is_active'] ?? 1)) {
            continue;
        }
        $teacherOptions .= '<option value="' . (int) $teacher['id'] . '">'
            . e((string) $teacher['full_name']) . '</option>';
    }

    $html = '<div class="curriculum-list">';

    $total = count($items);
    foreach ($items as $index => $item) {
        $id = (int) $item['id'];
        $year = e(urlencode($academicYear));
        $itemType = (string) ($item['item_type'] ?? 'subject');
        $isMdk = ($itemType === 'mdk');
        $isComposite = ($itemType === 'composite');
        $children = get_curriculum_item_children($id, $listSemester);
        $showPartsUi = $children !== []
            || $managePartsItemId === $id
            || curriculum_item_has_children($id);

        $titleHtml = '<span class="curriculum-item__index">' . ($index + 1) . '.</span> '
            . e($item['subject_name']);
        if ($isMdk) {
            $titleHtml .= ' <span class="badge badge--role badge--semester-1">МДК</span>';
        }
        if ($isComposite) {
            $titleHtml .= ' <span class="badge badge--role badge--semester-2">БВС</span>';
        }
        $isPassMode = (($item['grading_mode'] ?? 'grade') === 'pass');

        $actions = render_curriculum_order_buttons($id, $listSemester, $index, $total);
        if ($isMdk) {
            require_once __DIR__ . '/curriculum_modules.php';
            $mdkModuleId = (int) ($item['module_id'] ?? 0);
            $mdkIndex = (int) ($item['component_index'] ?? 1);
            $mdkModule = $mdkModuleId > 0 ? get_curriculum_module_by_id($mdkModuleId) : null;
            $mdkNumber = (int) ($mdkModule['number'] ?? 0);
            $mdkCode = $mdkNumber > 0 ? format_mdk_code($mdkNumber, $mdkIndex) : 'МДК';
            $mdkTitle = mdk_title_from_subject_name((string) $item['subject_name'], $mdkNumber, $mdkIndex);
            $actions .= '<button type="button" class="btn btn--ghost btn--sm"'
                . ' data-curriculum-mdk-edit-open'
                . ' data-item-id="' . $id . '"'
                . ' data-module-id="' . $mdkModuleId . '"'
                . ' data-component-index="' . $mdkIndex . '"'
                . ' data-mdk-code="' . e($mdkCode) . '"'
                . ' data-component-title="' . e($mdkTitle) . '"'
                . ' data-start-abs="' . (int) ($item['start_abs_semester'] ?? 1) . '"'
                . ' data-end-abs="' . (int) ($item['end_abs_semester'] ?? 1) . '"'
                . ' data-teacher-id="' . (int) ($item['teacher_id'] ?? 0) . '"'
                . ' data-teacher2-id="' . (int) ($item['teacher2_id'] ?? 0) . '"'
                . ' data-has-parts="' . ($children !== [] ? '1' : '0') . '"'
                . ' data-redirect-tab="subjects"'
                . '>Редактировать</button>'
                . '<a href="curriculum_edit.php?group_id=' . $groupId . '&year=' . $year
                . '&tab=subjects&manage_subgroups=' . $id . '#curriculum-subgroups"'
                . ' class="btn btn--ghost btn--sm">Подгруппы</a>'
                . '<a href="curriculum_ktp.php?item_id=' . $id . '&group_id=' . $groupId . '&year=' . $year
                . '" class="btn btn--ghost btn--sm">КТП</a>'
                . '<form method="post" class="inline-form" onsubmit="return confirm(\'Удалить МДК из модуля?\');">'
                . csrf_field()
                . '<input type="hidden" name="curriculum_action" value="delete_module_component">'
                . '<input type="hidden" name="item_id" value="' . $id . '">'
                . '<input type="hidden" name="redirect_tab" value="subjects">'
                . '<button type="submit" class="btn btn--danger btn--sm">Удалить</button>'
                . '</form>';
        } else {
            $actions .= '<button type="button" class="btn btn--ghost btn--sm"'
                . ' data-curriculum-edit-open'
                . ' data-item-id="' . $id . '"'
                . ' data-subject-name="' . e($item['subject_name']) . '"'
                . ' data-semester="' . e((string) $item['semester']) . '"'
                . ' data-teacher-id="' . (int) ($item['teacher_id'] ?? 0) . '"'
                . ' data-teacher2-id="' . (int) ($item['teacher2_id'] ?? 0) . '"'
                . ' data-has-parts="' . ($children !== [] || $isComposite ? '1' : '0') . '"'
                . ' data-grading-mode="' . ($isPassMode ? 'pass' : 'grade') . '"'
                . ' data-grading-mode-2="' . e((string) ($item['grading_mode_2'] ?? '')) . '"'
                . ' data-attestation-form="' . e((string) ($item['attestation_form'] ?? '')) . '"'
                . ' data-attestation-form-2="' . e((string) ($item['attestation_form_2'] ?? '')) . '"'
                . '>Изменить</button>'
                . '<a href="curriculum_edit.php?group_id=' . $groupId . '&year=' . $year
                . '&tab=subjects&manage_subgroups=' . $id . '#curriculum-subgroups"'
                . ' class="btn btn--ghost btn--sm">Подгруппы</a>'
                . '<a href="curriculum_ktp.php?item_id=' . $id . '&group_id=' . $groupId . '&year=' . $year
                . '" class="btn btn--ghost btn--sm">КТП</a>'
                . '<form method="post" class="inline-form" onsubmit="return confirm(\'Удалить предмет из учебного плана?\');">'
                . csrf_field()
                . '<input type="hidden" name="curriculum_action" value="delete_item">'
                . '<input type="hidden" name="item_id" value="' . $id . '">'
                . '<button type="submit" class="btn btn--danger btn--sm">Удалить</button>'
                . '</form>';
        }

        $html .= '<article class="curriculum-item">'
            . '<div class="curriculum-item__title">' . $titleHtml . '</div>'
            . render_curriculum_item_meta_block($item, $listSemester)
            . '<div class="curriculum-item__actions">' . $actions . '</div>';

        foreach ($children as $part) {
            $partId = (int) $part['id'];
            $partSemester = (string) ($part['semester'] ?? 'both');
            $html .= '<div class="curriculum-item curriculum-item--part">'
                . '<div class="curriculum-item__title">'
                . '↳ ' . e((string) $part['subject_name'])
                . ' <span class="badge badge--role">раздел</span>'
                . '</div>'
                . render_curriculum_item_meta_block($part, $listSemester)
                . '<div class="curriculum-item__actions">'
                . '<button type="button" class="btn btn--ghost btn--sm"'
                . ' data-curriculum-part-edit-open'
                . ' data-item-id="' . $partId . '"'
                . ' data-parent-item-id="' . $id . '"'
                . ' data-subject-name="' . e((string) $part['subject_name']) . '"'
                . ' data-teacher-id="' . (int) ($part['teacher_id'] ?? 0) . '"'
                . ' data-teacher2-id="' . (int) ($part['teacher2_id'] ?? 0) . '"'
                . ' data-semester="' . e($partSemester) . '"'
                . ' data-attestation-form="' . e((string) ($part['attestation_form'] ?? '')) . '"'
                . '>Изменить</button>'
                . '<a href="curriculum_ktp.php?item_id=' . $partId . '&group_id=' . $groupId . '&year=' . $year
                . '" class="btn btn--ghost btn--sm">КТП</a>'
                . '<form method="post" class="inline-form" onsubmit="return confirm(\'Убрать раздел из этого семестра?\');">'
                . csrf_field()
                . '<input type="hidden" name="curriculum_action" value="delete_part">'
                . '<input type="hidden" name="item_id" value="' . $partId . '">'
                . '<input type="hidden" name="parent_item_id" value="' . $id . '">'
                . '<input type="hidden" name="list_semester" value="' . e($listSemester) . '">'
                . '<button type="submit" class="btn btn--danger btn--sm">Удалить</button>'
                . '</form>'
                . '</div>'
                . '</div>';
        }

        if ($showPartsUi) {
            $panelOpen = $managePartsItemId === $id && $children === [];
            $html .= '<div class="curriculum-part-add">'
                . '<div class="curriculum-part-add__wrap" data-curriculum-part-add>'
                . '<button type="button" class="curriculum-part-toggle"'
                . ' data-curriculum-part-toggle'
                . ' aria-expanded="' . ($panelOpen ? 'true' : 'false') . '"'
                . ' title="' . ($panelOpen ? 'Скрыть форму' : 'Добавить раздел') . '">'
                . '<span class="curriculum-part-toggle__icon" data-curriculum-part-toggle-icon>'
                . ($panelOpen ? '−' : '+')
                . '</span>'
                . '<span class="curriculum-part-toggle__label">раздел</span>'
                . '</button>'
                . '<div class="curriculum-part-add__panel"'
                . ($panelOpen ? '' : ' hidden')
                . ' data-curriculum-part-panel>'
                . '<form method="post" class="form curriculum-part-add__form">'
                . csrf_field()
                . '<input type="hidden" name="curriculum_action" value="add_part">'
                . '<input type="hidden" name="parent_item_id" value="' . $id . '">'
                . '<div class="form__row form__row--4 curriculum-part-add__row">'
                . '<div class="form__group">'
                . '<label for="part_name_' . $id . '">Название раздела</label>'
                . '<input type="text" id="part_name_' . $id . '" name="subject_name" required'
                . ' placeholder="Например: Гимнастика"'
                . ' list="subject_catalog">'
                . '</div>'
                . '<div class="form__group">'
                . '<label for="part_semester_' . $id . '">Семестр</label>'
                . '<select id="part_semester_' . $id . '" name="semester">'
                . render_semester_options($listSemester)
                . '</select>'
                . '</div>'
                . '<div class="form__group">'
                . '<label for="part_teacher_' . $id . '">Преподаватель</label>'
                . '<select id="part_teacher_' . $id . '" name="teacher_id">' . $teacherOptions . '</select>'
                . '</div>'
                . '<div class="form__group">'
                . '<label for="part_attestation_' . $id . '">ПА</label>'
                . '<select id="part_attestation_' . $id . '" name="attestation_form">'
                . render_curriculum_attestation_form_options(null)
                . '</select>'
                . '</div>'
                . '<div class="form__group form__group--align-end">'
                . '<button type="submit" class="btn btn--primary btn--sm">Добавить</button>'
                . '</div>'
                . '</div>'
                . '</form>'
                . '</div>'
                . '</div>'
                . '</div>';
        }

        $html .= '</article>';
    }

    return $html . '</div>';
}

function render_curriculum_order_buttons(
    int $itemId,
    string $listSemester,
    int $index,
    int $total
): string {
    $html = '<span class="curriculum-order">';

    if ($index > 0) {
        $html .= '<form method="post" class="inline-form curriculum-order__form">'
            . csrf_field()
            . '<input type="hidden" name="curriculum_action" value="move_item">'
            . '<input type="hidden" name="item_id" value="' . $itemId . '">'
            . '<input type="hidden" name="direction" value="up">'
            . '<input type="hidden" name="list_semester" value="' . e($listSemester) . '">'
            . '<button type="submit" class="btn btn--ghost btn--sm" title="Выше" aria-label="Переместить выше">↑</button>'
            . '</form>';
    } else {
        $html .= '<button type="button" class="btn btn--ghost btn--sm" disabled aria-disabled="true" title="Выше">↑</button>';
    }

    if ($index < $total - 1) {
        $html .= '<form method="post" class="inline-form curriculum-order__form">'
            . csrf_field()
            . '<input type="hidden" name="curriculum_action" value="move_item">'
            . '<input type="hidden" name="item_id" value="' . $itemId . '">'
            . '<input type="hidden" name="direction" value="down">'
            . '<input type="hidden" name="list_semester" value="' . e($listSemester) . '">'
            . '<button type="submit" class="btn btn--ghost btn--sm" title="Ниже" aria-label="Переместить ниже">↓</button>'
            . '</form>';
    } else {
        $html .= '<button type="button" class="btn btn--ghost btn--sm" disabled aria-disabled="true" title="Ниже">↓</button>';
    }

    return $html . '</span>';
}

function render_semester_badge(string $semester): string
{
    if ($semester === '1') {
        $class = 'badge--semester-1';
    } elseif ($semester === '2') {
        $class = 'badge--semester-2';
    } elseif ($semester === 'both') {
        $class = 'badge--semester-both';
    } else {
        $class = 'badge--soon';
    }

    return '<span class="badge badge--role ' . $class . '">' . e(semester_label($semester)) . '</span>';
}

function curriculum_edit_url(int $groupId, string $academicYear, string $panel = 'admin'): string
{
    return $panel . '/curriculum_edit.php?group_id=' . $groupId . '&year=' . urlencode($academicYear);
}
