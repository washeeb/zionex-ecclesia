<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 7a: giving (a paid extra). Funds the church gives to; gifts (posted, never changed: a mistake is reversed by a
 * gift of the opposite amount); offering counts checked by a second person; pledges; the church's number series
 * (receipt numbers, taken under a row lock so two people never get the same one).
 * Money is in minor units of the church's currency.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('number_series', function (Blueprint $t) {
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->string('key', 20);
            $t->unsignedBigInteger('last')->default(0);
            $t->primary(['church_id', 'key']);
        });

        Schema::create('giving_funds', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->string('name', 80);
            $t->string('kind', 12); // tithe | offering | thanksgiving | seed | project | welfare | other
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['church_id', 'name']);
        });

        Schema::create('offering_counts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->date('counted_on');
            $t->string('service', 80)->nullable();
            $t->char('currency', 3);
            $t->jsonb('notes_coins')->nullable(); // {"20000": 3, "500": 12}: denomination in minor units => how many
            $t->jsonb('lines'); // [{"fund_id": "...", "amount_minor": 12300}]
            $t->unsignedBigInteger('total_minor')->default(0);
            $t->string('status', 10)->default('open'); // open | confirmed | cancelled
            $t->foreignUuid('counted_by')->index()->constrained('users')->restrictOnDelete();
            $t->foreignUuid('confirmed_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamp('confirmed_at')->nullable();
            $t->string('note', 255)->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['church_id', 'counted_on']);
        });

        Schema::create('pledges', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('member_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('fund_id')->index()->constrained('giving_funds')->restrictOnDelete();
            $t->unsignedBigInteger('amount_minor');
            $t->char('currency', 3);
            $t->date('pledged_on');
            $t->date('due_on')->nullable();
            $t->string('note', 255)->nullable();
            $t->string('status', 10)->default('open'); // open | cancelled
            $t->string('cancel_reason', 255)->nullable();
            $t->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('gifts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('member_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('giver_name', 120)->nullable(); // someone who is not a member (empty with no member: anonymous)
            $t->foreignUuid('fund_id')->index()->constrained('giving_funds')->restrictOnDelete();
            $t->bigInteger('amount_minor'); // below zero only on a reversal
            $t->char('currency', 3);
            $t->string('method', 8); // cash | momo | cheque | bank | card
            $t->string('reference', 60)->nullable();
            $t->date('given_on');
            $t->foreignUuid('count_id')->nullable()->index()->constrained('offering_counts')->restrictOnDelete();
            $t->foreignUuid('pledge_id')->nullable()->index()->constrained('pledges')->restrictOnDelete();
            $t->uuid('reverses_id')->nullable()->unique();
            $t->string('receipt_no', 20)->nullable();
            $t->string('note', 255)->nullable();
            $t->foreignUuid('recorded_by')->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['church_id', 'receipt_no']);
            $t->index(['church_id', 'given_on']);
        });
        // After the table exists: its own primary key is what a reversal points at.
        Schema::table('gifts', fn (Blueprint $t) => $t->foreign('reverses_id')->references('id')->on('gifts')->restrictOnDelete());
    }

    public function down(): void
    {
        Schema::dropIfExists('gifts');
        Schema::dropIfExists('pledges');
        Schema::dropIfExists('offering_counts');
        Schema::dropIfExists('giving_funds');
        Schema::dropIfExists('number_series');
    }
};
