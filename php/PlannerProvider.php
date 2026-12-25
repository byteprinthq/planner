<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Console\Scheduling\Schedule as Times;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Events\Extensions\ExtensionRemoving;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\Task;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class PlannerProvider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $say = fn (string $key): string => (string) trans("ext-planner::settings.$key");
        $this->registerPermissions($say('rights'), ['view' => $say('right_view'), 'work' => $say('right_work')]);
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), [
            Setting::make('people', 'people', true, ['boolean'])->field('toggle')->label($say('people'))->help($say('people_help')),
            Setting::make('links', 'links', true, ['boolean'])->field('toggle')->label($say('links'))->help($say('links_help')),
            Setting::make('full', 'full', 4, ['integer', 'between:1,500'])->field('number')->label($say('full'))->help($say('full_help')),
            Setting::make('days', 'days', 90, ['integer', 'between:1,365'])->field('number')->label($say('days'))->help($say('days_help')),
        ]));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower. The calendar address below is outside the extensions.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        $this->registerWebRoutes($this->extensionPath('routes', 'web.php'));
        $this->registerSchedule(function (Times $schedule): void {
            $schedule->call(Clock::tick(...))->everyMinute()->when(Clock::waits(...))->name('planner:clock')->withoutOverlapping(5);
            $schedule->call(History::tidy(...))->dailyAt('05:10')->name('planner:tidy')->withoutOverlapping(60);
        });

        // By name, so that neither model is loaded for a request that has nothing to do with schedules. None of it may ever stop the panel.
        Event::listen('eloquent.saving: '.Schedule::class, static function (Schedule $schedule): void {
            rescue(fn () => Timed::keep($schedule));
        });
        Event::listen('eloquent.updated: '.Schedule::class, static function (Schedule $schedule): void {
            rescue(fn () => Watch::schedule($schedule));
        });
        Event::listen('eloquent.updated: '.Task::class, static function (Task $task): void {
            rescue(fn () => Watch::task($task));
        });
        Event::listen(JobFailed::class, static function (JobFailed $event): void {
            rescue(fn () => Watch::job($event));
        });
        // The address of a calendar ends with the access of its person. When Planner is removed the panel takes its rights from the helpers
        // after the files are gone: then the table goes too, and there is nothing to weed.
        foreach (['saved', 'deleted'] as $what) {
            Event::listen("eloquent.$what: ".Subuser::class, static function (Subuser $subuser): void {
                class_exists(Links::class) && rescue(fn () => Links::weed($subuser->user_id, $subuser->server_id));
            });
        }
        Event::listen('eloquent.updated: '.Server::class, static function (Server $server): void {
            $server->wasChanged('owner_id') && rescue(fn () => Links::weed(null, $server->id));
        });
        Event::listen('eloquent.updated: '.User::class, static function (User $user): void {
            $user->wasChanged('root_admin') && rescue(fn () => Links::weed($user->id));
        });
        // The panel takes settings and rights back by itself, but not tables. The files are gone by then, so nothing of them is used here.
        // When the panel says it is removed, the files are gone already. What clears up is read before.
        Event::listen(static function (ExtensionRemoving $event): void {
            if ($event->manifest->id === 'planner') {
                foreach (glob(__DIR__.'/*.php') ?: [] as $file) {
                    class_exists(__NAMESPACE__.'\\'.basename($file, '.php'));
                }
            }
        });
        Event::listen(static function (ExtensionRemoved $event): void {
            if ($event->identifier === 'planner') {
                foreach (['moves', 'spreads', 'parts', 'works', 'links', 'runs', 'times'] as $table) {
                    Schema::dropIfExists("plnr_$table");
                }
                DB::table('migrations')->where('migration', 'like', '%_create_plnr_tables')->delete();
            }
        });
    }
}
