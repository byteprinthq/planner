<?php

// One sentence for every event the PHP code logs.
$work = [
    'work_planned' => 'Arbeiten geplant: :name',
    'work_changed' => 'Geplante Arbeiten geändert: :name',
    'work_begin' => 'Geplante Arbeiten begonnen: :name',
    'work_off' => 'Geplante Arbeiten abgesagt: :name',
    'work_go' => 'Geplante Arbeiten fortgesetzt: :name',
    'work_again' => 'Schritt der geplanten Arbeiten noch einmal versucht: :name',
    'work_skip' => 'Schritt der geplanten Arbeiten ausgelassen: :name',
    'work_leave' => 'Geplante Arbeiten ohne einen Server fortgesetzt: :name',
];

return [
    'server' => ['planner' => $work + [
        'skip' => 'Nächstes Mal des Zeitplans :name ausgelassen',
        'unskip' => 'Zeitplan :name läuft wieder wie geplant',
        'release' => 'Zeitplan :name, der stillstand, wieder in Gang gebracht',
        'moved' => 'Zeitplan :name von :from auf :to verschoben',
    ]],
    'admin' => ['planner' => $work + [
        'spread_go' => 'Zeitpläne gleichmäßig verteilt (:count)',
        'spread_back' => 'Verteilung der Zeitpläne zurückgenommen (:count)',
    ]],
];
