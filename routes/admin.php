<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Pterodactyl\Http\Middleware\Api\Admin\RequireSessionAuthentication;
use Planner\AdminController;

// /api/admin/extensions/planner: administrators only, the panel sees to it. Each action also asks for the right to look at or change servers.
Route::controller(AdminController::class)->group(function (): void {
    // Laravel counts every limit without a name in one counter for a person, across all extensions. So each kind of request has its own name here.
    Route::get('/about', 'about');
    Route::get('/month', 'month');
    Route::get('/day', 'day');
    Route::get('/hours', 'hours');
    Route::get('/conflicts', 'conflicts');
    Route::get('/troubles', 'troubles');
    Route::post('/release', 'release')->middleware('throttle:20,1,planner-release');
    Route::get('/servers', 'servers');
    Route::get('/works', 'works');
    Route::post('/works', 'plan')->middleware('throttle:60,1,planner-owner-works');
    Route::get('/spreads', 'spreads');
    Route::post('/spreads', 'prepare')->middleware('throttle:20,1,planner-spreads');
    // The address is a key that works from everywhere. A key of the panel, perhaps tied to one computer, must not get one.
    Route::match(['get', 'post', 'delete'], '/link', 'link')->middleware([RequireSessionAuthentication::class, 'throttle:30,1,planner-owner-link']);
    Route::whereNumber(['work', 'spread'])->group(function (): void {
        Route::get('/works/{work}', 'work');
        Route::put('/works/{work}', 'change')->middleware('throttle:60,1,planner-owner-works');
        Route::post('/works/{work}/{what}', 'steer')->whereIn('what', ['begin', 'off', 'go', 'again', 'skip', 'leave'])->middleware('throttle:60,1,planner-owner-works');
        Route::get('/spreads/{spread}', 'look');
        Route::post('/spreads/{spread}/{what}', 'carry')->whereIn('what', ['go', 'back'])->middleware('throttle:20,1,planner-spreads');
    });
});
