<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('structured_request_decisions', function (Blueprint $table): void {
            $table->string('source_chat_id')->nullable()->change();
            $table->unsignedBigInteger('source_message_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Preserve decisions taken while Telegram was unavailable.
        // Reverting this schema would lose valid business history.
    }
};
