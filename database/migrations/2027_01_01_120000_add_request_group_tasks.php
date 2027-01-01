<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('request_workflow_settings', function (Blueprint $table) {
            $table->foreignId('backup_responsible_id')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::create('request_group_reminders', function (Blueprint $table) {
            $table->date('shift_date')->primary();
            $table->string('status');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_group_reminders');
        Schema::table('request_workflow_settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('backup_responsible_id');
        });
    }
};
