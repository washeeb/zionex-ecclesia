<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Part 2a: members and visitors (one record each, the journey stage says which), households, the member journey with
 * its milestones, consent records and visitor follow-ups. A member belongs to one assembly; they close (moved away,
 * died, left), never delete, and their personal details are erased on request (Act 843). Milestones and consent
 * records are only ever added to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journey_stages', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->string('key', 30)->nullable(); // starting stages keep their key (reports rely on it); a church's own have none
            $t->string('name');
            $t->unsignedSmallInteger('position');
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['church_id', 'key']);
        });

        Schema::create('households', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->string('name');
            $t->string('address', 500)->nullable();
            $t->string('phone', 30)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('household_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('household_role', 20)->nullable(); // head | spouse | child | relative | other
            $t->unsignedInteger('number');
            $t->string('first_name', 100);
            $t->string('last_name', 100);
            $t->string('other_names', 100)->nullable();
            $t->string('gender', 10)->nullable();
            $t->date('date_of_birth')->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('email')->nullable();
            $t->string('address', 500)->nullable();
            $t->string('occupation', 100)->nullable();
            $t->string('marital_status', 20)->nullable();
            $t->foreignUuid('journey_stage_id')->index()->constrained()->restrictOnDelete();
            $t->date('first_visit_on')->nullable();
            $t->string('invited_by', 150)->nullable();
            $t->string('status', 20)->default('active'); // active | moved_away | died | left | erased
            $t->date('status_on')->nullable();
            $t->timestamp('erased_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['church_id', 'number']);
            $t->index(['church_id', 'last_name', 'first_name']);
        });

        Schema::create('member_milestones', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('member_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('journey_stage_id')->index()->constrained()->restrictOnDelete();
            $t->date('reached_on');
            $t->foreignUuid('recorded_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('member_consents', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('member_id')->index()->constrained()->restrictOnDelete();
            $t->string('purpose', 30);
            $t->boolean('granted');
            $t->string('how', 20); // form | spoken | app | guardian
            $t->string('note', 500)->nullable();
            $t->foreignUuid('recorded_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamp('recorded_at');
        });

        Schema::create('follow_ups', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('member_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('assigned_to')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->string('kind', 20); // call | visit | message
            $t->date('due_on');
            $t->string('status', 10)->default('open'); // open | done | cancelled
            $t->text('outcome')->nullable();
            $t->timestamp('done_at')->nullable();
            $t->foreignUuid('done_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->foreignUuid('created_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['church_id', 'status', 'due_on']);
        });

        // Churches set up before this part get the starting journey stages (new churches get them at install). The
        // list is written out here, as it was on this day, so a later change to the app cannot change this step.
        $starting = [['first_timer', 'First-timer'], ['visitor', 'Visitor'], ['regular', 'Regular attender'], ['member', 'Member'],
            ['baptised', 'Baptised'], ['worker', 'Worker']];
        foreach (DB::table('churches')->pluck('id') as $church) {
            foreach ($starting as $i => [$key, $name]) {
                DB::table('journey_stages')->insertOrIgnore(['id' => (string) Str::uuid7(), 'church_id' => $church, 'key' => $key, 'name' => $name,
                    'position' => $i + 1, 'is_active' => true, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('follow_ups');
        Schema::dropIfExists('member_consents');
        Schema::dropIfExists('member_milestones');
        Schema::dropIfExists('members');
        Schema::dropIfExists('households');
        Schema::dropIfExists('journey_stages');
    }
};
