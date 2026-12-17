<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_calendar_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->date('attendance_date');
            $table->dateTime('marked_at');
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('marked_by_name_snapshot')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'attendance_date'], 'employee_calendar_attendance_user_date_unique');
            $table->index(['attendance_date', 'user_id'], 'employee_calendar_attendance_date_user_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('employee_calendar_attendances')
            && DB::table('employee_calendar_attendances')->exists()) {
            throw new RuntimeException('Employee attendance history must be preserved during rollback.');
        }

        Schema::dropIfExists('employee_calendar_attendances');
    }
};
