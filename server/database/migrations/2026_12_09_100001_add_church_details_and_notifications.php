<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 1c: the church's details and logo, which levels it uses, when its first-run set-up finished; staff who must
 * choose a new password; and the bell (database notifications).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('churches', function (Blueprint $t) {
            $t->string('short_name', 40)->nullable();
            $t->string('address')->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('email')->nullable();
            $t->string('website')->nullable();
            $t->string('logo_path')->nullable();
            $t->boolean('uses_areas')->default(true);
            $t->boolean('uses_districts')->default(true);
            $t->timestamp('setup_completed_at')->nullable();
        });

        Schema::table('users', function (Blueprint $t) {
            $t->boolean('must_change_password')->default(false);
        });

        Schema::create('notifications', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->uuidMorphs('notifiable');
            $t->jsonb('data');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('must_change_password'));
        Schema::table('churches', fn (Blueprint $t) => $t->dropColumn(['short_name', 'address', 'phone', 'email', 'website', 'logo_path', 'uses_areas',
            'uses_districts', 'setup_completed_at']));
    }
};
