<?php

declare(strict_types=1);

$currentEducatorTab = $currentEducatorTab ?? 'summary';
if (!empty($useAppShell) || !empty($useCuratorShell)) {
    return;
}
?>
<nav class="admin-tabs">
    <a href="attendance.php"
       class="admin-tabs__item<?= $currentEducatorTab === 'summary' ? ' admin-tabs__item--active' : '' ?>">
        Сводка по пропускам
    </a>
    <a href="absence_rating.php"
       class="admin-tabs__item<?= $currentEducatorTab === 'absence_rating' ? ' admin-tabs__item--active' : '' ?>">
        Рейтинг по пропускам
    </a>
    <a href="group_attendance.php"
       class="admin-tabs__item<?= $currentEducatorTab === 'group_attendance' ? ' admin-tabs__item--active' : '' ?>">
        Пропуски
    </a>
    <a href="daily_attendance.php"
       class="admin-tabs__item<?= $currentEducatorTab === 'daily_attendance' ? ' admin-tabs__item--active' : '' ?>">
        Пропуски по дням
    </a>
    <a href="weekday_attendance.php"
       class="admin-tabs__item<?= $currentEducatorTab === 'weekday_attendance' ? ' admin-tabs__item--active' : '' ?>">
        Поиск пропусков
    </a>
    <a href="all_students.php"
       class="admin-tabs__item<?= $currentEducatorTab === 'all_students' ? ' admin-tabs__item--active' : '' ?>">
        Студенты
    </a>
    <a href="activities.php"
       class="admin-tabs__item<?= $currentEducatorTab === 'activities' ? ' admin-tabs__item--active' : '' ?>">
        Занятость студентов
    </a>
    <a href="sanctions.php"
       class="admin-tabs__item<?= $currentEducatorTab === 'sanctions' ? ' admin-tabs__item--active' : '' ?>">
        Взыскания
    </a>
    <a href="curator_reports.php"
       class="admin-tabs__item<?= $currentEducatorTab === 'curator_reports' ? ' admin-tabs__item--active' : '' ?>">
        Отчёты кураторов
    </a>
</nav>
