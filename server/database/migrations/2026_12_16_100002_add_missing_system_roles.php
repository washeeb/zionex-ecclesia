<?php

use App\Models\Church;
use App\Security\RoleCatalog;
use Illuminate\Database\Migrations\Migration;
use ZionEX\Platform\Audit\Actor;

/** Part 7b adds the Finance approver role: give it to churches set up before it existed (roles they have stay as they are). */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Church::query()->get() as $church) {
            RoleCatalog::seed(Actor::system($church->id, 'Update', 'cli'), $church);
        }
    }

    public function down(): void {}
};
