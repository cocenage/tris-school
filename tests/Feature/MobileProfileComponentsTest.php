<?php

use Illuminate\Support\Facades\Blade;

function mobileProfileTestSummary(): array
{
    return [
        'control_count' => 0,
        'controls' => collect(),
        'last_control' => null,
        'coaching_count' => 0,
        'antigoccia_count' => 0,
    ];
}

it('renders three quality cards linked to the unified checks list', function () {
    $summary = mobileProfileTestSummary();
    $html = Blade::render('<x-mobile.profile-quality :summary="$summary" :employee-id="42" />', compact('summary'));

    expect($html)->toContain('Контроли', 'Коучинги', 'Антикапля', 'type=control', 'type=coaching', 'type=anti')
        ->not->toContain('История Антикапли', 'История контролей и коучингов');
});

it('renders profile links with an omitted or null badge', function () {
    expect(Blade::render('<x-mobile.profile-link href="/profile" icon="users" label="Пользователи" />'))
        ->toContain('Пользователи');

    expect(Blade::render('<x-mobile.profile-link href="/profile" icon="users" label="Пользователи" :badge="null" />'))
        ->toContain('Пользователи');
});


it('renders supervisor activity instead of received controls and antigoccia', function () {
    $actor = new \App\Models\User(['role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $actor->id = 1;
    $this->actingAs($actor);
    $summary = array_replace(mobileProfileTestSummary(), [
        'manager' => true, 'control_count' => 48, 'coaching_count' => 12,
        'checked_employees' => 18, 'active_days' => 12, 'activity' => [0, 3, 5, 2, 7, 9, 4, 6, 5, 7],
        'date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'month_label' => 'ноябрь',
    ]);
    $html = Blade::render('<x-mobile.profile-quality :summary="$summary" :employee-id="42" />', compact('summary'));

    expect($html)->toContain('48', '12', '18', 'Проверено сотрудников', 'За ноябрь', 'checkerId=42', 'completed=1', 'dateFrom=2026-11-01')
        ->not->toContain('Антикапля', 'employeeId=42', '/30 дней', 'Дни с контролями:');
});


it('shows a coming soon state instead of unfinished professional development', function () {
    $summary = ['learning' => ['percent' => 80, 'completed' => 8, 'total' => 10]];
    expect(Blade::render('<x-mobile.profile-growth :summary="$summary" />', compact('summary')))
        ->toContain('Скоро', 'раздел профессионального развития')
        ->not->toContain('80%', 'Пройденные инструкции');
});
