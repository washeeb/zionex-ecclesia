<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 10d: the church's own media server (MediaMTX: RTMP in, its player out, recordings fetched into Zoe) and the
 * live cast (live audio from an Icecast or Shoutcast address, on the listen page and in the podcast feed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_settings', function (Blueprint $t) {
            $t->string('listen_url', 500)->nullable(); // the live audio address (Icecast, Shoutcast or any MP3/AAC stream)
            $t->string('listen_type', 20)->default('audio/mpeg'); // audio/mpeg | audio/aac
        });
        Schema::table('live_streams', function (Blueprint $t) {
            $t->boolean('live_cast')->default(false); // also as live audio: the listen page and the podcast feed
        });
        Schema::table('sermons', function (Blueprint $t) {
            $t->string('recording_path', 255)->nullable(); // a recording fetched from the church's own media server
            $t->unsignedBigInteger('recording_bytes')->nullable();
            $t->string('recording_note', 255)->nullable(); // fetching, or why fetching failed
        });
    }

    public function down(): void
    {
        Schema::table('sermons', fn (Blueprint $t) => $t->dropColumn(['recording_path', 'recording_bytes', 'recording_note']));
        Schema::table('live_streams', fn (Blueprint $t) => $t->dropColumn('live_cast'));
        Schema::table('media_settings', fn (Blueprint $t) => $t->dropColumn(['listen_url', 'listen_type']));
    }
};
