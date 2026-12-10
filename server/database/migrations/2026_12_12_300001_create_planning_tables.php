<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 5b: service planning and ministry rotas.
 *  - songs: the church's song library.
 *  - service_plans: the plan for one service at an assembly on a day (of a regular service time, or a one-off), with
 *    its order of service in service_plan_items. Separate from `services` (attendance), which start at most a week ahead.
 *  - rotas: a duty at an assembly (ushers, sound desk, worship team), of a department or not, with its team
 *    (rota_members) and who serves on which day (rota_slots).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('songs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->string('title', 150);
            $t->string('author', 150)->nullable();
            $t->string('song_key', 10)->nullable();
            $t->string('language', 40)->nullable();
            $t->text('lyrics')->nullable();
            $t->string('notes', 255)->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('service_plans', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('service_time_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->date('held_on');
            $t->string('starts_at', 5)->nullable();
            $t->string('title', 100);
            $t->string('theme', 200)->nullable();
            $t->string('readings', 200)->nullable();
            $t->text('notes')->nullable();
            $t->string('status', 10)->default('draft'); // draft | ready
            $t->foreignUuid('created_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['service_time_id', 'held_on']);
            $t->index(['unit_id', 'held_on']);
        });

        Schema::create('service_plan_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('service_plan_id')->index()->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('kind', 12);
            $t->string('title', 150);
            $t->foreignUuid('song_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('member_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('led_by', 100)->nullable(); // a guest minister, a choir: someone who is not a member here
            $t->unsignedSmallInteger('minutes')->nullable();
            $t->string('notes', 255)->nullable();
            $t->timestamps();
        });

        Schema::create('rotas', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('department_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('name', 100);
            $t->unsignedTinyInteger('weekday')->nullable();
            $t->unsignedSmallInteger('per_day')->default(1);
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('rota_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('rota_id')->index()->constrained()->cascadeOnDelete();
            $t->foreignUuid('member_id')->index()->constrained()->restrictOnDelete();
            $t->timestamps();
            $t->unique(['rota_id', 'member_id']);
        });

        Schema::create('rota_slots', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('rota_id')->index()->constrained()->restrictOnDelete();
            $t->date('on');
            $t->foreignUuid('member_id')->index()->constrained()->restrictOnDelete();
            $t->string('duty', 60)->nullable();
            $t->string('status', 10)->default('asked'); // asked | confirmed | declined
            $t->foreignUuid('assigned_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['rota_id', 'on', 'member_id']);
            $t->index(['church_id', 'on']);
        });
    }

    public function down(): void
    {
        foreach (['rota_slots', 'rota_members', 'rotas', 'service_plan_items', 'service_plans', 'songs'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
