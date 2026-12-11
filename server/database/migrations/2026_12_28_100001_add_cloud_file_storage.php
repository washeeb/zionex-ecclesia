<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 10: the church's own cloud storage (Amazon S3 or any S3-compatible service) for podcast audio and recordings.
 * Each file records where it lives, so changing where new files go never breaks an address.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_settings', function (Blueprint $t) {
            $t->string('file_storage', 10)->default('server'); // where new files go: server | cloud
            $t->text('cloud_credentials')->nullable(); // encrypted: endpoint, region, bucket, key, secret
            $t->string('storage_note', 255)->nullable(); // moving files: how far it got, or why it stopped
        });
        Schema::table('podcast_episodes', function (Blueprint $t) {
            $t->boolean('audio_in_cloud')->default(false);
        });
        Schema::table('sermons', function (Blueprint $t) {
            $t->boolean('recording_in_cloud')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('sermons', fn (Blueprint $t) => $t->dropColumn('recording_in_cloud'));
        Schema::table('podcast_episodes', fn (Blueprint $t) => $t->dropColumn('audio_in_cloud'));
        Schema::table('media_settings', fn (Blueprint $t) => $t->dropColumn(['file_storage', 'cloud_credentials', 'storage_note']));
    }
};
