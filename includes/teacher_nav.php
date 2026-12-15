<?php

declare(strict_types=1);

$currentTeacherTab = $currentTeacherTab ?? 'journal';
if (!empty($useAppShell) || !empty($useCuratorShell)) {
    return;
}
?>
<nav class="admin-tabs">
    <a href="<?= e(app_base_path()) ?>teacher/subjects.php"
       class="admin-tabs__item<?= $currentTeacherTab === 'subjects' ? ' admin-tabs__item--active' : '' ?>">
        Мои предметы
    </a>
    <a href="<?= e(app_base_path()) ?>teacher/ktp_constructor.php"
       class="admin-tabs__item<?= $currentTeacherTab === 'ktp_constructor' ? ' admin-tabs__item--active' : '' ?>">
        Конструктор КТП
    </a>
    <a href="<?= e(app_base_path()) ?>teacher/journal.php"
       class="admin-tabs__item<?= $currentTeacherTab === 'journal' ? ' admin-tabs__item--active' : '' ?>">
        Электронный журнал
    </a>
    <a href="<?= e(app_base_path()) ?>teacher/practice.php"
       class="admin-tabs__item<?= $currentTeacherTab === 'practice' ? ' admin-tabs__item--active' : '' ?>">
        Практика
    </a>
    <?php if (is_file(__DIR__ . '/../modules/manual_brs/bootstrap.php')): ?>
    <a href="<?= e(app_base_path()) ?>teacher/manual_brs.php"
       class="admin-tabs__item<?= $currentTeacherTab === 'manual_brs' ? ' admin-tabs__item--active' : '' ?>">
        Ручное БРС
    </a>
    <?php endif; ?>
    <a href="<?= e(app_base_path()) ?>teacher/digital_report.php"
       class="admin-tabs__item<?= $currentTeacherTab === 'digital_report' ? ' admin-tabs__item--active' : '' ?>">
        Цифровой отчёт
    </a>
    <a href="<?= e(app_base_path()) ?>teacher/testoria.php"
       class="admin-tabs__item<?= $currentTeacherTab === 'testoria' ? ' admin-tabs__item--active' : '' ?>"
       target="_blank"
       rel="noopener noreferrer">
        Тестория
    </a>
    <a href="<?= e(app_base_path()) ?>teacher/mindmap.php"
       class="admin-tabs__item<?= $currentTeacherTab === 'mindmap' ? ' admin-tabs__item--active' : '' ?>"
       target="_blank"
       rel="noopener noreferrer">
        Ментальные карты
    </a>
</nav>
