<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 5a: events and registration. An event at a place, with ticket types (free, or a price in minor units of the
 * church's currency), a capacity and an optional waiting list. A registration takes seats on one ticket type; a paid
 * one is marked paid at the desk (cash or a mobile-money reference) and gets a receipt number. Check-in by the
 * registration's code or by name. Registrations are kept when cancelled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->string('title', 150);
            $t->text('description')->nullable();
            $t->string('venue', 200)->nullable();
            $t->timestamp('starts_at');
            $t->timestamp('ends_at')->nullable();
            $t->string('status', 10)->default('draft'); // draft | published | cancelled
            $t->boolean('registration')->default(false);
            $t->unsignedInteger('capacity')->nullable();
            $t->boolean('waitlist')->default(false);
            $t->timestamp('registration_closes_at')->nullable();
            $t->foreignUuid('created_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->string('cancel_reason', 255)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['church_id', 'starts_at']);
        });

        Schema::create('event_tickets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('event_id')->index()->constrained()->restrictOnDelete();
            $t->string('name', 100);
            $t->unsignedBigInteger('price_minor')->default(0);
            $t->char('currency', 3);
            $t->unsignedInteger('capacity')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('event_registrations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('event_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('ticket_id')->index()->constrained('event_tickets')->restrictOnDelete();
            $t->unsignedInteger('number');
            $t->string('code', 8);
            $t->foreignUuid('member_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('name', 150)->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('email', 150)->nullable();
            $t->unsignedSmallInteger('seats')->default(1);
            $t->string('status', 10); // confirmed | waiting | cancelled
            $t->unsignedBigInteger('amount_minor')->default(0);
            $t->char('currency', 3);
            $t->string('paid_by', 10)->nullable(); // cash | momo | other
            $t->string('payment_ref', 100)->nullable();
            $t->string('receipt_no', 20)->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->foreignUuid('paid_recorded_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamp('refunded_at')->nullable();
            $t->timestamp('checked_in_at')->nullable();
            $t->foreignUuid('checked_in_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->foreignUuid('registered_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamp('cancelled_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['event_id', 'number']);
            $t->unique(['event_id', 'code']);
            $t->unique(['church_id', 'receipt_no']);
            $t->index(['event_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['event_registrations', 'event_tickets', 'events'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
