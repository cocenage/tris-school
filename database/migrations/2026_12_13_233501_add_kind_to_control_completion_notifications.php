<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('control_completion_notifications', function (Blueprint $table): void {
            $table->string('kind', 24)->default('completion');
        });
        Schema::table('control_completion_notifications', function (Blueprint $table): void {
            $table->dropUnique(['control_response_id']);
            $table->unique(['control_response_id', 'kind'], 'control_notification_response_kind_unique');
        });
    }

    public function down(): void
    {
        DB::table('control_completion_notifications')->where('kind', '!=', 'completion')->delete();
        Schema::table('control_completion_notifications', function (Blueprint $table): void {
            $table->dropUnique('control_notification_response_kind_unique');
            $table->unique('control_response_id');
            $table->dropColumn('kind');
        });
    }
};
