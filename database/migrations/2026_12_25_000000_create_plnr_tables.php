<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Moments are whole seconds since 1970: no change of the clocks and no time zone of the panel touches them. */
return new class extends Migration
{
    public function up(): void
    {
        // A schedule of the panel that is meant in another time zone than the panel's. "cron" is what was written into the panel for it.
        Schema::create('plnr_times', function (Blueprint $table): void {
            $table->unsignedInteger('schedule_id')->primary();
            $table->json('at');
            $table->string('cron', 191);
            $table->foreign('schedule_id')->references('id')->on('schedules')->cascadeOnDelete();
        });
        // What the panel's schedules did. The panel itself only keeps when the last time was.
        Schema::create('plnr_runs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            // Without a foreign key: what happened stays when the schedule goes.
            $table->unsignedInteger('schedule_id');
            $table->string('name');
            $table->boolean('hand');
            $table->string('status', 10);
            $table->string('note', 20)->nullable();
            $table->string('detail', 300)->nullable();
            $table->json('log');
            $table->unsignedBigInteger('began_at');
            $table->unsignedBigInteger('ended_at')->nullable();
            $table->index(['server_id', 'began_at']);
            $table->index(['schedule_id', 'id']);
            $table->index('began_at');
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
        Schema::create('plnr_links', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('user_id');
            // 0: all servers, for administrators.
            $table->unsignedInteger('server_id');
            $table->char('hash', 64)->unique();
            $table->text('secret');
            $table->string('language', 10);
            $table->unsignedBigInteger('made_at');
            $table->unsignedBigInteger('used_at')->nullable();
            $table->unique(['user_id', 'server_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
        Schema::create('plnr_works', function (Blueprint $table): void {
            $table->id();
            // Set when people of a server planned it for that server. Null: an administrator did, for whatever is in plnr_parts.
            $table->unsignedInteger('server_id')->nullable();
            // It acts with the rights of this person.
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name');
            $table->string('title', 80);
            $table->string('about', 500)->nullable();
            $table->string('zone', 64);
            $table->unsignedBigInteger('start_at');
            $table->unsignedInteger('minutes');
            $table->json('tell');
            $table->mediumText('steps');
            // together: a step begins when all servers are through the one before. each: one server after the other.
            $table->string('pace', 10);
            $table->unsignedSmallInteger('at_once');
            $table->boolean('quiet');
            $table->string('status', 10);
            $table->string('note', 20)->nullable();
            $table->boolean('cancel');
            $table->json('told');
            $table->unsignedInteger('turn');
            $table->unsignedBigInteger('wake_at')->nullable();
            $table->unsignedBigInteger('began_at')->nullable();
            $table->unsignedBigInteger('ended_at')->nullable();
            $table->unsignedBigInteger('made_at');
            $table->index(['status', 'wake_at']);
            $table->index(['server_id', 'start_at']);
            $table->index('start_at');
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
        Schema::create('plnr_parts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('work_id');
            // Stays when the server is deleted, so that the work can say so.
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('node_id');
            $table->string('name');
            $table->string('status', 10);
            $table->unsignedSmallInteger('step');
            $table->string('note', 20)->nullable();
            // On the way back: the work was called off and the server is started again.
            $table->boolean('back');
            $table->json('data');
            $table->json('log');
            $table->unique(['work_id', 'server_id']);
            $table->index(['work_id', 'status', 'step']);
            $table->index('server_id');
            $table->foreign('work_id')->references('id')->on('plnr_works')->cascadeOnDelete();
        });
        // Schedules spread evenly, with the way back.
        Schema::create('plnr_spreads', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name');
            $table->json('wish');
            $table->json('sums');
            $table->string('status', 10);
            $table->unsignedBigInteger('made_at');
            $table->unsignedBigInteger('wake_at')->nullable();
            $table->index(['status', 'wake_at']);
        });
        Schema::create('plnr_moves', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('spread_id');
            $table->unsignedInteger('schedule_id');
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('node_id');
            $table->string('name');
            $table->json('was');
            $table->json('now');
            $table->string('status', 10);
            $table->index(['spread_id', 'status']);
            $table->index('schedule_id');
            $table->foreign('spread_id')->references('id')->on('plnr_spreads')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['moves', 'spreads', 'parts', 'works', 'links', 'runs', 'times'] as $table) {
            Schema::dropIfExists("plnr_$table");
        }
    }
};
