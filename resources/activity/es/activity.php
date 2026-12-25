<?php

// One sentence for every event the PHP code logs.
$work = [
    'work_planned' => 'Planeó el trabajo :name',
    'work_changed' => 'Cambió el trabajo previsto :name',
    'work_begin' => 'Empezó el trabajo previsto :name',
    'work_off' => 'Canceló el trabajo previsto :name',
    'work_go' => 'Siguió con el trabajo previsto :name',
    'work_again' => 'Repitió un paso del trabajo previsto :name',
    'work_skip' => 'Omitió un paso del trabajo previsto :name',
    'work_leave' => 'Siguió con el trabajo previsto :name sin un servidor',
];

return [
    'server' => ['planner' => $work + [
        'skip' => 'Omitió la próxima vez de la tarea :name',
        'unskip' => 'Dejó la tarea :name como estaba prevista',
        'release' => 'Puso en marcha la tarea :name, que estaba parada',
        'moved' => 'Movió la tarea :name de :from a :to',
    ]],
    'admin' => ['planner' => $work + [
        'spread_go' => 'Repartió las tareas por igual (:count)',
        'spread_back' => 'Deshizo el reparto de tareas (:count)',
    ]],
];
