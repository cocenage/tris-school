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
