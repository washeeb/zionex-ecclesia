<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 3: pastoral care and prayer requests. A care case is raised for someone (a member, or a named person) at an
 * assembly, taken by the care team there and given to carers, who log visits and calls. A prayer request is recorded
 * with how widely it may be shared and sent to prayer chains, whose members say when they prayed; answered prayers keep
 * a testimony. What people said (summaries, notes, requests, testimonies, names of non-members) is encrypted in the
 * database, kept out of the audit trail and out of the outbox; every reading of it is written to the audit trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('care_cases', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->unsignedInteger('number');
            $t->foreignUuid('member_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->text('person_name')->nullable(); // encrypted: someone who is not a member
            $t->text('person_phone')->nullable(); // encrypted
            $t->string('kind', 20);
            $t->text('summary'); // encrypted
            $t->boolean('confidential')->default(false); // only the carers and who raised it
            $t->boolean('urgent')->default(false);
            $t->string('status', 10)->default('open'); // open | closed
            $t->date('next_contact_on')->nullable();
            $t->text('outcome')->nullable(); // encrypted, when closed
            $t->foreignUuid('raised_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamp('closed_at')->nullable();
            $t->foreignUuid('closed_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['church_id', 'number']);
            $t->index(['church_id', 'status']);
        });

        Schema::create('care_carers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('care_case_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('user_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('assigned_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamp('removed_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('care_notes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('care_case_id')->index()->constrained()->restrictOnDelete();
            $t->string('kind', 20); // visit | call | hospital | message | meeting | note
            $t->date('happened_on');
            $t->text('body'); // encrypted; only ever added to
            $t->foreignUuid('written_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('prayer_chains', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->string('name', 100);
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('prayer_chain_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('prayer_chain_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('user_id')->index()->constrained()->restrictOnDelete();
            $t->timestamp('created_at')->nullable();
            $t->unique(['prayer_chain_id', 'user_id']);
        });

        Schema::create('prayer_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('member_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->text('person_name')->nullable(); // encrypted
            $t->boolean('anonymous')->default(false); // the chain does not see who asked
            $t->text('request'); // encrypted
            $t->string('sharing', 10); // pastors | chain | church
            $t->foreignUuid('prayer_chain_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('status', 10)->default('open'); // open | answered | closed
            $t->text('testimony')->nullable(); // encrypted
            $t->timestamp('answered_at')->nullable();
            $t->foreignUuid('received_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->foreignUuid('care_case_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['church_id', 'status']);
        });

        Schema::create('prayer_marks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('prayer_request_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('user_id')->index()->constrained()->restrictOnDelete();
            $t->timestamp('prayed_at');
            $t->unique(['prayer_request_id', 'user_id']);
        });
    }

    public function down(): void
    {
        foreach (['prayer_marks', 'prayer_requests', 'prayer_chain_members', 'prayer_chains', 'care_notes', 'care_carers', 'care_cases'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
