<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Prayer requests a member sent from the member app (part 11c): only those show in the member's own list. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prayer_requests', function (Blueprint $t) {
            $t->boolean('from_app')->default(false);
            $t->index(['member_id', 'from_app']);
        });
    }

    public function down(): void
    {
        Schema::table('prayer_requests', function (Blueprint $t) {
            $t->dropIndex(['member_id', 'from_app']);
            $t->dropColumn('from_app');
        });
    }
};
