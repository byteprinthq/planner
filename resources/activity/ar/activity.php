<?php

// One sentence for every event the PHP code logs.
$work = [
    'work_planned' => 'خطط للعمل :name',
    'work_changed' => 'عدّل العمل المخطَّط له :name',
    'work_begin' => 'بدأ العمل المخطَّط له :name',
    'work_off' => 'ألغى العمل المخطَّط له :name',
    'work_go' => 'تابع العمل المخطَّط له :name',
    'work_again' => 'أعاد محاولة خطوة من العمل المخطَّط له :name',
    'work_skip' => 'ترك خطوة من العمل المخطَّط له :name',
    'work_leave' => 'تابع العمل المخطَّط له :name من دون أحد الخوادم',
];

return [
    'server' => ['planner' => $work + [
        'skip' => 'ترك المرة القادمة للجدول :name',
        'unskip' => 'أعاد الجدول :name إلى مواعيده',
        'release' => 'أعاد الجدول المتوقف :name إلى العمل',
        'moved' => 'نقل الجدول :name من :from إلى :to',
    ]],
    'admin' => ['planner' => $work + [
        'spread_go' => 'وزّع الجداول بالتساوي (:count)',
        'spread_back' => 'تراجع عن توزيع الجداول (:count)',
    ]],
];
