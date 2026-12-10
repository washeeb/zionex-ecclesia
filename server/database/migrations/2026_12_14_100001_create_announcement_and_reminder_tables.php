<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 6b: notices (announcements) at a place, for the places under it; automatic reminders (rotas, events,
 * birthdays) the church switches on; messages the system writes for them have no writer, so who wrote a message
 * may be empty, and what made it is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->string('title', 150);
            $t->text('body');
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->boolean('pinned')->default(false);
            $t->string('status', 10)->default('draft'); // draft | published | withdrawn
            $t->timestamp('published_at')->nullable();
            $t->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['church_id', 'starts_on']);
        });

        Schema::create('message_reminders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->string('kind', 10); // rota | event | birthday
            $t->boolean('is_on')->default(false);
            $t->string('channel', 6)->default('sms');
            $t->unsignedSmallInteger('days_before')->default(1);
            $t->string('send_time', 5)->default('07:00');
            $t->text('body');
            $t->date('last_run_on')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['church_id', 'kind']);
        });

        Schema::table('messages', function (Blueprint $t) {
            $t->uuid('created_by')->nullable()->change();
            $t->string('made_by', 10)->default('person'); // person | rota | event | birthday
        });
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $t) => $t->dropColumn('made_by'));
        Schema::dropIfExists('message_reminders');
        Schema::dropIfExists('announcements');
    }
};
