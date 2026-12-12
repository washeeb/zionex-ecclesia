<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Backups (part 12b): one row per backup made, with how it went and its last check. The files live on the server. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('file_name', 120)->unique();
            $t->string('status', 10)->index(); // running, ok, failed
            $t->string('started_by', 120);
            $t->timestamp('started_at')->index();
            $t->timestamp('finished_at')->nullable();
            $t->unsignedBigInteger('size_bytes')->nullable();
            $t->string('sha256', 64)->nullable();
            $t->string('error', 255)->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->string('verify_result', 255)->nullable();
            $t->boolean('verify_ok')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_runs');
    }
};
