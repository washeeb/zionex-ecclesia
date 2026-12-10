<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ZionEX back-office look (owner request 2026-12-09): each person's own settings (menu look, light or dark,
 * favourite pages, how their Church Portal is arranged), and problems reported from the back office.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->jsonb('office_prefs')->nullable();
        });

        Schema::create('problem_reports', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained();
            $t->foreignUuid('user_id')->index()->constrained();
            $t->text('message');
            $t->string('page', 500)->nullable();
            $t->string('browser', 500)->nullable();
            $t->string('screenshot_path')->nullable();
            $t->boolean('let_support_connect')->default(false);
            $t->timestamp('solved_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('problem_reports');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('office_prefs'));
    }
};
