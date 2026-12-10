<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 7c: paying online (in the giving paid extra). The church picks one provider: Hubtel, Paystack, Flutterwave or
 * its own gateway. A payment is recorded as a gift (or an event ticket paid) only after Zoe has asked the provider
 * itself and the amount and currency match; the giver's return to the site and the provider's notice only start
 * that check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_settings', function (Blueprint $t) {
            $t->foreignUuid('church_id')->primary()->constrained()->restrictOnDelete();
            $t->string('provider', 12)->nullable(); // hubtel | paystack | flutterwave | custom
            $t->text('credentials')->nullable(); // encrypted; never shown back
            $t->boolean('giving_open')->default(false); // the public giving page takes gifts
            $t->boolean('events_open')->default(false); // pay links for event tickets
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('online_payments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->string('purpose', 8); // gift | event
            $t->foreignUuid('unit_id')->nullable()->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('fund_id')->nullable()->index()->constrained('giving_funds')->restrictOnDelete();
            $t->foreignUuid('registration_id')->nullable()->index()->constrained('event_registrations')->restrictOnDelete();
            $t->string('name', 120)->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('email', 150)->nullable();
            $t->unsignedBigInteger('amount_minor');
            $t->char('currency', 3);
            $t->string('provider', 12);
            $t->string('reference', 32)->unique(); // ours, sent to the provider
            $t->string('provider_ref', 100)->nullable();
            $t->string('channel', 10)->nullable(); // momo | card | bank, as the provider reports it
            $t->text('checkout_url')->nullable();
            $t->string('status', 10)->default('pending'); // pending | paid | failed | mismatch | expired
            $t->string('status_note', 255)->nullable();
            $t->foreignUuid('gift_id')->nullable()->index()->constrained('gifts')->restrictOnDelete();
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['church_id', 'status']);
        });

        // A gift paid online is recorded by Zoe itself, not by a member of staff.
        Schema::table('gifts', fn (Blueprint $t) => $t->foreignUuid('recorded_by')->nullable()->change());
    }

    public function down(): void
    {
        Schema::dropIfExists('online_payments');
        Schema::dropIfExists('payment_settings');
    }
};
