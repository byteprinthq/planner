<?php

// One sentence for every event the PHP code logs.
$work = [
    'work_planned' => 'A prévu les travaux :name',
    'work_changed' => 'A modifié les travaux prévus :name',
    'work_begin' => 'A commencé les travaux prévus :name',
    'work_off' => 'A annulé les travaux prévus :name',
    'work_go' => 'A continué les travaux prévus :name',
    'work_again' => 'A réessayé une étape des travaux prévus :name',
    'work_skip' => 'A sauté une étape des travaux prévus :name',
    'work_leave' => 'A continué les travaux prévus :name sans un serveur',
];

return [
    'server' => ['planner' => $work + [
        'skip' => 'A sauté la prochaine fois de la planification :name',
        'unskip' => 'A remis la planification :name comme prévu',
        'release' => "A relancé la planification :name, qui était à l'arrêt",
        'moved' => 'A déplacé la planification :name de :from à :to',
    ]],
    'admin' => ['planner' => $work + [
        'spread_go' => 'A réparti les planifications également (:count)',
        'spread_back' => 'A annulé la répartition des planifications (:count)',
    ]],
];
