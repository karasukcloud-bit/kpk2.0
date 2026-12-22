<?php

declare(strict_types=1);

/**
 * Перенос сессии на семестр.
 */

function ensure_student_session_transfers_schema(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo = $pdo ?? db();
    if ($pdo->query("SHOW TABLES LIKE 'student_session_transfers'")->fetch()) {
        return;
    }

    $pdo->exec("
        CREATE TABLE student_session_transfers (
            id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            student_id      INT UNSIGNED NOT NULL,
            academic_year   VARCHAR(9) NOT NULL,
            semester        ENUM('1', '2') NOT NULL,
            created_by      INT UNSIGNED NULL,
            created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_session_transfer_student_period (student_id, academic_year, semester),
            KEY idx_session_transfer_period (academic_year, semester),
            CONSTRAINT fk_session_transfer_student
                FOREIGN KEY (student_id) REFERENCES students(id)
                ON DELETE CASCADE,
            CONSTRAINT fk_session_transfer_created_by
                FOREIGN KEY (created_by) REFERENCES users(id)
                ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function can_manage_session_transfer(): bool
{
    return can_use_deputy_panel();
}

function normalize_session_transfer_semester(string $semester): string
{
    return $semester === '2' ? '2' : '1';
}

/**
 * @return array<int, true> student_id => true
 */
function get_group_session_transfer_ids(
    int $groupId,
    string $academicYear,
    string $semester
): array {
    ensure_student_session_transfers_schema();
    $semester = normalize_session_transfer_semester($semester);

    $stmt = db()->prepare(
        'SELECT t.student_id
         FROM student_session_transfers t
         INNER JOIN students s ON s.id = t.student_id
         WHERE s.group_id = ?
           AND s.removed_at IS NULL
           AND t.academic_year = ?
           AND t.semester = ?'
    );
    $stmt->execute([$groupId, $academicYear, $semester]);

    $map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $map[(int) $id] = true;
    }

    return $map;
}

function student_has_session_transfer(
    int $studentId,
    string $academicYear,
    string $semester
): bool {
    ensure_student_session_transfers_schema();
    $semester = normalize_session_transfer_semester($semester);

    $stmt = db()->prepare(
        'SELECT 1 FROM student_session_transfers
         WHERE student_id = ? AND academic_year = ? AND semester = ?
         LIMIT 1'
    );
    $stmt->execute([$studentId, $academicYear, $semester]);

    return (bool) $stmt->fetchColumn();
}

/**
 * @return array{success:bool, error?:string, enabled?:bool}
 */
function set_student_session_transfer(
    int $studentId,
    string $academicYear,
    string $semester,
    bool $enabled
): array {
    if (!can_manage_session_transfer()) {
        return ['success' => false, 'error' => 'Недостаточно прав.'];
    }

    $student = get_student_by_id($studentId);
    if ($student === null || is_student_removed($student)) {
        return ['success' => false, 'error' => 'Студент не найден.'];
    }

    $academicYear = trim($academicYear);
    if ($academicYear === '' || !preg_match('/^\d{4}-\d{4}$/', $academicYear)) {
        return ['success' => false, 'error' => 'Некорректный учебный год.'];
    }

    $semester = normalize_session_transfer_semester($semester);
    ensure_student_session_transfers_schema();

    $wasEnabled = student_has_session_transfer($studentId, $academicYear, $semester);
    if ($enabled === $wasEnabled) {
        return ['success' => true, 'enabled' => $enabled];
    }

    $user = current_user();
    $userId = $user ? (int) $user['id'] : null;

    if ($enabled) {
        $stmt = db()->prepare(
            'INSERT INTO student_session_transfers
             (student_id, academic_year, semester, created_by)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$studentId, $academicYear, $semester, $userId]);
    } else {
        $stmt = db()->prepare(
            'DELETE FROM student_session_transfers
             WHERE student_id = ? AND academic_year = ? AND semester = ?'
        );
        $stmt->execute([$studentId, $academicYear, $semester]);
    }

    require_once __DIR__ . '/activity_log.php';
    log_activity(
        $enabled ? 'student.session_transfer_enable' : 'student.session_transfer_disable',
        'student',
        $studentId,
        (int) ($student['group_id'] ?? 0) ?: null,
        [
            'module' => 'Ведомость',
            'student_name' => person_last_first_name((string) ($student['full_name'] ?? '')),
            'academic_year' => $academicYear,
            'period_label' => $semester === '2' ? '2 семестр' : '1 семестр',
            'extra' => $enabled ? 'Включён перенос сессии' : 'Снят перенос сессии',
        ]
    );

    return ['success' => true, 'enabled' => $enabled];
}

/**
 * Список студентов с переносом сессии за период.
 *
 * @return list<array<string,mixed>>
 */
function list_session_transfer_students(
    string $academicYear,
    string $semester,
    int $groupId = 0,
    string $search = ''
): array {
    ensure_student_session_transfers_schema();
    $semester = normalize_session_transfer_semester($semester);
    $search = trim($search);

    $sql = 'SELECT t.id AS transfer_id,
                   t.student_id,
                   t.academic_year,
                   t.semester,
                   t.created_at,
                   t.created_by,
                   s.full_name,
                   s.group_id,
                   g.number AS group_number,
                   sp.name AS specialty_name,
                   u.full_name AS created_by_name
            FROM student_session_transfers t
            INNER JOIN students s ON s.id = t.student_id AND s.removed_at IS NULL
            INNER JOIN study_groups g ON g.id = s.group_id
            INNER JOIN specialties sp ON sp.id = g.specialty_id
            LEFT JOIN users u ON u.id = t.created_by
            WHERE t.academic_year = ?
              AND t.semester = ?';
    $params = [$academicYear, $semester];

    if ($groupId > 0) {
        $sql .= ' AND s.group_id = ?';
        $params[] = $groupId;
    }
    if ($search !== '') {
        $sql .= ' AND s.full_name LIKE ?';
        $params[] = '%' . $search . '%';
    }

    $sql .= ' ORDER BY g.number ASC, s.full_name ASC';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    if ($rows === []) {
        return [];
    }

    require_once __DIR__ . '/gradebook.php';

    $byGroup = [];
    foreach ($rows as $row) {
        $gid = (int) $row['group_id'];
        $byGroup[$gid][] = (int) $row['student_id'];
    }

    $gradeStats = [];
    foreach ($byGroup as $gid => $studentIds) {
        $subjects = get_group_curriculum_subjects($gid, $academicYear, $semester);
        $subjectCount = count($subjects);
        $grades = $subjectCount > 0
            ? get_gradebook_grades_by_source(
                $gid,
                $academicYear,
                $semester,
                is_manual_brs_gradebook_active() ? 'manual_brs' : 'journal'
            )
            : [];

        foreach ($studentIds as $studentId) {
            $filled = 0;
            if ($subjectCount > 0) {
                foreach ($subjects as $subject) {
                    $itemId = (int) ($subject['curriculum_item_id'] ?? 0);
                    if ($itemId > 0 && isset($grades[$studentId][$itemId])) {
                        $filled++;
                    }
                }
            }
            $gradeStats[$studentId] = [
                'grades_filled' => $filled,
                'subjects_total' => $subjectCount,
            ];
        }
    }

    foreach ($rows as &$row) {
        $studentId = (int) $row['student_id'];
        $stats = $gradeStats[$studentId] ?? ['grades_filled' => 0, 'subjects_total' => 0];
        $row['grades_filled'] = $stats['grades_filled'];
        $row['subjects_total'] = $stats['subjects_total'];
        $row['display_name'] = person_last_first_name((string) ($row['full_name'] ?? ''));
    }
    unset($row);

    return $rows;
}
