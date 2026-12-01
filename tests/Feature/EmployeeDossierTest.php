<?php

use App\Models\User;
use App\Services\EmployeeDossier;
use App\Services\RolePreviewContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

function dossierTestUser(int $id, string $role, bool $active = true): User
{
    $user = new User(['name' => 'Employee '.$id, 'role' => $role, 'status' => 'approved', 'is_active' => $active]);
    $user->id = $id;

    return $user;
}

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
    DB::purge('sqlite');
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    DB::table('users')->insert([
        ['id' => 1, 'name' => 'Admin'],
        ['id' => 2, 'name' => 'Supervisor'],
        ['id' => 3, 'name' => 'Cleaner'],
        ['id' => 4, 'name' => 'Other cleaner'],
    ]);
    $migration = require database_path('migrations/2026_12_01_120000_create_employee_dossier_records_table.php');
    $migration->up();
});

afterEach(function () {
    DB::purge('sqlite');
});

it('limits internal dossiers by actual approved role', function () {
    $admin = dossierTestUser(1, 'admin');
    $supervisor = dossierTestUser(2, 'supervisor');
    $cleaner = dossierTestUser(3, 'cleaner');
    $other = dossierTestUser(4, 'supervisor');

    expect(EmployeeDossier::canView($admin, $cleaner))->toBeTrue()
        ->and(EmployeeDossier::canView($admin, $supervisor))->toBeTrue()
        ->and(EmployeeDossier::canView($supervisor, $cleaner))->toBeTrue()
        ->and(EmployeeDossier::canView($supervisor, $other))->toBeFalse()
        ->and(EmployeeDossier::canView($cleaner, $cleaner))->toBeFalse()
        ->and(EmployeeDossier::canView($cleaner, $other))->toBeFalse()
        ->and(EmployeeDossier::canView(dossierTestUser(5, 'admin', false), $cleaner))->toBeFalse();
    $this->actingAs($admin);
    session()->put(RolePreviewContext::SESSION_KEY, 'cleaner');
    expect(EmployeeDossier::canView($admin, $cleaner))->toBeFalse();
});

it('preserves portrait versions and closes only attention belonging to the employee', function () {
    $this->actingAs(dossierTestUser(1, 'admin'));
    $employee = dossierTestUser(3, 'cleaner');
    $other = dossierTestUser(4, 'cleaner');
    $service = app(EmployeeDossier::class);

    $service->add($employee, 'portrait', 'Original portrait');
    $service->add($employee, 'portrait', 'Updated portrait');
    $service->add($employee, 'attention', 'Mirrors');
    $service->add($other, 'attention', 'Other issue');
    $service->add($employee, 'note', 'Observed improvement');

    $summary = $service->summary($employee);
    expect($summary['portrait']->body)->toBe('Updated portrait')
        ->and($summary['portrait']->author_name)->toBe('Admin')
        ->and($summary['attention'])->toHaveCount(1)
        ->and($service->history($employee, 'notes', 30))->toHaveCount(1);

    $foreign = DB::table('employee_dossier_records')->where('employee_id', 4)->value('id');
    expect(fn () => $service->closeAttention($employee, $foreign))->toThrow(HttpException::class);
    $service->closeAttention($employee, $summary['attention']->first()->id);

    expect($service->summary($employee)['attention'])->toBeEmpty()
        ->and($service->history($employee, 'events', 30)->pluck('title')->all())
        ->toContain('Портрет обновлён', 'Точка внимания закрыта');
    expect(DB::table('employee_dossier_records')->where('employee_id', 3)->where('kind', 'portrait')->count())->toBe(2);

    $this->actingAs($employee);
    expect(fn () => $service->summary($employee))->toThrow(HttpException::class)
        ->and(fn () => $service->add($employee, 'note', 'Unauthorized'))->toThrow(HttpException::class);
});

it('guards the photo route with authenticated approved access and role preview protection', function () {
    $route = Route::getRoutes()->getByName('page-users.dossier.photo');
    expect($route->uri())->toBe('users/{employee}/dossier/photos/{photo}')
        ->and($route->gatherMiddleware())->toContain('auth', 'approved', \App\Http\Middleware\SafeguardRolePreviewData::class);
});
