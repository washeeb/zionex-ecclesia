<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 10c: the church's podcast (paid extra `media`). Kept by Zoe (audio on the church's server, with the RSS feed
 * Apple Podcasts and Spotify read), or through a podcast host (Zoe only links to it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('podcast_settings', function (Blueprint $t) {
            $t->foreignUuid('church_id')->primary()->constrained()->restrictOnDelete();
            $t->string('mode', 8)->default('zoe'); // zoe | host
            $t->boolean('is_open')->default(false); // the feed and the podcast page answer
            $t->string('title', 150)->nullable();
            $t->string('author', 150)->nullable();
            $t->string('description', 4000)->nullable();
            $t->string('language', 10)->default('en');
            $t->string('category', 60)->default('Religion & Spirituality');
            $t->string('subcategory', 60)->nullable(); // Christianity
            $t->boolean('explicit')->default(false);
            $t->string('owner_name', 150)->nullable();
            $t->string('owner_email', 150)->nullable();
            $t->string('artwork_path', 255)->nullable();
            $t->string('host_feed_url', 500)->nullable();
            $t->string('apple_url', 500)->nullable();
            $t->string('spotify_url', 500)->nullable();
            $t->string('other_url', 500)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        Schema::create('podcast_episodes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('church_id')->index()->constrained()->restrictOnDelete();
            $t->foreignUuid('sermon_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('title', 200);
            $t->text('description')->nullable();
            $t->string('audio_path', 255);
            $t->string('audio_mime', 30);
            $t->unsignedBigInteger('audio_bytes');
            $t->unsignedInteger('duration_seconds')->nullable();
            $t->unsignedSmallInteger('season')->nullable();
            $t->unsignedSmallInteger('episode')->nullable();
            $t->boolean('is_published')->default(false);
            $t->timestamp('published_at')->nullable();
            $t->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['church_id', 'is_published', 'published_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('podcast_episodes');
        Schema::dropIfExists('podcast_settings');
    }
};
