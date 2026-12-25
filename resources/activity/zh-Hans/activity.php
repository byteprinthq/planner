<?php

// One sentence for every event the PHP code logs.
$work = [
    'work_planned' => '计划了维护 :name',
    'work_changed' => '更改了计划维护 :name',
    'work_begin' => '开始了计划维护 :name',
    'work_off' => '取消了计划维护 :name',
    'work_go' => '继续了计划维护 :name',
    'work_again' => '重试了计划维护 :name 的一个步骤',
    'work_skip' => '跳过了计划维护 :name 的一个步骤',
    'work_leave' => '在不含某台服务器的情况下继续了计划维护 :name',
];

return [
    'server' => ['planner' => $work + [
        'skip' => '跳过了计划任务 :name 的下一次运行',
        'unskip' => '让计划任务 :name 恢复按计划运行',
        'release' => '让停滞的计划任务 :name 重新运行',
        'moved' => '把计划任务 :name 从 :from 移到 :to',
    ]],
    'admin' => ['planner' => $work + [
        'spread_go' => '均匀分布了计划任务（:count）',
        'spread_back' => '撤销了计划任务的分布（:count）',
    ]],
];
