<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/curriculum.php';

function ensure_curriculum_subgroups_schema(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $pdo = $pdo ?? db();

    if (!$pdo->query("SHOW TABLES LIKE 'curriculum_items'")->fetch()) {
        return;
    }

    if (!$pdo->query("SHOW TABLES LIKE 'curriculum_subgroups'")->fetch()) {
        $pdo->exec(
            "CREATE TABLE curriculum_subgroups (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                curriculum_item_id INT UNSIGNED NOT NULL,
                name VARCHAR(120) NOT NULL,
                teacher_id INT UNSIGNED NULL DEFAULT NULL,
                sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY idx_curriculum_subgroups_item (curriculum_item_id),
                KEY idx_curriculum_subgroups_teacher (teacher_id),
                CONSTRAINT fk_curriculum_subgroups_item
                    FOREIGN KEY (curriculum_item_id) REFERENCES curriculum_items(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    if (!$pdo->query("SHOW TABLES LIKE 'curriculum_subgroup_students'")->fetch()) {
        $pdo->exec(
            "CREATE TABLE curriculum_subgroup_students (
                subgroup_id INT UNSIGNED NOT NULL,
                student_id INT UNSIGNED NOT NULL,
                PRIMARY KEY (subgroup_id, student_id),
                KEY idx_curriculum_subgroup_students_student (student_id),
                CONSTRAINT fk_curriculum_subgroup_students_subgroup
                    FOREIGN KEY (subgroup_id) REFERENCES curriculum_subgroups(id) ON DELETE CASCADE,
                CONSTRAINT fk_curriculum_subgroup_students_student
                    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
}

function curriculum_subgroups_enabled(): bool
{
    ensure_curriculum_subgroups_schema();

    return (bool) db()->query("SHOW TABLES LIKE 'curriculum_subgroups'")->fetch();
}

/** @return list<array<string,mixed>> */
function get_curriculum_subgroups(int $curriculumItemId): array
{
    if ($curriculumItemId <= 0 || !curriculum_subgroups_enabled()) {
        return [];
    }

    $stmt = db()->prepare(
        'SELECT sg.*, u.full_name AS teacher_name,
                (SELECT COUNT(*) FROM curriculum_subgroup_students css WHERE css.subgroup_id = sg.id) AS student_count
         FROM curriculum_subgroups sg
         LEFT JOIN users u ON u.id = sg.teacher_id
         WHERE sg.curriculum_item_id = ?
         ORDER BY sg.sort_order ASC, sg.id ASC'
    );
    $stmt->execute([$curriculumItemId]);

    return $stmt->fetchAll() ?: [];
}

function curriculum_item_has_subgroups(int $curriculumItemId): bool
{
    return get_curriculum_subgroups($curriculumItemId) !== [];
}

function get_curriculum_subgroup_by_id(int $subgroupId): ?array
{
    if ($subgroupId <= 0 || !curriculum_subgroups_enabled()) {
        return null;
    }
    $stmt = db()->prepare(
        'SELECT sg.*, u.full_name AS teacher_name
         FROM curriculum_subgroups sg
         LEFT JOIN users u ON u.id = sg.teacher_id
         WHERE sg.id = ?
         LIMIT 1'
    );
    $stmt->execute([$subgroupId]);
    $row = $stmt->fetch();

    return $row ?: null;
}

/** ID предмета, на котором задаются подгруппы (родитель, если это раздел). */
function curriculum_subgroup_root_item_id(array $item): int
{
    $parent = (int) ($item['parent_item_id'] ?? 0);
    if ($parent > 0) {
        return $parent;
    }

    return (int) ($item['curriculum_item_id'] ?? $item['id'] ?? 0);
}

/** Можно ли преподавателю выставлять оценки студенту по предмету с подгруппами. */
function curriculum_teacher_can_grade_student(int $curriculumItemId, int $teacherId, int $studentId): bool
{
    if ($curriculumItemId <= 0 || $teacherId <= 0 || $studentId <= 0) {
        return false;
    }
    $item = get_curriculum_item_by_id($curriculumItemId);
    if ($item === null) {
        return false;
    }
    $rootId = curriculum_subgroup_root_item_id($item);
    if (!curriculum_item_has_subgroups($rootId)) {
        return true;
    }
    $sg = get_teacher_curriculum_subgroup($rootId, $teacherId);
    if ($sg === null) {
        return false;
    }

    return in_array($studentId, get_curriculum_subgroup_student_ids((int) $sg['id']), true);
}

/** Подгруппа преподавателя на предмете (если есть). */
function get_teacher_curriculum_subgroup(int $curriculumItemId, int $teacherId): ?array
{
    if ($curriculumItemId <= 0 || $teacherId <= 0 || !curriculum_subgroups_enabled()) {
        return null;
    }
    $stmt = db()->prepare(
        'SELECT sg.*, u.full_name AS teacher_name
         FROM curriculum_subgroups sg
         LEFT JOIN users u ON u.id = sg.teacher_id
         WHERE sg.curriculum_item_id = ? AND sg.teacher_id = ?
         ORDER BY sg.sort_order ASC, sg.id ASC
         LIMIT 1'
    );
    $stmt->execute([$curriculumItemId, $teacherId]);
    $row = $stmt->fetch();

    return $row ?: null;
}

/** @return list<int> */
function get_curriculum_subgroup_student_ids(int $subgroupId): array
{
    if ($subgroupId <= 0 || !curriculum_subgroups_enabled()) {
        return [];
    }
    $stmt = db()->prepare(
        'SELECT student_id FROM curriculum_subgroup_students WHERE subgroup_id = ?'
    );
    $stmt->execute([$subgroupId]);
    $ids = [];
    foreach ($stmt->fetchAll() as $row) {
        $ids[] = (int) $row['student_id'];
    }

    return $ids;
}

/**
 * Студенты группы, отфильтрованные по подгруппе преподавателя.
 * Нет подгрупп у предмета → все студенты. Есть подгруппы, преподаватель не в них → [].
 *
 * @param list<array<string,mixed>> $students
 * @return list<array<string,mixed>>
 */
function filter_students_for_curriculum_teacher(
    array $students,
    int $curriculumItemId,
    int $teacherId,
    bool $isPrivileged = false
): array {
    if ($curriculumItemId <= 0 || $students === [] || !curriculum_subgroups_enabled()) {
        return $students;
    }
    $subgroups = get_curriculum_subgroups($curriculumItemId);
    if ($subgroups === []) {
        return $students;
    }
    if ($isPrivileged) {
        return $students;
    }
    $mine = get_teacher_curriculum_subgroup($curriculumItemId, $teacherId);
    if ($mine === null) {
        return [];
    }
    $allowed = array_fill_keys(get_curriculum_subgroup_student_ids((int) $mine['id']), true);
    $out = [];
    foreach ($students as $student) {
        $sid = (int) ($student['id'] ?? 0);
        if ($sid > 0 && isset($allowed[$sid])) {
            $out[] = $student;
        }
    }

    return $out;
}

/** Синхронизация teacher_id / teacher2_id родителя из подгрупп. */
function curriculum_sync_teachers_from_subgroups(int $curriculumItemId): void
{
    if ($curriculumItemId <= 0 || !curriculum_subgroups_enabled()) {
        return;
    }
    $subgroups = get_curriculum_subgroups($curriculumItemId);
    $teacherIds = [];
    foreach ($subgroups as $sg) {
        $tid = (int) ($sg['teacher_id'] ?? 0);
        if ($tid > 0 && !in_array($tid, $teacherIds, true)) {
            $teacherIds[] = $tid;
        }
    }
    $t1 = $teacherIds[0] ?? null;
    $t2 = $teacherIds[1] ?? null;

    db()->prepare('UPDATE curriculum_items SET teacher_id = ? WHERE id = ?')
        ->execute([$t1, $curriculumItemId]);
    if (curriculum_items_has_column('teacher2_id')) {
        db()->prepare('UPDATE curriculum_items SET teacher2_id = ? WHERE id = ?')
            ->execute([$t2, $curriculumItemId]);
    }
}

function add_curriculum_subgroup(
    int $curriculumItemId,
    string $name,
    ?int $teacherId = null
): array {
    ensure_curriculum_subgroups_schema();
    $item = get_curriculum_item_by_id($curriculumItemId);
    if ($item === null) {
        return ['success' => false, 'error' => 'Предмет не найден.'];
    }
    if ((int) ($item['parent_item_id'] ?? 0) > 0) {
        return ['success' => false, 'error' => 'Подгруппы задаются у предмета, не у раздела.'];
    }

    $name = trim($name);
    if ($name === '') {
        return ['success' => false, 'error' => 'Укажите название подгруппы.'];
    }
    if (mb_strlen($name) > 120) {
        return ['success' => false, 'error' => 'Название слишком длинное.'];
    }

    $teacherCheck = normalize_curriculum_teacher_id($teacherId);
    if (!$teacherCheck['success']) {
        return $teacherCheck;
    }
    $teacherId = $teacherCheck['teacher_id'];

    if ($teacherId !== null) {
        $dup = db()->prepare(
            'SELECT id FROM curriculum_subgroups
             WHERE curriculum_item_id = ? AND teacher_id = ?
             LIMIT 1'
        );
        $dup->execute([$curriculumItemId, $teacherId]);
        if ($dup->fetch()) {
            return ['success' => false, 'error' => 'Этот преподаватель уже назначен в другую подгруппу предмета.'];
        }
    }

    $max = db()->prepare(
        'SELECT COALESCE(MAX(sort_order), 0) + 1 FROM curriculum_subgroups WHERE curriculum_item_id = ?'
    );
    $max->execute([$curriculumItemId]);
    $sort = (int) $max->fetchColumn();

    db()->prepare(
        'INSERT INTO curriculum_subgroups (curriculum_item_id, name, teacher_id, sort_order)
         VALUES (?, ?, ?, ?)'
    )->execute([$curriculumItemId, $name, $teacherId, $sort]);

    $id = (int) db()->lastInsertId();
    curriculum_sync_teachers_from_subgroups($curriculumItemId);

    return ['success' => true, 'id' => $id];
}

function update_curriculum_subgroup(
    int $subgroupId,
    string $name,
    ?int $teacherId = null
): array {
    ensure_curriculum_subgroups_schema();
    $sg = get_curriculum_subgroup_by_id($subgroupId);
    if ($sg === null) {
        return ['success' => false, 'error' => 'Подгруппа не найдена.'];
    }

    $name = trim($name);
    if ($name === '') {
        return ['success' => false, 'error' => 'Укажите название подгруппы.'];
    }
    if (mb_strlen($name) > 120) {
        return ['success' => false, 'error' => 'Название слишком длинное.'];
    }

    $teacherCheck = normalize_curriculum_teacher_id($teacherId);
    if (!$teacherCheck['success']) {
        return $teacherCheck;
    }
    $teacherId = $teacherCheck['teacher_id'];
    $itemId = (int) $sg['curriculum_item_id'];

    if ($teacherId !== null) {
        $dup = db()->prepare(
            'SELECT id FROM curriculum_subgroups
             WHERE curriculum_item_id = ? AND teacher_id = ? AND id <> ?
             LIMIT 1'
        );
        $dup->execute([$itemId, $teacherId, $subgroupId]);
        if ($dup->fetch()) {
            return ['success' => false, 'error' => 'Этот преподаватель уже назначен в другую подгруппу предмета.'];
        }
    }

    db()->prepare(
        'UPDATE curriculum_subgroups SET name = ?, teacher_id = ? WHERE id = ?'
    )->execute([$name, $teacherId, $subgroupId]);

    curriculum_sync_teachers_from_subgroups($itemId);

    return ['success' => true];
}

function delete_curriculum_subgroup(int $subgroupId): array
{
    ensure_curriculum_subgroups_schema();
    $sg = get_curriculum_subgroup_by_id($subgroupId);
    if ($sg === null) {
        return ['success' => false, 'error' => 'Подгруппа не найдена.'];
    }
    $itemId = (int) $sg['curriculum_item_id'];
    db()->prepare('DELETE FROM curriculum_subgroups WHERE id = ?')->execute([$subgroupId]);
    curriculum_sync_teachers_from_subgroups($itemId);

    return ['success' => true];
}

/**
 * Карта student_id => subgroup_id по предмету.
 *
 * @return array<int, int>
 */
function get_curriculum_item_student_subgroup_map(int $curriculumItemId): array
{
    if ($curriculumItemId <= 0 || !curriculum_subgroups_enabled()) {
        return [];
    }
    $stmt = db()->prepare(
        'SELECT css.student_id, css.subgroup_id
         FROM curriculum_subgroup_students css
         INNER JOIN curriculum_subgroups sg ON sg.id = css.subgroup_id
         WHERE sg.curriculum_item_id = ?'
    );
    $stmt->execute([$curriculumItemId]);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int) $row['student_id']] = (int) $row['subgroup_id'];
    }

    return $map;
}

/**
 * Массовое назначение: student_id => subgroup_id (0 = снять).
 * Для куратора / УП / админа.
 *
 * @param array<int, int> $assignments
 */
function save_curriculum_item_subgroup_assignments(int $curriculumItemId, array $assignments): array
{
    ensure_curriculum_subgroups_schema();
    $item = get_curriculum_item_by_id($curriculumItemId);
    if ($item === null) {
        return ['success' => false, 'error' => 'Предмет не найден.'];
    }
    $groupId = (int) ($item['group_id'] ?? 0);
    if ($groupId <= 0) {
        return ['success' => false, 'error' => 'Группа не найдена.'];
    }

    require_once __DIR__ . '/students.php';
    if (!is_admin() && !can_manage_curriculum()) {
        if (!can_use_curator_panel() || !can_manage_group($groupId)) {
            return ['success' => false, 'error' => 'Нет прав на распределение состава.'];
        }
    }

    $subgroups = get_curriculum_subgroups($curriculumItemId);
    if ($subgroups === []) {
        return ['success' => false, 'error' => 'У предмета нет подгрупп.'];
    }
    $validSg = [];
    foreach ($subgroups as $sg) {
        $validSg[(int) $sg['id']] = true;
    }

    $allowedStudents = [];
    foreach (get_students_by_group($groupId) as $student) {
        $allowedStudents[(int) $student['id']] = true;
    }

    /** @var array<int, list<int>> $bySubgroup */
    $bySubgroup = [];
    foreach (array_keys($validSg) as $sgId) {
        $bySubgroup[$sgId] = [];
    }
    foreach ($assignments as $studentId => $subgroupId) {
        $studentId = (int) $studentId;
        $subgroupId = (int) $subgroupId;
        if ($studentId <= 0 || !isset($allowedStudents[$studentId])) {
            continue;
        }
        if ($subgroupId > 0 && isset($validSg[$subgroupId])) {
            $bySubgroup[$subgroupId][] = $studentId;
        }
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            'DELETE css FROM curriculum_subgroup_students css
             INNER JOIN curriculum_subgroups sg ON sg.id = css.subgroup_id
             WHERE sg.curriculum_item_id = ?'
        )->execute([$curriculumItemId]);

        $ins = $pdo->prepare(
            'INSERT INTO curriculum_subgroup_students (subgroup_id, student_id) VALUES (?, ?)'
        );
        $total = 0;
        foreach ($bySubgroup as $sgId => $ids) {
            foreach ($ids as $sid) {
                $ins->execute([$sgId, $sid]);
                $total++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return ['success' => true, 'count' => $total];
}

/**
 * Сохранить состав подгруппы. Студент может быть только в одной подгруппе предмета.
 *
 * @param list<int> $studentIds
 */
function save_curriculum_subgroup_students(int $subgroupId, array $studentIds): array
{
    ensure_curriculum_subgroups_schema();
    if (!can_edit_curriculum_subgroup_roster($subgroupId)) {
        return ['success' => false, 'error' => 'Нет прав на изменение состава подгруппы.'];
    }
    $sg = get_curriculum_subgroup_by_id($subgroupId);
    if ($sg === null) {
        return ['success' => false, 'error' => 'Подгруппа не найдена.'];
    }

    $item = get_curriculum_item_by_id((int) $sg['curriculum_item_id']);
    if ($item === null) {
        return ['success' => false, 'error' => 'Предмет не найден.'];
    }
    $groupId = (int) ($item['group_id'] ?? 0);
    if ($groupId <= 0) {
        return ['success' => false, 'error' => 'Группа предмета не найдена.'];
    }

    require_once __DIR__ . '/students.php';
    $allowed = [];
    foreach (get_students_by_group($groupId) as $student) {
        $allowed[(int) $student['id']] = true;
    }

    $clean = [];
    foreach ($studentIds as $sid) {
        $sid = (int) $sid;
        if ($sid > 0 && isset($allowed[$sid])) {
            $clean[$sid] = true;
        }
    }
    $cleanIds = array_keys($clean);
    $itemId = (int) $sg['curriculum_item_id'];

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($cleanIds !== []) {
            $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
            $params = array_merge([$itemId, $subgroupId], $cleanIds);
            $pdo->prepare(
                "DELETE css FROM curriculum_subgroup_students css
                 INNER JOIN curriculum_subgroups sg ON sg.id = css.subgroup_id
                 WHERE sg.curriculum_item_id = ?
                   AND css.subgroup_id <> ?
                   AND css.student_id IN ($placeholders)"
            )->execute($params);
        }

        $pdo->prepare('DELETE FROM curriculum_subgroup_students WHERE subgroup_id = ?')
            ->execute([$subgroupId]);

        $ins = $pdo->prepare(
            'INSERT INTO curriculum_subgroup_students (subgroup_id, student_id) VALUES (?, ?)'
        );
        foreach ($cleanIds as $sid) {
            $ins->execute([$subgroupId, $sid]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return ['success' => true, 'count' => count($cleanIds)];
}

/** Преподаватель назначен на предмет через teacher_id/teacher2_id или подгруппу. */
function curriculum_item_is_assigned_teacher_or_subgroup(?array $item, int $userId): bool
{
    if ($item === null || $userId <= 0) {
        return false;
    }
    if (curriculum_item_is_assigned_teacher($item, $userId)) {
        return true;
    }
    $itemId = (int) ($item['curriculum_item_id'] ?? $item['id'] ?? 0);

    return $itemId > 0 && get_teacher_curriculum_subgroup($itemId, $userId) !== null;
}

/**
 * ID предметов, где преподаватель ведёт подгруппу (за учебный год).
 *
 * @return list<int>
 */
function get_teacher_subgroup_curriculum_item_ids(int $teacherId, string $academicYear): array
{
    if ($teacherId <= 0 || !curriculum_subgroups_enabled()) {
        return [];
    }
    $stmt = db()->prepare(
        'SELECT DISTINCT sg.curriculum_item_id
         FROM curriculum_subgroups sg
         INNER JOIN curriculum_items ci ON ci.id = sg.curriculum_item_id
         INNER JOIN curriculum_plans cp ON cp.id = ci.curriculum_plan_id
         WHERE sg.teacher_id = ? AND cp.academic_year = ?'
    );
    $stmt->execute([$teacherId, $academicYear]);
    $ids = [];
    foreach ($stmt->fetchAll() as $row) {
        $ids[] = (int) $row['curriculum_item_id'];
    }

    return $ids;
}

/** Можно ли править состав этой подгруппы (куратор группы / её преподаватель / УП). */
function can_edit_curriculum_subgroup_roster(int $subgroupId): bool
{
    if (!is_logged_in() || $subgroupId <= 0) {
        return false;
    }
    if (is_admin() || can_manage_curriculum()) {
        return true;
    }
    $sg = get_curriculum_subgroup_by_id($subgroupId);
    if ($sg === null) {
        return false;
    }
    $item = get_curriculum_item_by_id((int) $sg['curriculum_item_id']);
    if ($item === null) {
        return false;
    }
    require_once __DIR__ . '/students.php';
    $groupId = (int) ($item['group_id'] ?? 0);
    $userId = (int) (current_user()['id'] ?? 0);
    if ($groupId > 0 && can_use_curator_panel() && can_manage_group($groupId)) {
        return true;
    }

    return $userId > 0
        && can_use_teacher_panel()
        && (int) ($sg['teacher_id'] ?? 0) === $userId;
}

/**
 * Предметы группы с подгруппами за учебный год.
 *
 * @return list<array<string,mixed>>
 */
function get_group_curriculum_items_with_subgroups(int $groupId, string $academicYear): array
{
    if ($groupId <= 0 || !curriculum_subgroups_enabled()) {
        return [];
    }
    $stmt = db()->prepare(
        'SELECT ci.id AS curriculum_item_id, ci.semester, sub.name AS subject_name,
                (SELECT COUNT(*) FROM curriculum_subgroups sg WHERE sg.curriculum_item_id = ci.id) AS subgroup_count
         FROM curriculum_items ci
         INNER JOIN subjects sub ON sub.id = ci.subject_id
         INNER JOIN curriculum_plans cp ON cp.id = ci.curriculum_plan_id
         WHERE cp.group_id = ? AND cp.academic_year = ?
           AND EXISTS (
               SELECT 1 FROM curriculum_subgroups sg WHERE sg.curriculum_item_id = ci.id
           )
         ORDER BY sub.name ASC, ci.semester ASC'
    );
    $stmt->execute([$groupId, $academicYear]);

    return $stmt->fetchAll() ?: [];
}

/**
 * Форма состава подгруппы (общая для куратора и преподавателя).
 *
 * @param array<string,mixed> $hiddenFields name => value
 */
function render_subgroup_roster_form(
    int $subgroupId,
    string $formAction = '',
    array $hiddenFields = []
): string {
    $sg = get_curriculum_subgroup_by_id($subgroupId);
    if ($sg === null) {
        return '';
    }
    $item = get_curriculum_item_by_id((int) $sg['curriculum_item_id']);
    if ($item === null) {
        return '';
    }
    require_once __DIR__ . '/students.php';
    $groupId = (int) ($item['group_id'] ?? 0);
    $groupStudents = get_students_by_group($groupId);
    $selected = array_fill_keys(get_curriculum_subgroup_student_ids($subgroupId), true);
    $otherAssigned = [];
    foreach (get_curriculum_subgroups((int) $sg['curriculum_item_id']) as $other) {
        if ((int) $other['id'] === $subgroupId) {
            continue;
        }
        foreach (get_curriculum_subgroup_student_ids((int) $other['id']) as $sid) {
            $otherAssigned[$sid] = (string) $other['name'];
        }
    }

    $html = '<form method="post" class="form" action="' . e($formAction) . '">'
        . csrf_field()
        . '<input type="hidden" name="action" value="save_subgroup_students">'
        . '<input type="hidden" name="subgroup_id" value="' . $subgroupId . '">';
    foreach ($hiddenFields as $name => $value) {
        $html .= '<input type="hidden" name="' . e((string) $name) . '" value="' . e((string) $value) . '">';
    }
    $html .= '<p class="text-muted">Отметьте студентов подгруппы «' . e((string) $sg['name']) . '». '
        . 'Если студент был в другой подгруппе этого предмета — он перейдёт сюда.</p>'
        . '<div class="curriculum-subgroup-roster">';
    foreach ($groupStudents as $student) {
        $sid = (int) $student['id'];
        $checked = isset($selected[$sid]) ? ' checked' : '';
        $note = isset($otherAssigned[$sid])
            ? ' <span class="text-muted">(сейчас: ' . e($otherAssigned[$sid]) . ')</span>'
            : '';
        $html .= '<label class="checkbox-label">'
            . '<input type="checkbox" name="student_ids[]" value="' . $sid . '"' . $checked . '>'
            . e(person_last_first_name((string) $student['full_name'])) . $note
            . '</label>';
    }
    $html .= '</div><div class="form__actions">'
        . '<button type="submit" class="btn btn--primary">Сохранить состав</button></div></form>';

    return $html;
}

/**
 * Панель структуры подгрупп предмета (УП: без состава студентов).
 */
function render_curriculum_subgroups_panel(
    int $curriculumItemId,
    int $groupId,
    string $academicYear,
    array $teachers,
    int $openRosterSubgroupId = 0
): string {
    unset($openRosterSubgroupId);
    $item = get_curriculum_item_by_id($curriculumItemId);
    if ($item === null) {
        return '';
    }
    $subgroups = get_curriculum_subgroups($curriculumItemId);
    $unassigned = get_curriculum_item_unassigned_students($curriculumItemId);
    $year = e(urlencode($academicYear));
    $back = 'curriculum_edit.php?group_id=' . $groupId . '&year=' . $year . '&tab=subjects';

    $html = '<section class="panel curriculum-subgroups-panel" id="curriculum-subgroups">'
        . '<div class="panel__header panel__header--compact">'
        . '<div><h2>Подгруппы: ' . e((string) $item['subject_name']) . '</h2>'
        . '<p class="text-muted">Здесь задаются названия и преподаватели. '
        . 'Состав студентов заполняет куратор группы или преподаватель подгруппы.</p></div>'
        . '<a href="' . $back . '" class="btn btn--ghost btn--sm">Свернуть</a>'
        . '</div>';

    if ($unassigned !== [] && $subgroups !== []) {
        $html .= '<p class="alert alert--error">Не назначены в подгруппу: '
            . count($unassigned) . ' студ. Состав — у куратора или преподавателя.</p>';
    } elseif ($subgroups !== []) {
        $html .= '<p class="text-muted">Состав: панель куратора → «Подгруппы» '
            . 'или «Состав подгруппы» у преподавателя в журнале.</p>';
    }

    foreach ($subgroups as $sg) {
        $sgId = (int) $sg['id'];
        $html .= '<div class="curriculum-item">'
            . '<div class="curriculum-item__title">'
            . e((string) $sg['name'])
            . ' <span class="badge badge--role">студ.: ' . (int) ($sg['student_count'] ?? 0) . '</span>'
            . '</div>'
            . '<div class="curriculum-item__teacher">'
            . e(trim((string) ($sg['teacher_name'] ?? '')) !== '' ? (string) $sg['teacher_name'] : '—')
            . '</div>'
            . '<div class="curriculum-item__actions">'
            . '<form method="post" class="inline-form" onsubmit="return confirm(\'Удалить подгруппу?\');">'
            . csrf_field()
            . '<input type="hidden" name="curriculum_action" value="delete_subgroup">'
            . '<input type="hidden" name="subgroup_id" value="' . $sgId . '">'
            . '<button type="submit" class="btn btn--danger btn--sm">Удалить</button>'
            . '</form>'
            . '</div>';

        $html .= '<form method="post" class="form curriculum-subgroup-edit">'
            . csrf_field()
            . '<input type="hidden" name="curriculum_action" value="update_subgroup">'
            . '<input type="hidden" name="subgroup_id" value="' . $sgId . '">'
            . '<div class="form__row">'
            . '<div class="form__group"><label>Название</label>'
            . '<input type="text" name="subgroup_name" value="' . e((string) $sg['name']) . '" required maxlength="120">'
            . '</div>'
            . '<div class="form__group"><label>Преподаватель</label><select name="teacher_id">'
            . '<option value="">— Нет —</option>';
        foreach ($teachers as $teacher) {
            $tid = (int) $teacher['id'];
            if (!(int) $teacher['is_active'] && $tid !== (int) ($sg['teacher_id'] ?? 0)) {
                continue;
            }
            $html .= '<option value="' . $tid . '"'
                . ($tid === (int) ($sg['teacher_id'] ?? 0) ? ' selected' : '') . '>'
                . e((string) $teacher['full_name']) . '</option>';
        }
        $html .= '</select></div>'
            . '<div class="form__group"><label>&nbsp;</label>'
            . '<button type="submit" class="btn btn--primary btn--sm">Сохранить</button></div>'
            . '</div></form></div>';
    }

    $html .= '<form method="post" class="form">'
        . csrf_field()
        . '<input type="hidden" name="curriculum_action" value="add_subgroup">'
        . '<input type="hidden" name="item_id" value="' . $curriculumItemId . '">'
        . '<h3>Добавить подгруппу</h3>'
        . '<div class="form__row">'
        . '<div class="form__group"><label for="new_subgroup_name">Название</label>'
        . '<input id="new_subgroup_name" type="text" name="subgroup_name" required maxlength="120" '
        . 'placeholder="Например, Английский"></div>'
        . '<div class="form__group"><label for="new_subgroup_teacher">Преподаватель</label>'
        . '<select id="new_subgroup_teacher" name="teacher_id"><option value="">— Нет —</option>';
    foreach ($teachers as $teacher) {
        if (!(int) $teacher['is_active']) {
            continue;
        }
        $html .= '<option value="' . (int) $teacher['id'] . '">'
            . e((string) $teacher['full_name']) . '</option>';
    }
    $html .= '</select></div>'
        . '<div class="form__group"><label>&nbsp;</label>'
        . '<button type="submit" class="btn btn--primary">Добавить</button></div>'
        . '</div></form></section>';

    return $html;
}

/**
 * Неназначенные студенты группы по предмету с подгруппами.
 *
 * @return list<array<string,mixed>>
 */
function get_curriculum_item_unassigned_students(int $curriculumItemId): array
{
    $item = get_curriculum_item_by_id($curriculumItemId);
    if ($item === null) {
        return [];
    }
    $groupId = (int) ($item['group_id'] ?? 0);
    if ($groupId <= 0 || !curriculum_item_has_subgroups($curriculumItemId)) {
        return [];
    }
    require_once __DIR__ . '/students.php';
    $assigned = [];
    foreach (get_curriculum_subgroups($curriculumItemId) as $sg) {
        foreach (get_curriculum_subgroup_student_ids((int) $sg['id']) as $sid) {
            $assigned[$sid] = true;
        }
    }
    $out = [];
    foreach (get_students_by_group($groupId) as $student) {
        $sid = (int) $student['id'];
        if (!isset($assigned[$sid])) {
            $out[] = $student;
        }
    }

    return $out;
}
