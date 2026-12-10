<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 8b: money for a project. A gift can be given towards a project, and a cash book income or expense can be for
 * one, so the project shows what was given and spent against its budget. A project can be offered on the public
 * giving page. Both paid extras (giving and projects) must be in the licence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', fn (Blueprint $t) => $t->boolean('give_online')->default(false));
        foreach (['gifts', 'finance_entries', 'online_payments'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->foreignUuid('project_id')->nullable()->index()->constrained()->restrictOnDelete());
        }
    }

    public function down(): void
    {
        foreach (['gifts', 'finance_entries', 'online_payments'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropConstrainedForeignId('project_id'));
        }
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn('give_online'));
    }
};
