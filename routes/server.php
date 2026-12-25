<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Pterodactyl\Http\Middleware\Api\Admin\RequireSessionAuthentication;
use Planner\ServerController;

// /api/client/servers/{server}/extensions/planner. The panel lets every person of a server through: each action checks its own right.
Route::controller(ServerController::class)->group(function (): void {
    // Laravel counts every limit without a name in one counter for a person, across all extensions. So each kind of request has its own name here.
    Route::get('/', 'about');
    Route::get('/calendar', 'calendar');
    Route::get('/history', 'history');
    Route::post('/times', 'times')->middleware('throttle:120,1,planner-times');
    Route::post('/solve', 'solve')->middleware('throttle:60,1,planner-schedules');
    Route::get('/schedules', 'schedules');
    Route::post('/schedules', 'store')->middleware('throttle:60,1,planner-schedules');
    Route::get('/works', 'works');
    Route::post('/works', 'plan')->middleware('throttle:30,1,planner-works');
    // The address is a key that works from everywhere. A key of the panel, perhaps tied to one computer, must not get one.
    Route::match(['get', 'post', 'delete'], '/link', 'link')->middleware([RequireSessionAuthentication::class, 'throttle:30,1,planner-link']);
    Route::whereNumber(['schedule', 'work'])->group(function (): void {
        Route::put('/schedules/{schedule}', 'update')->middleware('throttle:60,1,planner-schedules');
        Route::delete('/schedules/{schedule}', 'destroy')->middleware('throttle:60,1,planner-schedules');
        Route::post('/schedules/{schedule}/{what}', 'act')->whereIn('what', ['on', 'skip', 'unskip', 'run', 'release'])->middleware('throttle:60,1,planner-schedules');
        Route::put('/works/{work}', 'change')->middleware('throttle:30,1,planner-works');
        Route::post('/works/{work}/{what}', 'steer')->whereIn('what', ['begin', 'off', 'go', 'again', 'skip', 'leave'])->middleware('throttle:30,1,planner-works');
    });
});
