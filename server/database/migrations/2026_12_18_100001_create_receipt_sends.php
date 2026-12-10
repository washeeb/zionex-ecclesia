<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 7d: receipts and giving statements sent by SMS or e-mail. Each send waits in this queue until the scheduler
 * sends it, so a slow provider never holds up the person recording a gift. The text is written when it goes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_settings', function (Blueprint $t) {
            $t->boolean('receipt_sms')->default(false); // send each named gift's receipt by SMS by itself
            $t->boolean('receipt_email')->default(false);
        });

        Schema::create('receipt_sends', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->string('kind', 10); // gift | ticket | statement
            $t->foreignUuid('gift_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('registration_id')->nullable()->index()->constrained('event_registrations')->restrictOnDelete();
            $t->foreignUuid('member_id')->nullable()->index()->constrained()->restrictOnDelete(); // a statement's member
            $t->unsignedSmallInteger('year')->nullable(); // a statement's year
            $t->string('channel', 5); // sms | email
            $t->string('address', 150)->nullable();
            $t->string('status', 8)->default('queued'); // queued | sending | sent | failed
            $t->string('note', 255)->nullable(); // why it was skipped or failed
            $t->string('provider_ref', 100)->nullable();
            $t->foreignUuid('asked_by')->nullable()->index()->constrained('users')->restrictOnDelete(); // empty: sent by itself
            $t->timestamp('sent_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['status', 'created_at']);
            $t->index(['church_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_sends');
        Schema::table('finance_settings', fn (Blueprint $t) => $t->dropColumn(['receipt_sms', 'receipt_email']));
    }
};
