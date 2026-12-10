<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 6a: messages to members by SMS and e-mail. The church's message settings (SMS provider, its keys encrypted),
 * saved wordings, messages with who they were meant for, one row per person they went to (with what the provider
 * said about delivery), and numbers and addresses that asked for no more messages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_settings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->unique()->constrained()->restrictOnDelete();
            $t->string('sms_provider', 12)->nullable(); // hubtel | arkesel | mnotify | twilio
            $t->string('sms_sender', 40)->nullable();
            $t->text('credentials')->nullable(); // encrypted
            $t->string('country_code', 4)->default('233');
            $t->string('audience_rule', 12)->default('not_refused'); // not_refused | agreed
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('message_templates', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->string('name', 100);
            $t->string('channel', 6); // sms | email
            $t->string('subject', 150)->nullable();
            $t->text('body');
            $t->boolean('is_active')->default(true);
            $t->foreignUuid('created_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('messages', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->string('channel', 6);
            $t->string('subject', 150)->nullable();
            $t->text('body');
            $t->jsonb('audience');
            $t->string('audience_label', 255);
            $t->string('status', 10)->default('scheduled'); // scheduled | sending | sent | failed | cancelled
            $t->timestamp('send_at');
            $t->string('provider', 12)->nullable();
            $t->timestamp('claimed_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->string('error', 500)->nullable();
            $t->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $t->foreignUuid('cancelled_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->string('cancel_reason', 255)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['status', 'send_at']);
        });

        Schema::create('message_recipients', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('message_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('member_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('address', 150)->nullable();
            $t->string('status', 10)->default('queued'); // queued | sent | delivered | failed | skipped
            $t->string('skip_reason', 12)->nullable(); // no_address | refused | not_agreed | opted_out | same_address
            $t->unsignedSmallInteger('parts')->default(1);
            $t->string('provider_ref', 100)->nullable()->index();
            $t->string('error', 255)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->timestamp('done_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['message_id', 'status']);
            $t->index(['status', 'sent_at']);
        });

        Schema::create('message_opt_outs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->string('channel', 6);
            $t->string('address', 150);
            $t->foreignUuid('member_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('how', 12); // by_hand | link
            $t->string('note', 255)->nullable();
            $t->foreignUuid('recorded_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->nullable();
            $t->unique(['church_id', 'channel', 'address']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_opt_outs');
        Schema::dropIfExists('message_recipients');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('message_templates');
        Schema::dropIfExists('message_settings');
    }
};
