<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('android_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('version', 32);
            $table->unsignedInteger('build')->unique();
            $table->date('released_on');
            $table->text('notes')->nullable();
            $table->string('status', 12)->default('draft')->index();
            $table->string('apk');
            $table->unsignedBigInteger('bytes');
            $table->char('sha256', 64);
            $table->json('images');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('android_releases');
    }
};
