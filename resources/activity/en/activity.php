<?php

// One sentence for every event the PHP code logs.
$work = [
    'work_planned' => 'Planned the work :name',
    'work_changed' => 'Changed the planned work :name',
    'work_begin' => 'Began the planned work :name',
    'work_off' => 'Called off the planned work :name',
    'work_go' => 'Went on with the planned work :name',
    'work_again' => 'Tried the step of the planned work :name again',
    'work_skip' => 'Left out a step of the planned work :name',
    'work_leave' => 'Went on with the planned work :name without a server',
];

return [
    'server' => ['planner' => $work + [
        'skip' => 'Left out the next time of the schedule :name',
        'unskip' => 'Let the schedule :name run again as planned',
        'release' => 'Freed the schedule :name, which stood still',
        'moved' => 'Moved the schedule :name from :from to :to',
    ]],
    'admin' => ['planner' => $work + [
        'spread_go' => 'Spread schedules evenly (:count)',
        'spread_back' => 'Took the spreading of schedules back (:count)',
    ]],
];
