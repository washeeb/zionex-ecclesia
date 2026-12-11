<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 9b: supplies and their stock (paid extra `inventory`). A supply (communion cups, envelopes, cleaning things)
 * is kept at a place, maybe in one department's care. Its stock is the sum of its moves: received, used, counted
 * (the difference a count found), sent to or arrived from another place, and reversals. Each move also carries
 * what it adds to or takes from the stock's value, at average cost. Moves are added, never changed or deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supply_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('department_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('name', 150);
            $t->string('measure', 30); // what it is counted in: packs, bottles, pieces, cartons
            $t->string('location', 120)->nullable();
            $t->unsignedInteger('low_at')->nullable(); // warn when stock falls to this or below
            $t->string('note', 255)->nullable();
            $t->boolean('is_active')->default(true);
            $t->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['unit_id', 'name']);
        });

        Schema::create('supply_moves', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('item_id')->index()->constrained('supply_items')->restrictOnDelete();
            $t->string('kind', 10); // received | used | counted | sent | arrived | reversal
            $t->integer('quantity'); // + into stock, - out of it
            $t->bigInteger('value_minor')->default(0); // what the stock is worth goes up or down by this (average cost)
            $t->date('on');
            $t->unsignedBigInteger('cost_minor')->nullable(); // what a delivery cost, all of it
            $t->char('currency', 3)->nullable();
            $t->string('party', 120)->nullable(); // supplier, or who used it / what for
            $t->string('reference', 60)->nullable();
            $t->string('note', 255)->nullable();
            $t->uuid('reverses_id')->nullable()->unique();
            $t->uuid('pair_id')->nullable()->index(); // the two sides of supplies sent from one place to another
            $t->foreignUuid('finance_entry_id')->nullable()->index()->constrained('finance_entries')->restrictOnDelete(); // its expense in the accounts
            $t->foreignUuid('by')->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['item_id', 'on']);
        });
        // A self-reference is added once the table (and its key) exists.
        Schema::table('supply_moves', fn (Blueprint $t) => $t->foreign('reverses_id')->references('id')->on('supply_moves')->restrictOnDelete());
    }

    public function down(): void
    {
        Schema::dropIfExists('supply_moves');
        Schema::dropIfExists('supply_items');
    }
};
