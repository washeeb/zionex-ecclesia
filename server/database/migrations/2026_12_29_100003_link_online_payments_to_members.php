<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Giving and paying for tickets in the member app (part 11b): a payment started there names the member, so the gift
 * lands on their record (their giving history and statements) and only they can look up how it went.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_payments', fn (Blueprint $t) => $t->foreignUuid('member_id')->nullable()->index()->constrained()->restrictOnDelete());
    }

    public function down(): void
    {
        Schema::table('online_payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('member_id'));
    }
};
