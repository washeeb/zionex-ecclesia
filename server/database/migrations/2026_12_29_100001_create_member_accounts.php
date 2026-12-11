<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The member app (part 11a, owner 2026-12-11): a member's own sign-in, apart from staff. Anyone on the register whose
 * phone or e-mail is on their record can sign in (a code by SMS, a link by e-mail, a passkey, or a password they
 * choose); the account is made at the first sign-in. Member passkeys have their own table, so a member's passkey can
 * never open the back office.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_accounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('member_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('password')->nullable();
            $t->rememberToken();
            $t->timestamp('last_signed_in_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('member_passkeys', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('member_account_id')->index()->constrained()->cascadeOnDelete();
            $t->text('name');
            $t->text('credential_id');
            $t->json('data');
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
            $t->index('credential_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_passkeys');
        Schema::dropIfExists('member_accounts');
    }
};
