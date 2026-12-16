<?php

declare(strict_types=1);

$curriculumPanel = $curriculumPanel ?? 'admin';

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../curriculum.php';
require_once __DIR__ . '/../curriculum_modules.php';
require_once __DIR__ . '/../curriculum_composites.php';
require_once __DIR__ . '/../curriculum_subgroups.php';
require_once __DIR__ . '/../students.php';
require_once __DIR__ . '/../teachers.php';
require_once __DIR__ . '/../ktp.php';

ensure_curriculum_subgroups_schema();

require_curriculum_manager();

$groupId = isset($_POST['group_id'])
    ? (int) $_POST['group_id']
    : (isset($_GET['group_id']) ? (int) $_GET['group_id'] : 0);
$academicYear = normalize_academic_year($_POST['year'] ?? $_GET['year'] ?? '')
    ?? get_default_academic_year();
$activeTab = ($_POST['tab'] ?? $_GET['tab'] ?? 'subjects') === 'modules' ? 'modules' : 'subjects';
$group = get_group_by_id($groupId);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if ($group === null) {
    flash_set('error', 'Группа не найдена.');
    header('Location: curriculum.php?year=' . urlencode($academicYear));
    exit;
}

$planResult = get_or_create_curriculum_plan($groupId, $academicYear);
if (!$planResult['success']) {
    flash_set('error', $planResult['error']);
    header('Location: curriculum.php?year=' . urlencode($academicYear));
    exit;
}

$planId = $planResult['plan_id'];
$plan = get_curriculum_plan_by_id($planId);
$error = null;
$openEditModal = false;
$openModuleModal = false;
$openMdkModal = false;
$openPartEditModal = false;
$managePartsItemId = isset($_GET['manage_parts']) ? (int) $_GET['manage_parts'] : 0;
$manageSubgroupsItemId = isset($_GET['manage_subgroups']) ? (int) $_GET['manage_subgroups'] : 0;
$openModuleId = isset($_GET['open_module']) ? (int) $_GET['open_module'] : 0;
$addedItemId = isset($_GET['added_item']) ? (int) $_GET['added_item'] : 0;
$editFormData = [
    'item_id' => 0,
    'subject_name' => '',
    'semester' => '1',
    'teacher_id' => 0,
    'teacher2_id' => 0,
    'has_parts' => false,
    'grading_mode' => 'grade',
    'attestation_form' => null,
];
$partFormData = [
    'item_id' => 0,
    'parent_item_id' => 0,
    'subject_name' => '',
    'teacher_id' => 0,
    'teacher2_id' => 0,
    'semester' => '1',
    'attestation_form' => null,
];
$moduleFormData = [
    'module_id' => 0,
    'module_number' => 1,
    'module_title' => '',
];
$mdkFormData = [
    'item_id' => 0,
    'module_id' => 0,
    'component_index' => 1,
    'component_title' => '',
    'start_abs_semester' => 1,
    'end_abs_semester' => 1,
    'teacher_id' => 0,
    'teacher2_id' => 0,
    'code' => '',
    'has_parts' => false,
    'attestation_form' => null,
];
$openPracticeModal = false;
$practiceFormData = [
    'item_id' => 0,
    'module_id' => 0,
    'component_title' => '',
    'start_abs_semester' => 1,
    'end_abs_semester' => 1,
    'teacher_id' => 0,
    'code' => '',
    'practice_kind' => 'up',
];

$redirectBase = 'curriculum_edit.php?group_id=' . $groupId
    . '&year=' . urlencode($academicYear);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Поле curriculum_action, не action: иначе в браузере form.action = input и POST может уйти на 404.
    $postedAction = (string) ($_POST['curriculum_action'] ?? $_POST['action'] ?? '');
    if ($postedAction === 'add_item') {
        $editFormData = [
            'item_id' => 0,
            'subject_name' => (string) ($_POST['subject_name'] ?? ''),
            'semester' => (string) ($_POST['semester'] ?? '1'),
            'teacher_id' => (int) ($_POST['teacher_id'] ?? 0),
            'teacher2_id' => (int) ($_POST['teacher2_id'] ?? 0),
            'has_parts' => !empty($_POST['has_parts']),
            'grading_mode' => !empty($_POST['grading_mode_pass']) ? 'pass' : 'grade',
            'attestation_form' => normalize_curriculum_attestation_form($_POST['attestation_form'] ?? null),
        ];
    }

    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Ошибка безопасности. Обновите страницу и попробуйте снова.';
        if ($postedAction === 'add_item' || $postedAction === 'update_item') {
            $activeTab = 'subjects';
        }
        if (in_array($postedAction, ['add_mdk', 'add_practice', 'add_module', 'update_module', 'delete_module', 'update_mdk', 'update_practice', 'delete_module_component', 'set_program_semesters'], true)) {
            $activeTab = 'modules';
            $postedModuleId = (int) ($_POST['module_id'] ?? 0);
            if ($postedModuleId > 0) {
                $openModuleId = $postedModuleId;
            }
        }
    } else {
        $action = $postedAction;
        $tabAfter = 'subjects';
        $redirectManageParts = 0;

        if ($action === 'add_item') {
            $addSem = (string) ($_POST['semester'] ?? '');
            $result = add_curriculum_item(
                $planId,
                $_POST['subject_name'] ?? '',
                $addSem,
                (int) ($_POST['teacher_id'] ?? 0) ?: null,
                !empty($_POST['grading_mode_pass']) ? 'pass' : 'grade',
                $_POST['attestation_form'] ?? null,
                $addSem === 'both'
                    ? (!empty($_POST['grading_mode_pass_2']) ? 'pass' : 'grade')
                    : null,
                $addSem === 'both' ? ($_POST['attestation_form_2'] ?? null) : null
            );
            if ($result['success'] && !empty($result['id'])) {
                curriculum_set_teacher2(
                    (int) $result['id'],
                    (int) ($_POST['teacher2_id'] ?? 0) ?: null
                );
            }
            if ($result['success'] && !empty($_POST['has_parts'])) {
                $redirectManageParts = (int) ($result['id'] ?? 0);
            }
        } elseif ($action === 'update_item') {
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $updSem = (string) ($_POST['semester'] ?? '');
            $result = update_curriculum_item(
                $itemId,
                $_POST['subject_name'] ?? '',
                $updSem,
                (int) ($_POST['teacher_id'] ?? 0) ?: null,
                !empty($_POST['grading_mode_pass']) ? 'pass' : 'grade',
                $_POST['attestation_form'] ?? null,
                (int) ($_POST['teacher2_id'] ?? 0) ?: null,
                $updSem === 'both'
                    ? (!empty($_POST['grading_mode_pass_2']) ? 'pass' : 'grade')
                    : null,
                $updSem === 'both' ? ($_POST['attestation_form_2'] ?? null) : null
            );
            if ($result['success'] && !empty($_POST['has_parts'])) {
                $redirectManageParts = $itemId;
            }
        } elseif ($action === 'delete_item') {
            $result = delete_curriculum_item((int) ($_POST['item_id'] ?? 0));
        } elseif ($action === 'move_item') {
            $result = move_curriculum_item(
                $planId,
                (int) ($_POST['item_id'] ?? 0),
                (string) ($_POST['direction'] ?? ''),
                (string) ($_POST['list_semester'] ?? ''),
                get_group_course($group)
            );
        } elseif ($action === 'add_module') {
            $tabAfter = 'modules';
            $result = create_curriculum_module(
                $groupId,
                (int) ($_POST['module_number'] ?? 0),
                (string) ($_POST['module_title'] ?? ''),
                (int) ($_POST['program_semesters'] ?? 0) ?: null,
                $planId
            );
        } elseif ($action === 'update_module') {
            $tabAfter = 'modules';
            $result = update_curriculum_module(
                (int) ($_POST['module_id'] ?? 0),
                (string) ($_POST['module_title'] ?? ''),
                (int) ($_POST['module_number'] ?? 0) ?: null
            );
            if (!$result['success']) {
                $openModuleModal = true;
                $moduleFormData = [
                    'module_id' => (int) ($_POST['module_id'] ?? 0),
                    'module_number' => (int) ($_POST['module_number'] ?? 0),
                    'module_title' => (string) ($_POST['module_title'] ?? ''),
                ];
            }
        } elseif ($action === 'delete_module') {
            $tabAfter = 'modules';
            $result = delete_curriculum_module((int) ($_POST['module_id'] ?? 0));
        } elseif ($action === 'add_mdk' || $action === 'add_practice') {
            $tabAfter = 'modules';
            $itemType = $action === 'add_mdk' ? 'mdk' : 'practice';
            $postedModuleId = (int) ($_POST['module_id'] ?? 0);
            $result = add_curriculum_module_component(
                $planId,
                $postedModuleId,
                $itemType,
                (string) ($_POST['component_title'] ?? ''),
                (int) ($_POST['start_abs_semester'] ?? 0),
                (int) ($_POST['end_abs_semester'] ?? 0),
                (int) ($_POST['teacher_id'] ?? 0) ?: null,
                $itemType === 'practice' ? (string) ($_POST['practice_kind'] ?? '') : null
            );
            if ($postedModuleId > 0) {
                $openModuleId = $postedModuleId;
            }
            if ($result['success'] && !empty($result['item_id'])) {
                $addedItemId = (int) $result['item_id'];
            }
            if (!$result['success']) {
                if ($action === 'add_mdk') {
                    $openMdkModal = true;
                    $mdkFormData = [
                        'item_id' => 0,
                        'module_id' => $postedModuleId,
                        'component_index' => 1,
                        'component_title' => (string) ($_POST['component_title'] ?? ''),
                        'start_abs_semester' => (int) ($_POST['start_abs_semester'] ?? 1),
                        'end_abs_semester' => (int) ($_POST['end_abs_semester'] ?? 1),
                        'teacher_id' => (int) ($_POST['teacher_id'] ?? 0),
                        'code' => '',
                        'has_parts' => false,
                    ];
                } else {
                    $openPracticeModal = true;
                    $practiceFormData = [
                        'item_id' => 0,
                        'module_id' => $postedModuleId,
                        'component_title' => (string) ($_POST['component_title'] ?? ''),
                        'start_abs_semester' => (int) ($_POST['start_abs_semester'] ?? 1),
                        'end_abs_semester' => (int) ($_POST['end_abs_semester'] ?? 1),
                        'teacher_id' => (int) ($_POST['teacher_id'] ?? 0),
                        'code' => '',
                        'practice_kind' => (string) ($_POST['practice_kind'] ?? 'up'),
                    ];
                }
            }
        } elseif ($action === 'update_mdk') {
            $tabAfter = (($_POST['redirect_tab'] ?? '') === 'subjects') ? 'subjects' : 'modules';
            $mdkItemId = (int) ($_POST['item_id'] ?? 0);
            $result = update_curriculum_mdk(
                $mdkItemId,
                (string) ($_POST['component_title'] ?? ''),
                (int) ($_POST['start_abs_semester'] ?? 0),
                (int) ($_POST['end_abs_semester'] ?? 0),
                (int) ($_POST['teacher_id'] ?? 0) ?: null,
                $_POST['attestation_form'] ?? null
            );
            if ($result['success']) {
                curriculum_set_teacher2(
                    $mdkItemId,
                    (int) ($_POST['teacher2_id'] ?? 0) ?: null
                );
            }
            if ($result['success'] && !empty($_POST['has_parts'])) {
                $redirectManageParts = $mdkItemId;
                $tabAfter = 'subjects';
            }
            if (!$result['success']) {
                $openMdkModal = true;
                $mdkFormData = [
                    'item_id' => $mdkItemId,
                    'module_id' => (int) ($_POST['module_id'] ?? 0),
                    'component_index' => (int) ($_POST['component_index'] ?? 1),
                    'component_title' => (string) ($_POST['component_title'] ?? ''),
                    'start_abs_semester' => (int) ($_POST['start_abs_semester'] ?? 1),
                    'end_abs_semester' => (int) ($_POST['end_abs_semester'] ?? 1),
                    'teacher_id' => (int) ($_POST['teacher_id'] ?? 0),
                    'teacher2_id' => (int) ($_POST['teacher2_id'] ?? 0),
                    'code' => (string) ($_POST['mdk_code'] ?? ''),
                    'has_parts' => !empty($_POST['has_parts']),
                    'attestation_form' => normalize_curriculum_attestation_form($_POST['attestation_form'] ?? null),
                ];
            }
        } elseif ($action === 'update_practice') {
            $tabAfter = 'modules';
            $result = update_curriculum_practice(
                (int) ($_POST['item_id'] ?? 0),
                (string) ($_POST['component_title'] ?? ''),
                (int) ($_POST['start_abs_semester'] ?? 0),
                (int) ($_POST['end_abs_semester'] ?? 0),
                (int) ($_POST['teacher_id'] ?? 0) ?: null
            );
            if (!$result['success']) {
                $openPracticeModal = true;
                $practiceFormData = [
                    'item_id' => (int) ($_POST['item_id'] ?? 0),
                    'module_id' => (int) ($_POST['module_id'] ?? 0),
                    'component_title' => (string) ($_POST['component_title'] ?? ''),
                    'start_abs_semester' => (int) ($_POST['start_abs_semester'] ?? 1),
                    'end_abs_semester' => (int) ($_POST['end_abs_semester'] ?? 1),
                    'teacher_id' => (int) ($_POST['teacher_id'] ?? 0),
                    'code' => (string) ($_POST['practice_code'] ?? ''),
                    'practice_kind' => (string) ($_POST['practice_kind'] ?? 'up'),
                ];
            }
        } elseif ($action === 'delete_module_component') {
            $tabAfter = (($_POST['redirect_tab'] ?? '') === 'subjects') ? 'subjects' : 'modules';
            $result = delete_curriculum_module_component((int) ($_POST['item_id'] ?? 0));
        } elseif ($action === 'add_part') {
            $parentPartId = (int) ($_POST['parent_item_id'] ?? 0);
            $result = add_curriculum_item_part(
                $parentPartId,
                $_POST['subject_name'] ?? '',
                (int) ($_POST['teacher_id'] ?? 0) ?: null,
                (string) ($_POST['semester'] ?? '1'),
                $_POST['attestation_form'] ?? null
            );
            if ($result['success']) {
                $redirectManageParts = $parentPartId;
            }
        } elseif ($action === 'update_part') {
            $parentPartId = (int) ($_POST['parent_item_id'] ?? 0);
            $partItemId = (int) ($_POST['item_id'] ?? 0);
            $result = update_curriculum_item_part(
                $partItemId,
                $_POST['subject_name'] ?? '',
                (int) ($_POST['teacher_id'] ?? 0) ?: null,
                (string) ($_POST['semester'] ?? ''),
                $_POST['attestation_form'] ?? null
            );
            if ($result['success']) {
                curriculum_set_teacher2(
                    $partItemId,
                    (int) ($_POST['teacher2_id'] ?? 0) ?: null
                );
                $redirectManageParts = $parentPartId;
            } else {
                $openPartEditModal = true;
                $partFormData = [
                    'item_id' => (int) ($_POST['item_id'] ?? 0),
                    'parent_item_id' => $parentPartId,
                    'subject_name' => (string) ($_POST['subject_name'] ?? ''),
                    'teacher_id' => (int) ($_POST['teacher_id'] ?? 0),
                    'teacher2_id' => (int) ($_POST['teacher2_id'] ?? 0),
                    'semester' => (string) ($_POST['semester'] ?? '1'),
                    'attestation_form' => normalize_curriculum_attestation_form($_POST['attestation_form'] ?? null),
                ];
            }
        } elseif ($action === 'delete_part') {
            $parentPartId = (int) ($_POST['parent_item_id'] ?? 0);
            $result = delete_curriculum_item_part(
                (int) ($_POST['item_id'] ?? 0),
                (string) ($_POST['list_semester'] ?? '')
            );
            if ($result['success'] && $parentPartId > 0) {
                $redirectManageParts = $parentPartId;
            }
        } elseif ($action === 'set_program_semesters') {
            $tabAfter = 'modules';
            $result = set_group_program_semesters($groupId, (int) ($_POST['program_semesters'] ?? 0));
        } elseif ($action === 'add_subgroup') {
            $sgItemId = (int) ($_POST['item_id'] ?? 0);
            $result = add_curriculum_subgroup(
                $sgItemId,
                (string) ($_POST['subgroup_name'] ?? ''),
                (int) ($_POST['teacher_id'] ?? 0) ?: null
            );
            if ($result['success']) {
                $manageSubgroupsItemId = $sgItemId;
            }
        } elseif ($action === 'update_subgroup') {
            $sgId = (int) ($_POST['subgroup_id'] ?? 0);
            $existingSg = get_curriculum_subgroup_by_id($sgId);
            $result = update_curriculum_subgroup(
                $sgId,
                (string) ($_POST['subgroup_name'] ?? ''),
                (int) ($_POST['teacher_id'] ?? 0) ?: null
            );
            if ($result['success'] && $existingSg !== null) {
                $manageSubgroupsItemId = (int) $existingSg['curriculum_item_id'];
            }
        } elseif ($action === 'delete_subgroup') {
            $sgId = (int) ($_POST['subgroup_id'] ?? 0);
            $existingSg = get_curriculum_subgroup_by_id($sgId);
            $result = delete_curriculum_subgroup($sgId);
            if ($result['success'] && $existingSg !== null) {
                $manageSubgroupsItemId = (int) $existingSg['curriculum_item_id'];
            }
        } else {
            $result = ['success' => false, 'error' => 'Неизвестное действие.'];
        }

        if ($result['success']) {
            $messages = [
                'add_item' => 'Предмет добавлен в учебный план.',
                'add_part' => 'Раздел добавлен.',
                'update_part' => 'Раздел обновлён.',
                'delete_part' => !empty($result['kept_semester'])
                    ? ('Раздел убран из этого семестра, остался в '
                        . semester_label((string) $result['kept_semester']) . '.')
                    : 'Раздел удалён.',
                'update_item' => 'Предмет обновлён.',
                'delete_item' => 'Предмет удалён из учебного плана.',
                'move_item' => 'Порядок предметов обновлён.',
                'add_module' => 'Профессиональный модуль добавлен.',
                'update_module' => 'Модуль обновлён.',
                'delete_module' => 'Модуль удалён.',
                'add_mdk' => 'МДК добавлен в модуль.',
                'add_practice' => 'Практика добавлена в модуль.',
                'update_mdk' => 'МДК обновлён.',
                'update_practice' => 'Практика обновлена.',
                'delete_module_component' => 'Элемент модуля удалён.',
                'set_program_semesters' => 'Срок обучения группы обновлён.',
                'add_subgroup' => 'Подгруппа добавлена.',
                'update_subgroup' => 'Подгруппа обновлена.',
                'delete_subgroup' => 'Подгруппа удалена.',
            ];
            $successMessage = $messages[$action] ?? 'Изменения сохранены.';
            if ($action === 'add_mdk') {
                $addedTitle = trim((string) ($_POST['component_title'] ?? ''));
                if ($addedTitle !== '') {
                    $successMessage = 'МДК «' . $addedTitle . '» добавлен. Откройте модуль ниже — запись в списке МДК.';
                }
            }
            flash_set('success', $successMessage);
            $location = $redirectBase . '&tab=' . $tabAfter;
            if ($redirectManageParts > 0 && $tabAfter === 'subjects') {
                $location .= '&manage_parts=' . $redirectManageParts;
            }
            if ($manageSubgroupsItemId > 0 && $tabAfter === 'subjects') {
                $location .= '&manage_subgroups=' . $manageSubgroupsItemId;
            }
            if ($action === 'add_item' && !empty($result['id'])) {
                $location .= '&added=' . (int) $result['id'];
            }
            if (in_array($action, ['add_mdk', 'add_practice'], true) && $openModuleId > 0) {
                $location .= '&open_module=' . $openModuleId;
                if ($addedItemId > 0) {
                    $location .= '&added_item=' . $addedItemId;
                }
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            header('Location: ' . $location, true, 303);
            exit;
        }

        $error = $result['error'] ?? 'Не удалось сохранить изменения.';
        $activeTab = $tabAfter;
        if ($action === 'update_mdk') {
            $activeTab = 'modules';
            if ((($_POST['redirect_tab'] ?? '') === 'subjects')) {
                $activeTab = 'subjects';
            }
        }
        if ($action === 'update_practice') {
            $activeTab = 'modules';
        }
        if ($action === 'update_item') {
            $openEditModal = true;
            $editFormData = [
                'item_id' => (int) ($_POST['item_id'] ?? 0),
                'subject_name' => (string) ($_POST['subject_name'] ?? ''),
                'semester' => (string) ($_POST['semester'] ?? '1'),
                'teacher_id' => (int) ($_POST['teacher_id'] ?? 0),
                'teacher2_id' => (int) ($_POST['teacher2_id'] ?? 0),
                'has_parts' => !empty($_POST['has_parts']),
                'grading_mode' => !empty($_POST['grading_mode_pass']) ? 'pass' : 'grade',
                'attestation_form' => normalize_curriculum_attestation_form($_POST['attestation_form'] ?? null),
            ];
        }
    }
}

$items = get_curriculum_subjects_with_mdk($planId, $groupId, get_group_course($group));
$groupCourse = get_group_course($group);
$semester1Items = array_values(array_filter(
    $items,
    static function (array $item) use ($groupCourse): bool {
        return curriculum_list_item_in_semester($item, '1', $groupCourse);
    }
));
$semester2Items = array_values(array_filter(
    $items,
    static function (array $item) use ($groupCourse): bool {
        return curriculum_list_item_in_semester($item, '2', $groupCourse);
    }
));
$subjectNames = get_all_subject_names();
$teachers = get_all_teachers();
$modules = get_curriculum_modules_for_group($groupId);
$usedModuleNumbers = [];
foreach ($modules as $mRow) {
    $usedModuleNumbers[(int) $mRow['number']] = (int) $mRow['id'];
}
$programSemesters = get_group_program_semesters($groupId);
$moduleMdkCount = 0;
$modulePracticeCount = 0;
foreach ($modules as $moduleRow) {
    foreach ($moduleRow['children'] ?? [] as $childRow) {
        if (($childRow['item_type'] ?? '') === 'mdk') {
            $moduleMdkCount++;
        } elseif (($childRow['item_type'] ?? '') === 'practice') {
            $modulePracticeCount++;
        }
    }
}
$plainSubjectsCount = count(array_filter(
    $items,
    static function (array $item): bool {
        return ($item['item_type'] ?? 'subject') === 'subject';
    }
));
$otherYearSubjectHint = null;
if ($plainSubjectsCount === 0) {
    $yearParts = explode('-', $academicYear);
    if (count($yearParts) === 2) {
        $prevYear = ((int) $yearParts[0] - 1) . '-' . ((int) $yearParts[1] - 1);
        $prevPlan = get_curriculum_plan($groupId, $prevYear);
        if ($prevPlan !== null) {
            $prevSubjects = get_curriculum_items((int) $prevPlan['id'], 'subject');
            if ($prevSubjects !== []) {
                $otherYearSubjectHint = [
                    'year' => $prevYear,
                    'count' => count($prevSubjects),
                ];
            }
        }
    }
}
$success = flash_get('success');

$pageTitle = 'Учебный план — ' . ($group['number'] ?? '');
$showHeader = true;
$basePath = '../';

if ($curriculumPanel === 'admin') {
    $currentAdminTab = 'curriculum';
} else {
    $currentDeputyTab = 'curriculum';
}

require __DIR__ . '/../header.php';
?>

<div class="dashboard dashboard--wide">
    <section class="panel">
        <div class="panel__header">
            <div>
                <h1>Учебный план группы <?= e($group['number']) ?></h1>
                <p class="text-muted">
                    Учебный год <?= e($academicYear) ?> ·
                    <?= e($plan['specialty_name']) ?> (<?= e($plan['specialty_code']) ?>) ·
                    сейчас <?= (int) $groupCourse ?> курс
                </p>
            </div>
            <a href="curriculum.php?year=<?= e(urlencode($academicYear)) ?>" class="btn btn--ghost">← К списку групп</a>
        </div>

        <?php
        if ($curriculumPanel === 'admin') {
            require __DIR__ . '/../admin_nav.php';
        } else {
            require __DIR__ . '/../deputy_nav.php';
        }
        ?>
    </section>

    <?php if ($success): ?>
        <div class="alert alert--success"><?= e($success) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert--error"><?= e($error) ?></div>
    <?php endif; ?>

    <nav class="admin-tabs curriculum-edit-tabs">
        <a href="<?= e($redirectBase) ?>&tab=subjects"
           class="admin-tabs__item<?= $activeTab === 'subjects' ? ' admin-tabs__item--active' : '' ?>">
            Предметы
        </a>
        <a href="<?= e($redirectBase) ?>&tab=modules"
           class="admin-tabs__item<?= $activeTab === 'modules' ? ' admin-tabs__item--active' : '' ?>">
            Профессиональные модули
        </a>
    </nav>

    <?php if ($activeTab === 'subjects'): ?>
    <section class="panel">
        <h2>Предметы на учебный год <?= e($academicYear) ?></h2>
        <p class="text-muted">
            Обычные дисциплины и МДК текущего курса группы.
            Разделы добавляются у предмета в списке (+ раздел);
            в ведомости остаётся одна колонка родителя.
            Практики — во вкладке
            <a href="<?= e($redirectBase) ?>&tab=modules">Профессиональные модули</a>
            <?php if ($modulePracticeCount > 0): ?>
                (<?= (int) $modulePracticeCount ?>)
            <?php endif; ?>.
        </p>

        <?php if (empty($items)): ?>
            <p class="text-muted">В <?= e($academicYear) ?> предметы и МДК ещё не добавлены.</p>
            <?php if ($otherYearSubjectHint !== null): ?>
                <p class="text-muted">
                    В <?= e($otherYearSubjectHint['year']) ?> у группы уже есть
                    <?= (int) $otherYearSubjectHint['count'] ?> обычных предмет(ов) —
                    <a href="curriculum_edit.php?group_id=<?= (int) $groupId ?>&year=<?= e(urlencode($otherYearSubjectHint['year'])) ?>&tab=subjects">
                        открыть тот год
                    </a>.
                    На новый год дисциплины добавляются отдельно.
                </p>
            <?php endif; ?>
        <?php else: ?>
            <div class="semester-columns">
                <div class="semester-column">
                    <h3>1 семестр</h3>
                    <?= render_curriculum_semester_table($semester1Items, $groupId, $academicYear, '1', $managePartsItemId) ?>
                </div>
                <div class="semester-column">
                    <h3>2 семестр</h3>
                    <?= render_curriculum_semester_table($semester2Items, $groupId, $academicYear, '2', $managePartsItemId) ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($manageSubgroupsItemId > 0): ?>
            <?= render_curriculum_subgroups_panel(
                $manageSubgroupsItemId,
                $groupId,
                $academicYear,
                $teachers
            ) ?>
        <?php endif; ?>

        <div class="curriculum-add-subject">
        <div class="panel__header curriculum-add-subject-head">
        <h3 class="subsection-title">Добавить предмет</h3>
            <div class="panel__header-actions">
                <a
                    href="curriculum_import.php?group_id=<?= (int) $groupId ?>&year=<?= e(urlencode($academicYear)) ?>"
                    class="btn btn--ghost btn--sm"
                >Импорт из Word</a>
            </div>
        </div>

        <form
            method="post"
            class="form form--medium"
            action="<?= e($redirectBase) ?>&tab=subjects"
            data-curriculum-add-form
        >
            <?= csrf_field() ?>
            <input type="hidden" name="curriculum_action" value="add_item">
            <input type="hidden" name="group_id" value="<?= (int) $groupId ?>">
            <input type="hidden" name="year" value="<?= e($academicYear) ?>">
            <input type="hidden" name="tab" value="subjects">

            <?php
            $addFailed = !$openEditModal && $error !== null && ($_SERVER['REQUEST_METHOD'] === 'POST')
                && (($_POST['curriculum_action'] ?? $_POST['action'] ?? '') === 'add_item');
            $addName = $addFailed ? (string) ($editFormData['subject_name'] ?? '') : '';
            $addSemester = $addFailed ? (string) ($editFormData['semester'] ?? '1') : '1';
            $selectedTeacherId = $addFailed ? (int) ($editFormData['teacher_id'] ?? 0) : 0;
            $selectedTeacher2Id = $addFailed ? (int) ($editFormData['teacher2_id'] ?? 0) : 0;
            $addHasParts = $addFailed && !empty($editFormData['has_parts']);
            $addPassMode = $addFailed && (($editFormData['grading_mode'] ?? 'grade') === 'pass');
            $addAttestationForm = $addFailed
                ? normalize_curriculum_attestation_form($editFormData['attestation_form'] ?? null)
                : null;
            ?>

            <div class="form__row">
                <div class="form__group">
                    <label for="subject_name">Название предмета</label>
                    <input type="text" id="subject_name" name="subject_name" required
                           list="subject_catalog"
                           value="<?= e($addName) ?>"
                           placeholder="Математика"
                           autocomplete="off">
                    <datalist id="subject_catalog">
                        <?php foreach ($subjectNames as $name): ?>
                        <option value="<?= e($name) ?>">
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div class="form__group">
                    <label for="semester">Семестр</label>
                    <select id="semester" name="semester" required>
                        <?= render_semester_options(
                            validate_semester($addSemester) ? $addSemester : '1'
                        ) ?>
                    </select>
                </div>
            </div>

            <div class="form__row">
                <div class="form__group">
                    <label for="teacher_id">Преподаватель</label>
                    <select id="teacher_id" name="teacher_id">
                        <option value="">— Не назначен —</option>
                        <?php
                        foreach ($teachers as $teacher):
                            if (!(int) $teacher['is_active'] && (int) $teacher['id'] !== $selectedTeacherId) {
                                continue;
                            }
                        ?>
                        <option value="<?= (int) $teacher['id'] ?>"<?= (int) $teacher['id'] === $selectedTeacherId ? ' selected' : '' ?>>
                            <?= e($teacher['full_name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form__group">
                    <label for="teacher2_id">Второй преподаватель</label>
                    <select id="teacher2_id" name="teacher2_id">
                        <option value="">— Нет —</option>
                        <?php
                        foreach ($teachers as $teacher):
                            if (!(int) $teacher['is_active'] && (int) $teacher['id'] !== $selectedTeacher2Id) {
                                continue;
                            }
                        ?>
                        <option value="<?= (int) $teacher['id'] ?>"<?= (int) $teacher['id'] === $selectedTeacher2Id ? ' selected' : '' ?>>
                            <?= e($teacher['full_name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="text-muted form-hint">Оба ведут один журнал группы (например, по подгруппам).</p>
                </div>
            </div>

            <div class="form__group form__group--checkbox">
                <label class="checkbox-label">
                    <input type="checkbox" name="has_parts" value="1"
                        <?= $addHasParts ? ' checked' : '' ?>>
                    В предмет входят внутренние разделы
                </label>
                <p class="text-muted form-hint">После добавления откроется форма для разделов (отдельные журналы, одна колонка в ведомости).</p>
            </div>

            <div class="form__group form__group--checkbox">
                <label class="checkbox-label">
                    <input type="checkbox" name="grading_mode_pass" value="1"
                        <?= $addPassMode ? ' checked' : '' ?>>
                    <span data-curriculum-mode-sem1-label>Зачёт (Зачтено / Не зачтено)</span>
                </label>
                <p class="text-muted form-hint">Итог: «Зачтено» при оценке ≥ 3 (порог «3» шкалы БРС), иначе «Не зачтено».</p>
            </div>

            <div class="form__group">
                <label for="attestation_form"><span data-curriculum-att-sem1-label>Промежуточная аттестация</span></label>
                <select id="attestation_form" name="attestation_form">
                    <?= render_curriculum_attestation_form_options($addAttestationForm) ?>
                </select>
                <p class="text-muted form-hint">«По умолчанию» — старые правила. Уже выставленные отметки не меняются.</p>
            </div>

            <div data-curriculum-sem2-modes hidden>
                <div class="form__group form__group--checkbox">
                    <label class="checkbox-label">
                        <input type="checkbox" name="grading_mode_pass_2" value="1">
                        2 семестр: зачёт (Зачтено / Не зачтено)
                    </label>
                </div>
                <div class="form__group">
                    <label for="attestation_form_2">2 семестр: промежуточная аттестация</label>
                    <select id="attestation_form_2" name="attestation_form_2">
                        <?= render_curriculum_attestation_form_options(null) ?>
                    </select>
                    <p class="text-muted form-hint">Например: 1 сем. — зачёт, 2 сем. — дифф. зачёт.</p>
                </div>
            </div>

            <div class="form__actions">
                <button type="submit" class="btn btn--primary" data-curriculum-add-submit>Добавить предмет</button>
            </div>
        </form>
        </div>
        <script>
        (() => {
            const form = document.querySelector('[data-curriculum-add-form]');
            if (!form) return;
            form.addEventListener('submit', (event) => {
                if (form.dataset.submitting === '1') {
                    event.preventDefault();
                    return;
                }
                form.dataset.submitting = '1';
                const btn = form.querySelector('[data-curriculum-add-submit]');
                if (btn) {
                    btn.textContent = 'Добавление…';
                    btn.setAttribute('aria-busy', 'true');
                }
            });
        })();
        </script>
    </section>
    <?php else: ?>
    <section class="panel">
        <h2>Профессиональные модули</h2>
        <p class="text-muted">
            ПМ — на весь срок обучения группы. Раскройте модуль, чтобы увидеть МДК и практики.
            Удалить можно только пустой модуль.
        </p>

        <form method="post" class="form form--inline curriculum-program-form">
            <?= csrf_field() ?>
            <input type="hidden" name="curriculum_action" value="set_program_semesters">
            <label for="program_semesters">Срок обучения группы</label>
            <select id="program_semesters" name="program_semesters">
                <option value="6"<?= $programSemesters === 6 ? ' selected' : '' ?>>3 курса (6 семестров)</option>
                <option value="8"<?= $programSemesters === 8 ? ' selected' : '' ?>>4 курса (8 семестров)</option>
            </select>
            <button type="submit" class="btn btn--ghost btn--sm">Сохранить</button>
        </form>

        <?php if ($modules === []): ?>
            <p class="text-muted">Профессиональные модули пока не добавлены.</p>
        <?php else: ?>
            <ul class="pm-tree">
                <?php foreach ($modules as $module): ?>
                    <?php
                    $moduleId = (int) $module['id'];
                    $moduleNumber = (int) $module['number'];
                    $children = $module['children'] ?? [];
                    $childCount = count($children);
                    $mdkChildren = array_values(array_filter(
                        $children,
                        static function (array $c): bool {
                            return ($c['item_type'] ?? '') === 'mdk';
                        }
                    ));
                    $practiceChildren = array_values(array_filter(
                        $children,
                        static function (array $c): bool {
                            return ($c['item_type'] ?? '') === 'practice';
                        }
                    ));
                    $isOpen = $openModuleId === $moduleId
                        || ($openModuleModal && (int) $moduleFormData['module_id'] === $moduleId)
                        || ($openMdkModal && (int) $mdkFormData['module_id'] === $moduleId)
                        || ($openPracticeModal && (int) $practiceFormData['module_id'] === $moduleId);
                    $keepAddMdkOpen = $openMdkModal && (int) $mdkFormData['module_id'] === $moduleId && (int) $mdkFormData['item_id'] === 0;
                    $keepAddPracticeOpen = $openPracticeModal && (int) $practiceFormData['module_id'] === $moduleId && (int) $practiceFormData['item_id'] === 0;
                    $defaultStartAbs = curriculum_abs_semester(max(1, $groupCourse), 1);
                    $defaultEndAbs = curriculum_abs_semester(max(1, $groupCourse), 2);
                    ?>
                    <li class="pm-tree__node">
                        <details class="pm-tree__module"<?= $isOpen ? ' open' : '' ?> id="pm-module-<?= $moduleId ?>">
                            <summary class="pm-tree__summary">
                                <span class="pm-tree__toggle" aria-hidden="true"></span>
                                <span class="pm-tree__code"><?= e($module['code']) ?></span>
                                <span class="pm-tree__title"><?= e($module['title'] !== '' ? $module['title'] : 'Без названия') ?></span>
                                <span class="pm-tree__meta">
                                    весь срок · <?= (int) $childCount ?> элем.
                                </span>
                                <span class="pm-tree__actions" onclick="event.stopPropagation(); if (!event.target.closest('form')) event.preventDefault();">
                                    <button
                                        type="button"
                                        class="btn btn--ghost btn--sm"
                                        data-curriculum-module-edit-open
                                        data-module-id="<?= $moduleId ?>"
                                        data-module-number="<?= $moduleNumber ?>"
                                        data-module-title="<?= e($module['title']) ?>"
                                    >Редактировать</button>
                                    <?php if ($childCount === 0): ?>
                                    <form method="post" class="inline-form" onsubmit="return confirm('Удалить пустой модуль <?= e($module['code']) ?>?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="curriculum_action" value="delete_module">
                                        <input type="hidden" name="module_id" value="<?= $moduleId ?>">
                                        <button type="submit" class="btn btn--danger btn--sm">Удалить</button>
                                    </form>
                                    <?php else: ?>
                                    <button
                                        type="button"
                                        class="btn btn--danger btn--sm"
                                        disabled
                                        aria-disabled="true"
                                        title="Сначала удалите МДК и практики"
                                    >Удалить</button>
                                    <?php endif; ?>
                                </span>
                            </summary>

                            <div class="pm-tree__body">
                                <div class="pm-tree__branch">
                                    <h4 class="pm-tree__section-title">МДК</h4>
                                    <?php if ($mdkChildren === []): ?>
                                        <p class="text-muted pm-tree__empty">МДК пока нет.</p>
                                    <?php else: ?>
                                        <ul class="pm-tree__list">
                                            <?php foreach ($mdkChildren as $child): ?>
                                            <?php
                                            $mdkTitle = mdk_title_from_subject_name(
                                                (string) $child['subject_name'],
                                                $moduleNumber,
                                                (int) $child['component_index']
                                            );
                                            $mdkHasParts = curriculum_item_has_children((int) $child['id']);
                                            ?>
                                            <li
                                                class="pm-tree__item<?= $addedItemId === (int) $child['id'] ? ' pm-tree__item--added' : '' ?>"
                                                id="pm-item-<?= (int) $child['id'] ?>"
                                            >
                                                <div class="pm-tree__item-main">
                                                    <strong><?= e($child['code']) ?></strong>
                                                    <span><?= e($mdkTitle) ?></span>
                                                </div>
                                                <div class="pm-tree__item-meta">
                                                    <?= e($child['start_label']) ?> → <?= e($child['end_label']) ?>
                                                    · <?= e($child['teacher_name'] ?? 'без преподавателя') ?>
                                                </div>
                                                <div class="pm-tree__item-actions">
                                                    <button
                                                        type="button"
                                                        class="btn btn--ghost btn--sm"
                                                        data-curriculum-mdk-edit-open
                                                        data-item-id="<?= (int) $child['id'] ?>"
                                                        data-module-id="<?= $moduleId ?>"
                                                        data-component-index="<?= (int) $child['component_index'] ?>"
                                                        data-mdk-code="<?= e($child['code']) ?>"
                                                        data-component-title="<?= e($mdkTitle) ?>"
                                                        data-start-abs="<?= (int) $child['start_abs_semester'] ?>"
                                                        data-end-abs="<?= (int) $child['end_abs_semester'] ?>"
                                                        data-teacher-id="<?= (int) ($child['teacher_id'] ?? 0) ?>"
                                                        data-teacher2-id="<?= (int) ($child['teacher2_id'] ?? 0) ?>"
                                                        data-has-parts="<?= $mdkHasParts ? '1' : '0' ?>"
                                                        data-attestation-form="<?= e((string) ($child['attestation_form'] ?? '')) ?>"
                                                    >Редактировать</button>
                                                    <form method="post" class="inline-form" onsubmit="return confirm('Удалить МДК?');">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="curriculum_action" value="delete_module_component">
                                                        <input type="hidden" name="item_id" value="<?= (int) $child['id'] ?>">
                                                        <button type="submit" class="btn btn--danger btn--sm">Удалить</button>
                                                    </form>
                                                </div>
                                            </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>

                                    <div class="pm-tree__add<?= $keepAddMdkOpen ? ' is-open' : '' ?>">
                                        <button type="button" class="pm-tree__add-toggle" data-pm-add-toggle>
                                            <?= $keepAddMdkOpen ? 'Скрыть форму МДК' : 'Добавить МДК' ?>
                                        </button>
                                        <div class="pm-tree__add-panel"<?= $keepAddMdkOpen ? '' : ' hidden' ?>>
                                            <form
                                                method="post"
                                                class="form form--medium"
                                                action="<?= e($redirectBase) ?>&tab=modules&open_module=<?= $moduleId ?>"
                                                data-curriculum-mdk-add-form
                                            >
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="curriculum_action" value="add_mdk">
                                                <input type="hidden" name="group_id" value="<?= (int) $groupId ?>">
                                                <input type="hidden" name="year" value="<?= e($academicYear) ?>">
                                                <input type="hidden" name="tab" value="modules">
                                                <input type="hidden" name="module_id" value="<?= $moduleId ?>">
                                                <div class="form__group">
                                                    <label>Название МДК</label>
                                                    <input type="text" name="component_title" required
                                                           placeholder="Выполнение работ по профессии…"
                                                           value="<?= e($keepAddMdkOpen ? (string) $mdkFormData['component_title'] : '') ?>"
                                                           autocomplete="off">
                                                    <p class="form__hint">Код <?= e(format_mdk_code($moduleNumber, next_module_component_index($moduleId, 'mdk'))) ?> присвоится автоматически.</p>
                                                </div>
                                                <div class="form__row">
                                                    <div class="form__group">
                                                        <label>Начало</label>
                                                        <select name="start_abs_semester" required>
                                                            <?= render_abs_semester_options(
                                                                $programSemesters,
                                                                $keepAddMdkOpen ? (int) $mdkFormData['start_abs_semester'] : $defaultStartAbs
                                                            ) ?>
                                                        </select>
                                                    </div>
                                                    <div class="form__group">
                                                        <label>Окончание</label>
                                                        <select name="end_abs_semester" required>
                                                            <?= render_abs_semester_options(
                                                                $programSemesters,
                                                                $keepAddMdkOpen ? (int) $mdkFormData['end_abs_semester'] : $defaultEndAbs
                                                            ) ?>
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="form__group">
                                                    <label>Преподаватель</label>
                                                    <select name="teacher_id">
                                                        <option value="">— Не назначен —</option>
                                                        <?php
                                                        $mdkAddTeacherId = $keepAddMdkOpen ? (int) $mdkFormData['teacher_id'] : 0;
                                                        foreach ($teachers as $teacher):
                                                            if (!(int) $teacher['is_active'] && (int) $teacher['id'] !== $mdkAddTeacherId) {
                                                                continue;
                                                            }
                                                        ?>
                                                        <option value="<?= (int) $teacher['id'] ?>"<?= (int) $teacher['id'] === $mdkAddTeacherId ? ' selected' : '' ?>><?= e($teacher['full_name']) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                                <button type="submit" class="btn btn--primary btn--sm" data-curriculum-mdk-add-submit>Добавить МДК</button>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                                <div class="pm-tree__branch">
                                    <h4 class="pm-tree__section-title">Практики</h4>
                                    <?php if ($practiceChildren === []): ?>
                                        <p class="text-muted pm-tree__empty">Практики пока нет.</p>
                                    <?php else: ?>
                                        <ul class="pm-tree__list">
                                            <?php foreach ($practiceChildren as $child): ?>
                                            <?php
                                            $practiceTitle = practice_title_from_subject_name(
                                                (string) $child['subject_name'],
                                                (string) $child['code']
                                            );
                                            ?>
                                            <li class="pm-tree__item">
                                                <div class="pm-tree__item-main">
                                                    <strong><?= e($child['code']) ?></strong>
                                                    <span><?= e($practiceTitle !== '' ? $practiceTitle : (string) $child['subject_name']) ?></span>
                                                </div>
                                                <div class="pm-tree__item-meta">
                                                    <?= e($child['start_label']) ?> → <?= e($child['end_label']) ?>
                                                    · <?= e($child['teacher_name'] ?? 'без преподавателя') ?>
                                                </div>
                                                <div class="pm-tree__item-actions">
                                                    <button
                                                        type="button"
                                                        class="btn btn--ghost btn--sm"
                                                        data-curriculum-practice-edit-open
                                                        data-item-id="<?= (int) $child['id'] ?>"
                                                        data-module-id="<?= $moduleId ?>"
                                                        data-practice-code="<?= e($child['code']) ?>"
                                                        data-practice-kind="<?= e((string) ($child['practice_kind'] ?? 'up')) ?>"
                                                        data-component-title="<?= e($practiceTitle) ?>"
                                                        data-start-abs="<?= (int) $child['start_abs_semester'] ?>"
                                                        data-end-abs="<?= (int) $child['end_abs_semester'] ?>"
                                                        data-teacher-id="<?= (int) ($child['teacher_id'] ?? 0) ?>"
                                                    >Редактировать</button>
                                                    <form method="post" class="inline-form" onsubmit="return confirm('Удалить практику?');">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="curriculum_action" value="delete_module_component">
                                                        <input type="hidden" name="item_id" value="<?= (int) $child['id'] ?>">
                                                        <button type="submit" class="btn btn--danger btn--sm">Удалить</button>
                                                    </form>
                                                </div>
                                            </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>

                                    <div class="pm-tree__add<?= $keepAddPracticeOpen ? ' is-open' : '' ?>">
                                        <button type="button" class="pm-tree__add-toggle" data-pm-add-toggle>
                                            <?= $keepAddPracticeOpen ? 'Скрыть форму практики' : 'Добавить практику' ?>
                                        </button>
                                        <div class="pm-tree__add-panel"<?= $keepAddPracticeOpen ? '' : ' hidden' ?>>
                                            <form
                                                method="post"
                                                class="form form--medium"
                                                action="<?= e($redirectBase) ?>&tab=modules&open_module=<?= $moduleId ?>"
                                                data-curriculum-practice-add-form
                                            >
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="curriculum_action" value="add_practice">
                                                <input type="hidden" name="group_id" value="<?= (int) $groupId ?>">
                                                <input type="hidden" name="year" value="<?= e($academicYear) ?>">
                                                <input type="hidden" name="tab" value="modules">
                                                <input type="hidden" name="module_id" value="<?= $moduleId ?>">
                                                <div class="form__row">
                                                    <div class="form__group">
                                                        <label>Вид</label>
                                                        <?php $practiceKindSel = $keepAddPracticeOpen ? (string) $practiceFormData['practice_kind'] : 'up'; ?>
                                                        <select name="practice_kind" required>
                                                            <option value="up"<?= $practiceKindSel === 'up' ? ' selected' : '' ?>>УП — учебная</option>
                                                            <option value="pp"<?= $practiceKindSel === 'pp' ? ' selected' : '' ?>>ПП — производственная</option>
                                                            <option value="pdp"<?= $practiceKindSel === 'pdp' ? ' selected' : '' ?>>ПДП — преддипломная</option>
                                                        </select>
                                                    </div>
                                                    <div class="form__group">
                                                        <label>Название <span class="text-muted">(необязательно)</span></label>
                                                        <input type="text" name="component_title"
                                                               placeholder="Практика по профилю специальности"
                                                               value="<?= e($keepAddPracticeOpen ? (string) $practiceFormData['component_title'] : '') ?>"
                                                               autocomplete="off">
                                                    </div>
                                                </div>
                                                <div class="form__row">
                                                    <div class="form__group">
                                                        <label>Начало</label>
                                                        <select name="start_abs_semester" required>
                                                            <?= render_abs_semester_options(
                                                                $programSemesters,
                                                                $keepAddPracticeOpen
                                                                    ? (int) $practiceFormData['start_abs_semester']
                                                                    : $defaultStartAbs
                                                            ) ?>
                                                        </select>
                                                    </div>
                                                    <div class="form__group">
                                                        <label>Окончание</label>
                                                        <select name="end_abs_semester" required>
                                                            <?= render_abs_semester_options(
                                                                $programSemesters,
                                                                $keepAddPracticeOpen
                                                                    ? (int) $practiceFormData['end_abs_semester']
                                                                    : $defaultEndAbs
                                                            ) ?>
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="form__group">
                                                    <label>Преподаватель / руководитель</label>
                                                    <select name="teacher_id">
                                                        <option value="">— Не назначен —</option>
                                                        <?php
                                                        $practiceAddTeacherId = $keepAddPracticeOpen ? (int) $practiceFormData['teacher_id'] : 0;
                                                        foreach ($teachers as $teacher):
                                                            if (!(int) $teacher['is_active'] && (int) $teacher['id'] !== $practiceAddTeacherId) {
                                                                continue;
                                                            }
                                                        ?>
                                                        <option value="<?= (int) $teacher['id'] ?>"<?= (int) $teacher['id'] === $practiceAddTeacherId ? ' selected' : '' ?>><?= e($teacher['full_name']) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                                <button type="submit" class="btn btn--primary btn--sm" data-curriculum-practice-add-submit>Добавить практику</button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </details>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <h3 class="subsection-title">Добавить профессиональный модуль</h3>
        <form method="post" class="form form--medium">
            <?= csrf_field() ?>
            <input type="hidden" name="curriculum_action" value="add_module">
            <div class="form__row">
                <div class="form__group">
                    <label for="module_number">Номер ПМ</label>
                    <select id="module_number" name="module_number" required>
                        <?php for ($n = 1; $n <= 15; $n++): ?>
                            <?php if (isset($usedModuleNumbers[$n])) {
                                continue;
                            } ?>
                        <option value="<?= $n ?>">ПМ <?= str_pad((string) $n, 2, '0', STR_PAD_LEFT) ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="form__group">
                    <label for="module_title">Название (вид проф. деятельности)</label>
                    <input type="text" id="module_title" name="module_title"
                           placeholder="Выполнение работ по профессии…">
                </div>
            </div>
            <?php if ($modules === []): ?>
            <div class="form__group">
                <label for="module_program_semesters">Срок обучения группы</label>
                <select id="module_program_semesters" name="program_semesters">
                    <option value="6"<?= $programSemesters === 6 ? ' selected' : '' ?>>3 курса (6 семестров)</option>
                    <option value="8"<?= $programSemesters === 8 ? ' selected' : '' ?>>4 курса (8 семестров)</option>
                </select>
            </div>
            <?php endif; ?>
            <div class="form__actions">
                <button type="submit" class="btn btn--primary">Добавить ПМ</button>
            </div>
        </form>
    </section>

    <section class="panel panel--info">
        <h2>Как устроены ПМ</h2>
        <ul class="text-muted">
            <li>ПМ = вид профессиональной деятельности; завершается экзаменом (квалификационным).</li>
            <li>Внутри: МДК (теория) и практики УП / ПП / при необходимости ПДП.</li>
            <li>Нумерация: ПМ 01 → МДК 01.01, МДК 01.02, УП 01.01, ПП 01.01…</li>
            <li>МДК попадает в электронный журнал в семестрах периода «начало–окончание».</li>
            <li>Практики учитываются отдельно (журнал практики — в следующей итерации).</li>
        </ul>
    </section>
    <?php endif; ?>
</div>

<div
    class="modal"
    data-curriculum-mdk-modal
    <?= $openMdkModal ? '' : 'hidden' ?>
>
    <div class="modal__backdrop" data-curriculum-mdk-close></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="curriculum-mdk-modal-title">
        <div class="modal__header">
            <h2 id="curriculum-mdk-modal-title">Редактировать МДК</h2>
            <button type="button" class="modal__close" data-curriculum-mdk-close aria-label="Закрыть">&times;</button>
        </div>
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="curriculum_action" value="update_mdk">
            <input type="hidden" name="item_id" value="<?= (int) $mdkFormData['item_id'] ?>" data-curriculum-mdk-id>
            <input type="hidden" name="module_id" value="<?= (int) $mdkFormData['module_id'] ?>" data-curriculum-mdk-module-id>
            <input type="hidden" name="component_index" value="<?= (int) $mdkFormData['component_index'] ?>" data-curriculum-mdk-index>
            <input type="hidden" name="mdk_code" value="<?= e($mdkFormData['code']) ?>" data-curriculum-mdk-code>
            <input type="hidden" name="redirect_tab" value="modules" data-curriculum-mdk-redirect>

            <div class="form__group">
                <label>Код МДК</label>
                <p class="text-muted" style="margin:0" data-curriculum-mdk-code-label><?= e($mdkFormData['code'] !== '' ? $mdkFormData['code'] : '—') ?></p>
            </div>

            <div class="form__group">
                <label for="edit_mdk_title">Название</label>
                <input
                    type="text"
                    id="edit_mdk_title"
                    name="component_title"
                    required
                    value="<?= e($mdkFormData['component_title']) ?>"
                    data-curriculum-mdk-title
                >
            </div>

            <div class="form__row">
                <div class="form__group">
                    <label for="edit_mdk_start">Начало</label>
                    <select id="edit_mdk_start" name="start_abs_semester" required data-curriculum-mdk-start>
                        <?= render_abs_semester_options($programSemesters, (int) $mdkFormData['start_abs_semester']) ?>
                    </select>
                </div>
                <div class="form__group">
                    <label for="edit_mdk_end">Окончание</label>
                    <select id="edit_mdk_end" name="end_abs_semester" required data-curriculum-mdk-end>
                        <?= render_abs_semester_options($programSemesters, (int) $mdkFormData['end_abs_semester']) ?>
                    </select>
                </div>
            </div>

            <div class="form__row">
                <div class="form__group">
                    <label for="edit_mdk_teacher">Преподаватель</label>
                    <select id="edit_mdk_teacher" name="teacher_id" data-curriculum-mdk-teacher>
                        <option value="">— Не назначен —</option>
                        <?php foreach ($teachers as $teacher): ?>
                            <?php
                            if (!(int) $teacher['is_active']
                                && (int) $teacher['id'] !== (int) $mdkFormData['teacher_id']
                            ) {
                                continue;
                            }
                            ?>
                        <option
                            value="<?= (int) $teacher['id'] ?>"
                            <?= (int) $teacher['id'] === (int) $mdkFormData['teacher_id'] ? ' selected' : '' ?>
                        >
                            <?= e($teacher['full_name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form__group">
                    <label for="edit_mdk_teacher2">Второй преподаватель</label>
                    <select id="edit_mdk_teacher2" name="teacher2_id" data-curriculum-mdk-teacher2>
                        <option value="">— Нет —</option>
                        <?php foreach ($teachers as $teacher): ?>
                            <?php
                            if (!(int) $teacher['is_active']
                                && (int) $teacher['id'] !== (int) ($mdkFormData['teacher2_id'] ?? 0)
                            ) {
                                continue;
                            }
                            ?>
                        <option
                            value="<?= (int) $teacher['id'] ?>"
                            <?= (int) $teacher['id'] === (int) ($mdkFormData['teacher2_id'] ?? 0) ? ' selected' : '' ?>
                        >
                            <?= e($teacher['full_name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form__group form__group--checkbox" data-curriculum-mdk-parts-field>
                <label class="checkbox-label">
                    <input
                        type="checkbox"
                        name="has_parts"
                        value="1"
                        data-curriculum-mdk-has-parts
                        <?= !empty($mdkFormData['has_parts']) ? ' checked' : '' ?>
                    >
                    В МДК входят внутренние разделы
                </label>
                <p class="text-muted form-hint">После сохранения на вкладке «Предметы» откроется форма разделов.</p>
            </div>

            <div class="form__group">
                <label for="edit_mdk_attestation">Промежуточная аттестация</label>
                <select
                    id="edit_mdk_attestation"
                    name="attestation_form"
                    data-curriculum-mdk-attestation
                >
                    <?= render_curriculum_attestation_form_options(
                        normalize_curriculum_attestation_form($mdkFormData['attestation_form'] ?? null)
                    ) ?>
                </select>
                <p class="text-muted form-hint">«По умолчанию» — у МДК с разделами ПА есть. «Без ПА» скрывает карточку ПА в журнале и ручном БРС.</p>
            </div>

            <div class="form__actions">
                <button type="submit" class="btn btn--primary">Сохранить</button>
                <button type="button" class="btn btn--ghost" data-curriculum-mdk-close>Отмена</button>
            </div>
        </form>
    </div>
</div>

<div
    class="modal"
    data-curriculum-practice-modal
    <?= $openPracticeModal ? '' : 'hidden' ?>
>
    <div class="modal__backdrop" data-curriculum-practice-close></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="curriculum-practice-modal-title">
        <div class="modal__header">
            <h2 id="curriculum-practice-modal-title">Редактировать практику</h2>
            <button type="button" class="modal__close" data-curriculum-practice-close aria-label="Закрыть">&times;</button>
        </div>
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="curriculum_action" value="update_practice">
            <input type="hidden" name="item_id" value="<?= (int) $practiceFormData['item_id'] ?>" data-curriculum-practice-id>
            <input type="hidden" name="module_id" value="<?= (int) $practiceFormData['module_id'] ?>" data-curriculum-practice-module-id>
            <input type="hidden" name="practice_code" value="<?= e($practiceFormData['code']) ?>" data-curriculum-practice-code>
            <input type="hidden" name="practice_kind" value="<?= e($practiceFormData['practice_kind']) ?>" data-curriculum-practice-kind>

            <div class="form__group">
                <label>Код практики</label>
                <p class="text-muted" style="margin:0" data-curriculum-practice-code-label><?= e($practiceFormData['code'] !== '' ? $practiceFormData['code'] : '—') ?></p>
            </div>

            <div class="form__group">
                <label for="edit_practice_title">Название <span class="text-muted">(необязательно)</span></label>
                <input
                    type="text"
                    id="edit_practice_title"
                    name="component_title"
                    value="<?= e($practiceFormData['component_title']) ?>"
                    data-curriculum-practice-title
                >
            </div>

            <div class="form__row">
                <div class="form__group">
                    <label for="edit_practice_start">Начало</label>
                    <select id="edit_practice_start" name="start_abs_semester" required data-curriculum-practice-start>
                        <?= render_abs_semester_options($programSemesters, (int) $practiceFormData['start_abs_semester']) ?>
                    </select>
                </div>
                <div class="form__group">
                    <label for="edit_practice_end">Окончание</label>
                    <select id="edit_practice_end" name="end_abs_semester" required data-curriculum-practice-end>
                        <?= render_abs_semester_options($programSemesters, (int) $practiceFormData['end_abs_semester']) ?>
                    </select>
                </div>
            </div>

            <div class="form__group">
                <label for="edit_practice_teacher">Преподаватель / руководитель</label>
                <select id="edit_practice_teacher" name="teacher_id" data-curriculum-practice-teacher>
                    <option value="">— Не назначен —</option>
                    <?php foreach ($teachers as $teacher): ?>
                        <?php
                        if (!(int) $teacher['is_active']
                            && (int) $teacher['id'] !== (int) $practiceFormData['teacher_id']
                        ) {
                            continue;
                        }
                        ?>
                    <option
                        value="<?= (int) $teacher['id'] ?>"
                        <?= (int) $teacher['id'] === (int) $practiceFormData['teacher_id'] ? ' selected' : '' ?>
                    ><?= e($teacher['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form__actions">
                <button type="submit" class="btn btn--primary">Сохранить</button>
                <button type="button" class="btn btn--ghost" data-curriculum-practice-close>Отмена</button>
            </div>
        </form>
    </div>
</div>

<div
    class="modal"
    data-curriculum-module-modal
    <?= $openModuleModal ? '' : 'hidden' ?>
>
    <div class="modal__backdrop" data-curriculum-module-close></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="curriculum-module-modal-title">
        <div class="modal__header">
            <h2 id="curriculum-module-modal-title">Редактировать модуль</h2>
            <button type="button" class="modal__close" data-curriculum-module-close aria-label="Закрыть">&times;</button>
        </div>
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="curriculum_action" value="update_module">
            <input type="hidden" name="module_id" value="<?= (int) $moduleFormData['module_id'] ?>" data-curriculum-module-id>

            <div class="form__group">
                <label for="edit_module_number">Индекс ПМ</label>
                <select id="edit_module_number" name="module_number" required data-curriculum-module-number>
                    <?php
                    $editNum = (int) $moduleFormData['module_number'];
                    $editModId = (int) $moduleFormData['module_id'];
                    for ($n = 1; $n <= 15; $n++):
                        $ownerId = $usedModuleNumbers[$n] ?? 0;
                        if ($ownerId > 0 && $ownerId !== $editModId) {
                            continue;
                        }
                    ?>
                    <option value="<?= $n ?>"<?= $n === $editNum ? ' selected' : '' ?>>
                        ПМ <?= str_pad((string) $n, 2, '0', STR_PAD_LEFT) ?>
                    </option>
                    <?php endfor; ?>
                </select>
                <p class="form__hint">Нельзя выбрать индекс, уже занятый другим модулем группы.</p>
            </div>

            <div class="form__group">
                <label for="edit_module_title">Название модуля</label>
                <input
                    type="text"
                    id="edit_module_title"
                    name="module_title"
                    value="<?= e($moduleFormData['module_title']) ?>"
                    placeholder="Вид профессиональной деятельности"
                    data-curriculum-module-title
                >
            </div>

            <div class="form__group">
                <label>Срок освоения</label>
                <p class="text-muted" style="margin:0">
                    Весь период обучения группы
                    (<?= (int) $programSemesters ?> сем. /
                    <?= (int) ($programSemesters / 2) ?> курс.)
                </p>
            </div>

            <div class="form__actions">
                <button type="submit" class="btn btn--primary">Сохранить</button>
                <button type="button" class="btn btn--ghost" data-curriculum-module-close>Отмена</button>
            </div>
        </form>
    </div>
</div>

<div
    class="modal"
    data-curriculum-edit-modal
    <?= $openEditModal ? '' : 'hidden' ?>
>
    <div class="modal__backdrop" data-curriculum-edit-close></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="curriculum-edit-title">
        <div class="modal__header">
            <h2 id="curriculum-edit-title">Редактировать предмет</h2>
            <button type="button" class="modal__close" data-curriculum-edit-close aria-label="Закрыть">&times;</button>
        </div>
        <form method="post" class="form" data-curriculum-edit-form>
            <?= csrf_field() ?>
            <input type="hidden" name="curriculum_action" value="update_item">
            <input type="hidden" name="item_id" value="<?= (int) $editFormData['item_id'] ?>" data-curriculum-edit-id>

            <div class="form__group">
                <label for="edit_subject_name">Название предмета</label>
                <input
                    type="text"
                    id="edit_subject_name"
                    name="subject_name"
                    required
                    list="subject_catalog_edit"
                    value="<?= e($editFormData['subject_name']) ?>"
                    data-curriculum-edit-subject
                >
                <datalist id="subject_catalog_edit">
                    <?php foreach ($subjectNames as $name): ?>
                    <option value="<?= e($name) ?>">
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div class="form__group">
                <label for="edit_semester">Семестр</label>
                <select id="edit_semester" name="semester" required data-curriculum-edit-semester>
                    <?= render_semester_options($editFormData['semester']) ?>
                </select>
            </div>

            <div class="form__row">
                <div class="form__group">
                    <label for="edit_teacher_id">Преподаватель</label>
                    <select id="edit_teacher_id" name="teacher_id" data-curriculum-edit-teacher>
                        <option value="">— Не назначен —</option>
                        <?php foreach ($teachers as $teacher): ?>
                            <?php
                            if (!(int) $teacher['is_active']
                                && (int) $teacher['id'] !== (int) $editFormData['teacher_id']
                            ) {
                                continue;
                            }
                            ?>
                        <option
                            value="<?= (int) $teacher['id'] ?>"
                            <?= (int) $teacher['id'] === (int) $editFormData['teacher_id'] ? ' selected' : '' ?>
                        >
                            <?= e($teacher['full_name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form__group">
                    <label for="edit_teacher2_id">Второй преподаватель</label>
                    <select id="edit_teacher2_id" name="teacher2_id" data-curriculum-edit-teacher2>
                        <option value="">— Нет —</option>
                        <?php foreach ($teachers as $teacher): ?>
                            <?php
                            if (!(int) $teacher['is_active']
                                && (int) $teacher['id'] !== (int) ($editFormData['teacher2_id'] ?? 0)
                            ) {
                                continue;
                            }
                            ?>
                        <option
                            value="<?= (int) $teacher['id'] ?>"
                            <?= (int) $teacher['id'] === (int) ($editFormData['teacher2_id'] ?? 0) ? ' selected' : '' ?>
                        >
                            <?= e($teacher['full_name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form__group form__group--checkbox">
                <label class="checkbox-label">
                    <input
                        type="checkbox"
                        name="has_parts"
                        value="1"
                        data-curriculum-edit-has-parts
                        <?= !empty($editFormData['has_parts']) ? ' checked' : '' ?>
                    >
                    В предмет входят внутренние разделы
                </label>
                <p class="text-muted form-hint">После сохранения откроется форма добавления разделов.</p>
            </div>

            <div class="form__group form__group--checkbox">
                <label class="checkbox-label">
                    <input
                        type="checkbox"
                        name="grading_mode_pass"
                        value="1"
                        data-curriculum-edit-grading-pass
                        <?= (($editFormData['grading_mode'] ?? 'grade') === 'pass') ? ' checked' : '' ?>
                    >
                    <span data-curriculum-edit-mode-sem1-label>Зачёт (Зачтено / Не зачтено)</span>
                </label>
                <p class="text-muted form-hint">Итог: «Зачтено» при оценке ≥ 3 (порог «3» шкалы БРС).</p>
            </div>

            <div class="form__group">
                <label for="edit_attestation_form"><span data-curriculum-edit-att-sem1-label>Промежуточная аттестация</span></label>
                <select
                    id="edit_attestation_form"
                    name="attestation_form"
                    data-curriculum-edit-attestation
                >
                    <?= render_curriculum_attestation_form_options(
                        normalize_curriculum_attestation_form($editFormData['attestation_form'] ?? null)
                    ) ?>
                </select>
            </div>

            <div data-curriculum-edit-sem2-modes hidden>
                <div class="form__group form__group--checkbox">
                    <label class="checkbox-label">
                        <input
                            type="checkbox"
                            name="grading_mode_pass_2"
                            value="1"
                            data-curriculum-edit-grading-pass-2
                            <?= (($editFormData['grading_mode_2'] ?? '') === 'pass') ? ' checked' : '' ?>
                        >
                        2 семестр: зачёт (Зачтено / Не зачтено)
                    </label>
                </div>
                <div class="form__group">
                    <label for="edit_attestation_form_2">2 семестр: промежуточная аттестация</label>
                    <select
                        id="edit_attestation_form_2"
                        name="attestation_form_2"
                        data-curriculum-edit-attestation-2
                    >
                        <?= render_curriculum_attestation_form_options(
                            normalize_curriculum_attestation_form($editFormData['attestation_form_2'] ?? null)
                        ) ?>
                    </select>
                    <p class="text-muted form-hint">Например: 1 сем. — зачёт, 2 сем. — дифф. зачёт.</p>
                </div>
            </div>

            <div class="form__actions">
                <button type="submit" class="btn btn--primary">Сохранить</button>
                <button type="button" class="btn btn--ghost" data-curriculum-edit-close>Отмена</button>
            </div>
        </form>
    </div>
</div>

<div
    class="modal"
    data-curriculum-part-edit-modal
    <?= $openPartEditModal ? '' : 'hidden' ?>
>
    <div class="modal__backdrop" data-curriculum-part-edit-close></div>
    <div class="modal__dialog" role="dialog" aria-modal="true" aria-labelledby="curriculum-part-edit-title">
        <div class="modal__header">
            <h2 id="curriculum-part-edit-title">Редактировать раздел</h2>
            <button type="button" class="modal__close" data-curriculum-part-edit-close aria-label="Закрыть">&times;</button>
        </div>
        <form method="post" class="form" data-curriculum-part-edit-form>
            <?= csrf_field() ?>
            <input type="hidden" name="curriculum_action" value="update_part">
            <input type="hidden" name="item_id" value="<?= (int) $partFormData['item_id'] ?>" data-curriculum-part-edit-id>
            <input type="hidden" name="parent_item_id" value="<?= (int) $partFormData['parent_item_id'] ?>" data-curriculum-part-edit-parent>

            <div class="form__group">
                <label for="edit_part_subject_name">Название раздела</label>
                <input
                    type="text"
                    id="edit_part_subject_name"
                    name="subject_name"
                    required
                    list="subject_catalog_part_edit"
                    value="<?= e($partFormData['subject_name']) ?>"
                    data-curriculum-part-edit-subject
                >
                <datalist id="subject_catalog_part_edit">
                    <?php foreach ($subjectNames as $name): ?>
                    <option value="<?= e($name) ?>">
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div class="form__group">
                <label for="edit_part_semester">Семестр раздела</label>
                <select id="edit_part_semester" name="semester" data-curriculum-part-edit-semester>
                    <?= render_semester_options((string) ($partFormData['semester'] ?? '1')) ?>
                </select>
                <p class="form__hint">Раздел учитывается только в выбранном семестре (или в обоих).</p>
            </div>

            <div class="form__row">
                <div class="form__group">
                    <label for="edit_part_teacher_id">Преподаватель</label>
                    <select id="edit_part_teacher_id" name="teacher_id" data-curriculum-part-edit-teacher>
                        <option value="">— Не назначен —</option>
                        <?php foreach ($teachers as $teacher): ?>
                            <?php
                            if (!(int) $teacher['is_active']
                                && (int) $teacher['id'] !== (int) $partFormData['teacher_id']
                            ) {
                                continue;
                            }
                            ?>
                        <option
                            value="<?= (int) $teacher['id'] ?>"
                            <?= (int) $teacher['id'] === (int) $partFormData['teacher_id'] ? ' selected' : '' ?>
                        >
                            <?= e($teacher['full_name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form__group">
                    <label for="edit_part_teacher2_id">Второй преподаватель</label>
                    <select id="edit_part_teacher2_id" name="teacher2_id" data-curriculum-part-edit-teacher2>
                        <option value="">— Нет —</option>
                        <?php foreach ($teachers as $teacher): ?>
                            <?php
                            if (!(int) $teacher['is_active']
                                && (int) $teacher['id'] !== (int) ($partFormData['teacher2_id'] ?? 0)
                            ) {
                                continue;
                            }
                            ?>
                        <option
                            value="<?= (int) $teacher['id'] ?>"
                            <?= (int) $teacher['id'] === (int) ($partFormData['teacher2_id'] ?? 0) ? ' selected' : '' ?>
                        >
                            <?= e($teacher['full_name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form__group">
                <label for="edit_part_attestation_form">Промежуточная аттестация</label>
                <select
                    id="edit_part_attestation_form"
                    name="attestation_form"
                    data-curriculum-part-edit-attestation
                >
                    <?= render_curriculum_attestation_form_options(
                        normalize_curriculum_attestation_form($partFormData['attestation_form'] ?? null)
                    ) ?>
                </select>
                <p class="text-muted form-hint">По умолчанию у раздела ПА нет. Выберите форму, если ПА нужна по разделу.</p>
            </div>

            <div class="form__actions">
                <button type="submit" class="btn btn--primary">Сохранить</button>
                <button type="button" class="btn btn--ghost" data-curriculum-part-edit-close>Отмена</button>
            </div>
        </form>
    </div>
</div>

<?php if ($openEditModal || $openModuleModal || $openMdkModal || $openPracticeModal || $openPartEditModal): ?>
<script>document.body.classList.add('modal-open');</script>
<?php endif; ?>

<script>
(() => {
    document.querySelectorAll('[data-pm-add-toggle]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const wrap = btn.closest('.pm-tree__add');
            const panel = wrap && wrap.querySelector('.pm-tree__add-panel');
            if (!wrap || !panel) return;
            const open = wrap.classList.toggle('is-open');
            panel.hidden = !open;
            const isMdk = !!wrap.querySelector('[data-curriculum-mdk-add-form]');
            btn.textContent = open
                ? (isMdk ? 'Скрыть форму МДК' : 'Скрыть форму практики')
                : (isMdk ? 'Добавить МДК' : 'Добавить практику');
            if (open) {
                const input = panel.querySelector('input[name="component_title"]');
                if (input) input.focus();
            }
        });
    });

    // Не ставить btn.disabled в submit: Chrome может отменить отправку формы.
    const lockSubmit = (form, btnSel, label) => {
        form.addEventListener('submit', (event) => {
            if (form.dataset.submitting === '1') {
                event.preventDefault();
                return;
            }
            form.dataset.submitting = '1';
            const btn = form.querySelector(btnSel);
            if (btn) {
                btn.textContent = label;
                btn.setAttribute('aria-busy', 'true');
            }
        });
    };
    document.querySelectorAll('[data-curriculum-mdk-add-form]').forEach((form) => {
        lockSubmit(form, '[data-curriculum-mdk-add-submit]', 'Добавление…');
    });
    document.querySelectorAll('[data-curriculum-practice-add-form]').forEach((form) => {
        lockSubmit(form, '[data-curriculum-practice-add-submit]', 'Добавление…');
    });

    const added = document.querySelector('.pm-tree__item--added');
    if (added) {
        added.scrollIntoView({ block: 'center', behavior: 'smooth' });
    } else {
        const openModule = document.querySelector('.pm-tree__module[open]');
        if (openModule) {
            openModule.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        }
    }
})();
</script>

<?php require __DIR__ . '/../footer.php'; ?>
