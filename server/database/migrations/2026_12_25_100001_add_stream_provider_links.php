<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zoe sets up live streams with the church's provider itself (part 10b): the provider and its keys (encrypted, never
 * shown back, never in the audit trail), and on each live service the provider's stream and where to send the video.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_settings', function (Blueprint $t) {
            $t->string('stream_provider', 12)->nullable(); // cloudflare | mux | youtube: Zoe creates streams there
            $t->text('credentials')->nullable(); // encrypted keys; for YouTube the church's Google client and its refresh token
            $t->string('youtube_privacy', 10)->default('public'); // public | unlisted
        });
        Schema::table('live_streams', function (Blueprint $t) {
            $t->boolean('made_by_zoe')->default(false);
            $t->string('provider_stream_id', 120)->nullable(); // Cloudflare live input, Mux live stream, YouTube stream
            $t->string('ingest_url', 255)->nullable(); // where the streaming software sends the video
            $t->text('stream_key')->nullable(); // encrypted
            $t->string('provider_note', 255)->nullable(); // the last thing the provider said, when something failed
        });
    }

    public function down(): void
    {
        Schema::table('live_streams', fn (Blueprint $t) => $t->dropColumn(['made_by_zoe', 'provider_stream_id', 'ingest_url', 'stream_key', 'provider_note']));
        Schema::table('media_settings', fn (Blueprint $t) => $t->dropColumn(['stream_provider', 'credentials', 'youtube_privacy']));
    }
};
