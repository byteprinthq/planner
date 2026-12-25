<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Planner\Links;

// The limit has a name: without one Laravel would count it together with those of other extensions.
// /extensions/planner/calendar/<secret>.ics. A calendar program has no session, so nothing of one is made for it.
Route::get('/calendar/{secret}.ics', [Links::class, 'serve'])->where('secret', '[A-Za-z0-9]{48}')->withoutMiddleware('web')->middleware('throttle:60,1,planner-ics');
