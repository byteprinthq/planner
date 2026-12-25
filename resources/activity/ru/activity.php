<?php

// One sentence for every event the PHP code logs.
$work = [
    'work_planned' => 'Запланировал работы :name',
    'work_changed' => 'Изменил запланированные работы :name',
    'work_begin' => 'Начал запланированные работы :name',
    'work_off' => 'Отменил запланированные работы :name',
    'work_go' => 'Продолжил запланированные работы :name',
    'work_again' => 'Повторил шаг запланированных работ :name',
    'work_skip' => 'Пропустил шаг запланированных работ :name',
    'work_leave' => 'Продолжил запланированные работы :name без одного сервера',
];

return [
    'server' => ['planner' => $work + [
        'skip' => 'Пропустил следующий раз расписания :name',
        'unskip' => 'Вернул расписание :name к плану',
        'release' => 'Снова запустил стоявшее расписание :name',
        'moved' => 'Перенёс расписание :name с :from на :to',
    ]],
    'admin' => ['planner' => $work + [
        'spread_go' => 'Равномерно распределил расписания (:count)',
        'spread_back' => 'Отменил распределение расписаний (:count)',
    ]],
];
