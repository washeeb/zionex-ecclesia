<?php

use App\Models\Church;
use App\Security\RoleCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ZionEX\Platform\Audit\Actor;

/**
 * Part 10a: sermons and the live stream (paid extra `media`). Sermons belong to a place, may be in a series, and play
 * from a stream provider (YouTube, Cloudflare Stream or Mux) in the church's own pages. Live services are scheduled,
 * go live and end; a recording can become a sermon.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_settings', function (Blueprint $t) {
            $t->foreignUuid('church_id')->primary()->constrained()->restrictOnDelete();
            $t->boolean('public_pages')->default(false); // /watch and /sermons open to anyone
            $t->string('cloudflare_code', 60)->nullable(); // the customer-… part of the church's Cloudflare Stream address
            $t->string('intro', 500)->nullable(); // a line at the top of the public pages
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('sermon_series', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->string('name', 150);
            $t->string('description', 1000)->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['church_id', 'name']);
        });

        Schema::create('sermons', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete(); // where it was preached
            $t->foreignUuid('series_id')->nullable()->index()->constrained('sermon_series')->restrictOnDelete();
            $t->string('title', 200);
            $t->date('preached_on');
            $t->string('speaker', 120);
            $t->foreignUuid('speaker_member_id')->nullable()->index()->constrained('members')->restrictOnDelete();
            $t->string('scripture', 200)->nullable(); // John 3:16-21
            $t->string('summary', 1000)->nullable();
            $t->text('notes')->nullable();
            $t->string('video_provider', 12)->nullable(); // youtube | cloudflare | mux
            $t->string('video_ref', 120)->nullable();
            $t->boolean('is_published')->default(false);
            $t->timestamp('published_at')->nullable();
            $t->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['church_id', 'is_published', 'preached_on']);
        });

        Schema::create('live_streams', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('unit_id')->index()->constrained('church_units')->restrictOnDelete();
            $t->string('title', 200);
            $t->timestamp('starts_at');
            $t->string('provider', 12); // youtube | cloudflare | mux
            $t->string('source_ref', 120);
            $t->string('status', 10)->default('scheduled'); // scheduled | live | ended | cancelled
            $t->timestamp('went_live_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->foreignUuid('sermon_id')->nullable()->index()->constrained()->restrictOnDelete(); // its recording, kept as a sermon
            $t->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['church_id', 'status', 'starts_at']);
        });

        foreach (Church::query()->get() as $church) {
            $actor = Actor::system($church->id, 'Update', 'cli');
            RoleCatalog::seed($actor, $church);
            // The built-in roles get what parts 7 to 10a added to them in the catalogue (missed until now).
            RoleCatalog::grantNew($actor, $church, ['giving.view', 'giving.record', 'finance.view', 'finance.manage', 'finance.approve', 'projects.view',
                'projects.manage', 'inventory.view', 'inventory.manage', 'media.manage']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('live_streams');
        Schema::dropIfExists('sermons');
        Schema::dropIfExists('sermon_series');
        Schema::dropIfExists('media_settings');
    }
};
