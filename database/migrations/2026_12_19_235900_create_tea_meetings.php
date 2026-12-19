<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('private_staff_periods', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $t->date('starts');
            $t->date('ends')->nullable();
            $t->index(['employee_id', 'starts', 'ends']);
        });
        // There is no reliable prior start date for existing managers.
        DB::table('private_staff_periods')->insertUsing(['employee_id', 'starts'],
            DB::table('users')->whereIn('role', ['admin', 'supervisor'])->selectRaw("id, '1900-01-01'"));

        $driver = DB::getDriverName();
        $today = match ($driver) {
            'pgsql' => "(CURRENT_TIMESTAMP AT TIME ZONE 'Europe/Rome')::date",
            'sqlite' => "date('now','localtime')",
            default => 'CURRENT_DATE',
        };
        $private = "NEW.role IN ('supervisor','admin')";
        $open = "INSERT INTO private_staff_periods(employee_id, starts) VALUES (NEW.id, $today);";
        $close = "UPDATE private_staff_periods SET ends=$today WHERE employee_id=NEW.id AND ends IS NULL;";
        if ($driver === 'pgsql') {
            DB::unprepared("CREATE FUNCTION record_private_period() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                IF TG_OP='UPDATE' THEN
                    IF OLD.role IS NOT DISTINCT FROM NEW.role THEN RETURN NEW; END IF;
                    $close
                END IF;
                IF $private THEN $open END IF;
                RETURN NEW;
                END; $$");
            DB::unprepared('CREATE TRIGGER private_role_update AFTER INSERT OR UPDATE OF role ON users FOR EACH ROW EXECUTE FUNCTION record_private_period()');
        } elseif ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER private_role_insert AFTER INSERT ON users WHEN $private BEGIN $open END");
            DB::unprepared("CREATE TRIGGER private_role_update AFTER UPDATE OF role ON users WHEN OLD.role IS NOT NEW.role BEGIN $close INSERT INTO private_staff_periods(employee_id,starts) SELECT NEW.id,$today WHERE $private; END");
        } else {
            DB::unprepared("CREATE TRIGGER private_role_insert AFTER INSERT ON users FOR EACH ROW BEGIN IF $private THEN $open END IF; END");
            DB::unprepared("CREATE TRIGGER private_role_update AFTER UPDATE ON users FOR EACH ROW BEGIN IF NOT (OLD.role <=> NEW.role) THEN $close IF $private THEN $open END IF; END IF; END");
        }
        Schema::table('employee_dossier_records', function (Blueprint $t) {
            $t->boolean('private_role')->nullable();
        });
        Schema::create('tea_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->json('questions');
            $t->timestamps();
        });
        Schema::create('tea_meetings', function (Blueprint $t) {
            $t->id();
            $t->uuid('submission')->unique();
            $t->foreignId('employee_id')->constrained('users');
            $t->foreignId('host_id')->constrained('users');
            $t->foreignId('creator_id')->constrained('users');
            $t->date('held_on');
            $t->string('time', 5)->nullable();
            $t->text('description')->nullable();
            $t->text('map_url')->nullable();
            $t->timestamp('guest_done_at')->nullable();
            $t->foreignId('category_id')->nullable()->constrained('tea_categories')->nullOnDelete();
            $t->string('category')->nullable();
            $t->json('answers')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamps();
            $t->index(['employee_id', 'held_on']);
            $t->index(['host_id', 'held_on']);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER private_role_update ON users');
            DB::statement('DROP FUNCTION record_private_period()');
        } else {
            DB::statement('DROP TRIGGER private_role_update');
            DB::statement('DROP TRIGGER private_role_insert');
        }
        Schema::drop('tea_meetings');
        Schema::drop('tea_categories');
        Schema::table('employee_dossier_records', fn (Blueprint $t) => $t->dropColumn('private_role'));
        Schema::drop('private_staff_periods');
    }
};
