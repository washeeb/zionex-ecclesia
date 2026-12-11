<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The member app (part 11a): changes members ask for to their own details (or their children's) wait for the office
 * (owner 2026-12-11), and notifications on members' phones (standard Web Push).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_changes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('member_id')->index()->constrained()->cascadeOnDelete();
            $t->foreignUuid('member_account_id')->nullable()->index()->constrained()->nullOnDelete(); // who asked
            $t->text('changes'); // encrypted: field => new value (personal details)
            $t->string('status', 10)->default('pending')->index(); // pending | approved | declined | withdrawn
            $t->foreignUuid('decided_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('reason', 255)->nullable(); // why it was declined, shown to the member
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('push_subscriptions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('member_account_id')->index()->constrained()->cascadeOnDelete();
            $t->text('endpoint');
            $t->string('endpoint_hash', 64)->unique(); // the endpoint is long: its hash is what is looked up
            $t->string('public_key', 200);
            $t->string('auth_token', 100);
            $t->string('device', 255)->nullable();
            $t->timestamp('last_sent_at')->nullable();
            $t->timestamps();
        });

        Schema::create('web_push_keys', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->unique()->constrained()->restrictOnDelete();
            $t->string('public_key', 200);
            $t->text('private_key'); // encrypted with the app key
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_push_keys');
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('member_changes');
    }
};
