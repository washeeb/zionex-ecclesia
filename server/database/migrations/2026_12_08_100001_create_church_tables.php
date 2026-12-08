<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The church (or denomination) this installation serves, its structure (head office, areas, districts, assemblies),
 * and the installation's own records: its id and its licence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('churches', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->char('currency', 3)->default('GHS');
            $t->string('timezone', 40)->default('Africa/Accra');
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('church_units', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->uuid('parent_id')->nullable()->index();
            $t->string('level', 20); // head_office | area | district | assembly
            $t->string('name');
            $t->string('code', 20);
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['church_id', 'code']);
        });

        // A place points to the place above it. Added after the table exists: PostgreSQL needs the primary key first.
        Schema::table('church_units', function (Blueprint $t) {
            $t->foreign('parent_id')->references('id')->on('church_units')->restrictOnDelete();
        });

        Schema::create('system_meta', function (Blueprint $t) {
            $t->string('key', 60)->primary();
            $t->text('value')->nullable();
            $t->timestamp('updated_at')->nullable();
        });

        Schema::create('licenses', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('license_id')->index(); // the id inside the key
            $t->text('license_key');
            $t->boolean('is_current')->default(true);
            $t->timestamp('activated_at');
            $t->uuid('activated_by')->nullable()->index();
            $t->timestamp('revoked_at')->nullable();
            $t->string('checkin_status', 20)->nullable();
            $t->string('checkin_message')->nullable();
            $t->timestamp('last_checkin_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('licenses');
        Schema::dropIfExists('system_meta');
        Schema::dropIfExists('church_units');
        Schema::dropIfExists('churches');
    }
};
