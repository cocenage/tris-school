<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tasks', 'apartment_id')) {
            Schema::table('tasks', function (Blueprint $table): void {
                $table->foreignId('apartment_id')->nullable()->constrained('apartments')->nullOnDelete();
            });

            return;
        }

        // A DEV database may already have the column from an earlier branch
        // or a partially completed SQLite migration. Preserve its values and
        // add the intended relationship only if it is missing.
        foreach (Schema::getForeignKeys('tasks') as $foreignKey) {
            if ($foreignKey['columns'] === ['apartment_id']) {
                if ($foreignKey['foreign_table'] !== 'apartments'
                    || $foreignKey['foreign_columns'] !== ['id']
                    || strtolower((string) $foreignKey['on_delete']) !== 'set null') {
                    throw new \RuntimeException('Unexpected existing tasks.apartment_id foreign key.');
                }

                return;
            }
        }

        Schema::table('tasks', function (Blueprint $table): void {
            $table->foreign('apartment_id')->references('id')->on('apartments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('apartment_id');
        });
    }
};
