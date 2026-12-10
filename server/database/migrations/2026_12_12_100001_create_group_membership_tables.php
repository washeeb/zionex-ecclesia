<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Part 4: who is in each group and department (ministry), with their role there (leader, assistant, secretary or
 * member), and group meetings with who was present. Leaving keeps the row (left_on), so the history stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('group_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('group_id')->index()->constrained('church_groups')->restrictOnDelete();
            $t->foreignUuid('member_id')->index()->constrained()->restrictOnDelete();
            $t->string('role', 12)->default('member'); // leader | assistant | secretary | member
            $t->date('joined_on');
            $t->date('left_on')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });
        DB::statement('create unique index group_members_current on group_members (group_id, member_id) where left_on is null');

        Schema::create('department_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('department_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete(); // where they serve
            $t->foreignUuid('member_id')->index()->constrained()->restrictOnDelete();
            $t->string('role', 12)->default('member');
            $t->date('joined_on');
            $t->date('left_on')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });
        DB::statement('create unique index department_members_current on department_members (department_id, member_id) where left_on is null');

        Schema::create('group_meetings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('group_id')->index()->constrained('church_groups')->restrictOnDelete();
            $t->date('held_on');
            $t->string('topic', 200)->nullable();
            $t->unsignedInteger('visitors')->default(0);
            $t->foreignUuid('recorded_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['group_id', 'held_on']);
        });

        Schema::create('group_meeting_attendances', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('group_meeting_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('member_id')->index()->constrained()->restrictOnDelete();
            $t->unique(['group_meeting_id', 'member_id']);
        });
    }

    public function down(): void
    {
        foreach (['group_meeting_attendances', 'group_meetings', 'department_members', 'group_members'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
