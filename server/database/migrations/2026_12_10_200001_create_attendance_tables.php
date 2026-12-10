<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 2b: services and attendance. An assembly keeps its regular service times; each day's service is started from
 * one (or by hand), people are checked in by their member card's QR code or by name, and ushers' headcounts sit beside
 * the named check-ins. Children are checked into rooms with a pick-up code (on labels, on screen and by e-mail) and
 * collected only by someone with the code, checked against the photos of those allowed to collect them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $t) {
            $t->string('card_code', 24)->nullable()->unique(); // on the member card's QR code; a new one replaces a lost card
            $t->string('photo_path')->nullable();
            $t->string('allergies', 255)->nullable(); // printed on a child's label
            $t->string('care_notes', 1000)->nullable(); // for the children's room: needs, medicine, who to call
        });

        Schema::create('service_times', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->string('name', 100);
            $t->unsignedTinyInteger('weekday'); // 0 Sunday … 6 Saturday
            $t->string('starts_at', 5); // HH:MM
            $t->boolean('has_children')->default(false);
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('services', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('service_time_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('name', 100);
            $t->date('held_on');
            $t->string('starts_at', 5)->nullable();
            $t->boolean('has_children')->default(false);
            $t->string('status', 10)->default('open'); // open | closed
            $t->unsignedInteger('headcount_adults')->nullable();
            $t->unsignedInteger('headcount_children')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->foreignUuid('closed_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->foreignUuid('created_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['service_time_id', 'held_on']); // one service per regular time and day
            $t->index(['church_id', 'held_on']);
        });

        Schema::create('attendances', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('service_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('member_id')->index()->constrained()->restrictOnDelete();
            $t->string('how', 10); // card | name | children
            $t->timestamp('checked_in_at');
            $t->foreignUuid('checked_in_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamp('removed_at')->nullable(); // checked in by mistake: kept, marked
            $t->foreignUuid('removed_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['service_id', 'member_id']);
        });

        Schema::create('child_rooms', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->string('name', 100);
            $t->unsignedTinyInteger('min_age')->nullable();
            $t->unsignedTinyInteger('max_age')->nullable();
            $t->unsignedSmallInteger('capacity')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('child_collectors', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('child_id')->index()->constrained('members')->restrictOnDelete();
            $t->foreignUuid('collector_member_id')->nullable()->index()->constrained('members')->restrictOnDelete();
            $t->string('name', 150)->nullable(); // someone who is not a member
            $t->string('phone', 30)->nullable();
            $t->string('relationship', 50);
            $t->string('photo_path')->nullable();
            $t->timestamp('photo_agreed_at')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('child_checkins', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('service_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('child_id')->index()->constrained('members')->restrictOnDelete();
            $t->foreignUuid('room_id')->index()->constrained('child_rooms')->restrictOnDelete();
            $t->string('code', 8); // one per family visit: the parent's tag and each child's label carry it
            $t->foreignUuid('brought_by_member_id')->nullable()->index()->constrained('members')->restrictOnDelete();
            $t->string('brought_by_name', 150)->nullable();
            $t->timestamp('checked_in_at');
            $t->foreignUuid('checked_in_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->string('status', 10)->default('in'); // in | collected
            $t->timestamp('collected_at')->nullable();
            $t->foreignUuid('collected_by')->nullable()->index()->constrained('users')->restrictOnDelete(); // the member of staff
            $t->foreignUuid('collector_id')->nullable()->index()->constrained('child_collectors')->restrictOnDelete();
            $t->string('collector_name', 150)->nullable();
            $t->boolean('code_matched')->nullable();
            $t->unsignedSmallInteger('wrong_codes')->default(0);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['service_id', 'code']);
            $t->index(['church_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('child_checkins');
        Schema::dropIfExists('child_collectors');
        Schema::dropIfExists('child_rooms');
        Schema::dropIfExists('attendances');
        Schema::dropIfExists('services');
        Schema::dropIfExists('service_times');
        Schema::table('members', fn (Blueprint $t) => $t->dropColumn(['card_code', 'photo_path', 'allergies', 'care_notes']));
    }
};
