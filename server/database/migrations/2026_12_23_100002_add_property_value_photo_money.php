<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Property (part 9): a working life for the book value, one photo, and links to the church accounts for what an item
 * cost (an expense) and what it was sold for (income). Moves between places are written to the item's history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $t) {
            $t->unsignedSmallInteger('life_years')->nullable(); // empty = its value is not written down
            $t->string('photo_path')->nullable();
            $t->foreignUuid('bought_entry_id')->nullable()->index()->constrained('finance_entries')->restrictOnDelete();
            $t->foreignUuid('sold_entry_id')->nullable()->index()->constrained('finance_entries')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $t) {
            $t->dropConstrainedForeignId('bought_entry_id');
            $t->dropConstrainedForeignId('sold_entry_id');
            $t->dropColumn(['life_years', 'photo_path']);
        });
    }
};
