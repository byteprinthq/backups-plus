<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Times are kept as they are written: a timestamp column moves by an hour for the panel when the clocks change.
 *
 * Nothing here points at the panel's own tables with a foreign key: what belongs to a server has to outlive it, because its
 * backups do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bakplus_places', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->string('kind', 10);
            // Address, sign-in and the key of the encryption, itself encrypted with the key of the panel.
            $table->text('config');
            // Which nodes and eggs save here. Empty: all.
            $table->json('nodes')->nullable();
            $table->json('eggs')->nullable();
            // A second place where every backup is saved once more.
            $table->unsignedBigInteger('second_id')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->boolean('active')->default(true);
            $table->boolean('key_kept')->default(false);
            $table->timestamps();
        });
        // What one node saves at a place: a repository of its own with a key of its own, so that no node can read another's.
        Schema::create('bakplus_parts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('place_id');
            // Folder and key come from this number. It is never given out again.
            $table->unsignedInteger('number');
            // Nobody's when it was found at a storage of before, or when its node was deleted.
            $table->unsignedInteger('node_id')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->string('check_code', 40)->nullable();
            $table->dateTime('tried_at')->nullable();
            $table->string('try_code', 40)->nullable();
            $table->unique(['place_id', 'number']);
            $table->unique(['place_id', 'node_id']);
        });
        // What is agreed for one server, and how it stands. Stays when the server is deleted.
        Schema::create('bakplus_cares', function (Blueprint $table): void {
            $table->uuid('uuid')->primary();
            $table->string('name');
            $table->unsignedInteger('node_id');
            $table->json('plan')->nullable();
            $table->json('keep')->nullable();
            // New rules delete nothing before this, and then exactly the backups that were shown to the person who saved them.
            $table->dateTime('rules_from')->nullable();
            $table->json('goes')->nullable();
            $table->text('ignored')->nullable();
            $table->boolean('databases')->default(true);
            // Set by the owner of the panel for this server only.
            $table->json('limits')->nullable();
            $table->unsignedInteger('failures')->default(0);
            $table->string('failed_code', 40)->nullable();
            $table->dateTime('failed_at')->nullable();
            $table->dateTime('mailed_at')->nullable();
            $table->dateTime('good_at')->nullable();
            // The same for the second copies.
            $table->unsignedInteger('copy_failures')->default(0);
            $table->dateTime('copy_mailed_at')->nullable();
            $table->dateTime('next_at')->nullable()->index();
            $table->dateTime('looked_at')->nullable();
            $table->dateTime('gone_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::create('bakplus_backups', function (Blueprint $table): void {
            $table->id();
            // The server it belongs to now, and the one whose files it holds: another one after it was handed on.
            $table->uuid('uuid')->index();
            $table->uuid('host');
            $table->unsignedBigInteger('place_id');
            $table->unsignedBigInteger('part_id')->index();
            $table->string('snapshot', 64);
            $table->string('kind', 10);
            $table->string('note', 200)->nullable();
            $table->string('person', 191)->nullable();
            $table->unsignedBigInteger('files')->default(0);
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedBigInteger('added')->default(0);
            $table->json('databases')->nullable();
            // False when something that belongs into it is missing, and then what: files, how many, and databases with the reason.
            $table->boolean('whole')->default(true);
            $table->json('lacks')->nullable();
            // Half files of the program on the node, which it never saves.
            $table->json('skipped')->nullable();
            // Things a person should know about it, as codes.
            $table->json('remarks')->nullable();
            $table->boolean('locked')->default(false);
            // Found at a storage without knowing what a person wanted with it: locked until one decides.
            $table->boolean('found')->default(false);
            $table->dateTime('made_at')->index();
            // The same once more at the second place.
            $table->unsignedBigInteger('second_place_id')->nullable();
            $table->unsignedBigInteger('second_part_id')->nullable()->index();
            $table->string('second_snapshot', 64)->nullable();
            $table->string('second_code', 40)->nullable();
            // Looked for and not found at its place.
            $table->dateTime('missing_at')->nullable();
            $table->unique(['part_id', 'snapshot']);
        });
        Schema::create('bakplus_space', function (Blueprint $table): void {
            $table->uuid('host');
            $table->unsignedBigInteger('part_id');
            $table->unsignedBigInteger('bytes');
            $table->primary(['host', 'part_id']);
        });
        Schema::create('bakplus_runs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable()->index();
            $table->unsignedInteger('node_id')->index();
            $table->unsignedBigInteger('place_id')->nullable();
            $table->string('kind', 12);
            $table->string('status', 10)->index();
            $table->string('step', 20)->default('begin');
            $table->json('data');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('job', 40)->nullable();
            $table->unsignedTinyInteger('percent')->nullable();
            $table->string('now', 300)->nullable();
            $table->boolean('stopping')->default(false);
            // The game was told to stop writing and not yet told to go on.
            $table->boolean('hushed')->default(false);
            $table->string('code', 40)->nullable();
            $table->string('detail', 300)->nullable();
            $table->unsignedTinyInteger('tries')->default(0);
            // How often the present step was begun without coming to its end.
            $table->unsignedTinyInteger('starts')->default(0);
            $table->dateTime('beat_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['runs', 'space', 'backups', 'cares', 'parts', 'places'] as $table) {
            Schema::dropIfExists("bakplus_$table");
        }
    }
};
