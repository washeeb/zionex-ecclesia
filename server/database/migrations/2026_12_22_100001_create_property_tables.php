<?php

use App\Models\Church;
use App\Security\RoleCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ZionEX\Platform\Audit\Actor;

/**
 * Part 9a: the property register (paid extra `inventory`). Church property and equipment at a place, maybe in one
 * department's care; a member of staff who keeps each item; loans out and back; repairs; letting an item go (sold,
 * given away, scrapped, lost or stolen). Its history is written as it happens and never changed. Also adds the
 * Property officer role to churches set up before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('department_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('number', 20);
            $t->string('name', 150);
            $t->string('kind', 12);
            $t->text('description')->nullable();
            $t->string('serial_no', 80)->nullable();
            $t->string('location', 120)->nullable(); // where it is kept: "Main hall", "Store room"
            $t->foreignUuid('keeper_id')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->date('bought_on')->nullable();
            $t->unsignedBigInteger('cost_minor')->nullable();
            $t->char('currency', 3);
            $t->string('supplier', 120)->nullable();
            $t->string('condition', 8); // good | fair | poor | broken
            $t->string('status', 10); // in_use | on_loan | in_repair | disposed
            $t->date('disposed_on')->nullable();
            $t->string('disposed_how', 10)->nullable(); // sold | given | scrapped | lost | stolen
            $t->unsignedBigInteger('disposed_for_minor')->nullable();
            $t->string('disposed_reason', 255)->nullable();
            $t->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['church_id', 'number']);
            $t->index(['church_id', 'status']);
        });

        Schema::create('asset_loans', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('asset_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('member_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('borrower_name', 120)->nullable(); // someone who is not a member, or a group or another church
            $t->string('phone', 30)->nullable();
            $t->date('out_on');
            $t->date('due_on')->nullable();
            $t->date('returned_on')->nullable();
            $t->string('returned_condition', 8)->nullable();
            $t->string('note', 255)->nullable();
            $t->foreignUuid('lent_by')->index()->constrained('users')->restrictOnDelete();
            $t->foreignUuid('received_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('asset_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('asset_id')->index()->constrained()->restrictOnDelete();
            $t->string('what', 16); // added | changed | kept_by | condition | lent | returned | repair | repaired | disposed
            $t->string('note', 255);
            $t->foreignUuid('by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at');
        });

        foreach (Church::query()->get() as $church) {
            RoleCatalog::seed(Actor::system($church->id, 'Update', 'cli'), $church);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_events');
        Schema::dropIfExists('asset_loans');
        Schema::dropIfExists('assets');
    }
};
