<?php

use App\Models\Church;
use App\Security\RoleCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ZionEX\Platform\Audit\Actor;

/**
 * Part 8a: projects and tasks (paid extra `projects`). A project belongs to a place, and may belong to one department
 * there (a ministry's programme). A member of staff leads it; tasks are given to staff, with a day they are due.
 * Progress updates are posted and never changed. Also adds the Projects coordinator role to churches set up before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->foreignUuid('department_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('number', 20);
            $t->string('name', 150);
            $t->string('kind', 12); // building | programme | outreach | other
            $t->text('description')->nullable();
            $t->foreignUuid('lead_id')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->string('status', 10); // planned | active | on_hold | done | cancelled
            $t->date('starts_on')->nullable();
            $t->date('due_on')->nullable();
            $t->date('finished_on')->nullable();
            $t->unsignedBigInteger('budget_minor')->nullable();
            $t->char('currency', 3);
            $t->string('cancel_reason', 255)->nullable();
            $t->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['church_id', 'number']);
            $t->index(['church_id', 'status']);
        });

        Schema::create('project_tasks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('project_id')->index()->constrained()->restrictOnDelete();
            $t->string('title', 200);
            $t->text('notes')->nullable();
            $t->foreignUuid('assignee_id')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->date('due_on')->nullable();
            $t->string('status', 8); // todo | doing | done | dropped
            $t->unsignedInteger('sort')->default(0);
            $t->timestamp('done_at')->nullable();
            $t->foreignUuid('done_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $t->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['assignee_id', 'status']);
        });

        Schema::create('project_updates', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('project_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('task_id')->nullable()->index()->constrained('project_tasks')->restrictOnDelete();
            $t->text('body');
            $t->foreignUuid('posted_by')->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        foreach (Church::query()->get() as $church) {
            RoleCatalog::seed(Actor::system($church->id, 'Update', 'cli'), $church);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_updates');
        Schema::dropIfExists('project_tasks');
        Schema::dropIfExists('projects');
    }
};
