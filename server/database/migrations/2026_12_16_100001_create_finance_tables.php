<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 7b: church accounts (in the giving paid extra). Money accounts at each place (cash box, bank, mobile-money
 * wallet); a cash book of entries, posted and never changed (a mistake is reversed by an entry of the opposite
 * amount); expenses over a set amount wait for a second person; budgets; remittances from a place to a place above it.
 * Amounts are signed minor units: money into the account is above zero, money out below.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_settings', function (Blueprint $t) {
            $t->foreignUuid('church_id')->primary()->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('approval_over_minor')->default(0); // expenses above this wait for approval (0: every expense)
            $t->decimal('remit_percent', 5, 2)->nullable(); // share of a place's giving it sends up each month
            $t->string('remit_to', 12)->nullable(); // parent | district | area | head_office
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('finance_categories', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->string('name', 80);
            $t->string('kind', 8); // income | expense
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['church_id', 'kind', 'name']);
        });

        Schema::create('money_accounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->string('name', 80);
            $t->string('kind', 6); // cash | bank | momo
            $t->string('provider', 80)->nullable(); // the bank or mobile-money network
            $t->string('number_end', 8)->nullable(); // the last digits only, to tell accounts apart
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['unit_id', 'name']);
        });

        Schema::create('remittances', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('from_unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('to_unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->char('period', 7); // YYYY-MM the money is for
            $t->unsignedBigInteger('amount_minor');
            $t->char('currency', 3);
            $t->date('sent_on');
            $t->string('method', 8);
            $t->string('reference', 60)->nullable();
            $t->string('note', 255)->nullable();
            $t->string('status', 10)->default('sent'); // sent | received | withdrawn
            $t->foreignUuid('from_account_id')->index()->constrained('money_accounts')->restrictOnDelete();
            $t->foreignUuid('to_account_id')->nullable()->index()->constrained('money_accounts')->restrictOnDelete();
            $t->foreignUuid('sent_by')->index()->constrained('users')->restrictOnDelete();
            $t->foreignUuid('received_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamp('received_at')->nullable();
            $t->string('withdraw_reason', 255)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['church_id', 'period']);
        });

        Schema::create('finance_entries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('money_account_id')->index()->constrained('money_accounts')->restrictOnDelete();
            $t->string('kind', 12); // income | expense | giving | transfer | remit_out | remit_in
            $t->foreignUuid('category_id')->nullable()->index()->constrained('finance_categories')->restrictOnDelete();
            $t->bigInteger('amount_minor'); // into the account above zero, out below
            $t->char('currency', 3);
            $t->date('on');
            $t->string('party', 120)->nullable(); // who paid it or was paid
            $t->string('reference', 60)->nullable();
            $t->string('note', 255)->nullable();
            $t->string('status', 10)->default('posted'); // waiting | posted | rejected
            $t->uuid('pair_id')->nullable()->index(); // the two sides of a transfer
            $t->foreignUuid('remittance_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->uuid('reverses_id')->nullable()->unique();
            $t->foreignUuid('entered_by')->index()->constrained('users')->restrictOnDelete();
            $t->foreignUuid('decided_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('reject_reason', 255)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['church_id', 'on']);
            $t->index(['money_account_id', 'status']);
        });
        Schema::table('finance_entries', fn (Blueprint $t) => $t->foreign('reverses_id')->references('id')->on('finance_entries')->restrictOnDelete());

        Schema::create('budgets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->unsignedSmallInteger('year');
            $t->foreignUuid('category_id')->index()->constrained('finance_categories')->restrictOnDelete();
            $t->unsignedBigInteger('amount_minor');
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['unit_id', 'year', 'category_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budgets');
        Schema::dropIfExists('finance_entries');
        Schema::dropIfExists('remittances');
        Schema::dropIfExists('money_accounts');
        Schema::dropIfExists('finance_categories');
        Schema::dropIfExists('finance_settings');
    }
};
