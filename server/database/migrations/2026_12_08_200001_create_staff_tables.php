<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff (people who sign in to the back office), their roles and where each role applies, and their passkeys.
 * Members are not staff: they come in part 2 and sign in to the member app later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('phone', 30)->nullable();
            $t->string('password');
            $t->boolean('is_active')->default(true);
            $t->string('signin_method', 20)->default('password'); // password | code (a code by message as the second step)
            $t->text('app_authentication_secret')->nullable(); // encrypted
            $t->text('app_authentication_recovery_codes')->nullable(); // encrypted, each hashed
            $t->rememberToken();
            $t->timestamp('last_signed_in_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('roles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->string('key', 40);
            $t->string('name');
            $t->jsonb('permissions');
            $t->string('scope', 12)->default('place'); // place | department | group: what the role is held for
            $t->unsignedSmallInteger('rank')->default(0); // top roles: support 100, super admin 90, owner 80
            $t->boolean('two_step_required')->default(false); // worked out from the permissions (RoleCatalog::needsTwoStep)
            $t->boolean('is_system')->default(false);
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['church_id', 'key']);
        });

        // A role applies at one place and everything under it (head office means the whole church), optionally for
        // one department there, or for one group.
        Schema::create('role_assignments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('role_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('department_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('group_id')->nullable()->index()->constrained('church_groups')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['user_id', 'role_id', 'unit_id', 'department_id', 'group_id'])->nullsNotDistinct();
        });

        Schema::create('passkeys', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('authenticatable_id')->index()->constrained('users', indexName: 'passkeys_authenticatable_fk')->cascadeOnDelete();
            $t->text('name');
            $t->text('credential_id');
            $t->json('data');
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passkeys');
        Schema::dropIfExists('role_assignments');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('users');
    }
};
