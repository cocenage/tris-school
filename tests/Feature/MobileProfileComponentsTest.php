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

it('renders employee quality without either optional history link', function () {
    $summary = mobileProfileTestSummary();
    $html = Blade::render('<x-mobile.profile-quality :summary="$summary" />', compact('summary'));

    expect($html)->toContain('Контроли', 'Коучинги', 'Антикапля')
        ->not->toContain('История Антикапли', 'История контролей и коучингов');
});

it('renders employee quality with a history link but no private antigoccia link', function () {
    $summary = mobileProfileTestSummary();
    $html = Blade::render('<x-mobile.profile-quality :summary="$summary" history="/employee/history" />', compact('summary'));

    expect($html)->toContain('/employee/history', 'История контролей и коучингов')
        ->not->toContain('История Антикапли');
});

it('renders personal quality with both links', function () {
    $summary = mobileProfileTestSummary();
    $html = Blade::render('<x-mobile.profile-quality :summary="$summary" history="/profile/checks" antigoccia-history="/antigoccia" />', compact('summary'));

    expect($html)->toContain('/profile/checks', '/antigoccia', 'История Антикапли');
});

it('renders profile links with an omitted or null badge', function () {
    expect(Blade::render('<x-mobile.profile-link href="/profile" icon="users" label="Пользователи" />'))
        ->toContain('Пользователи');

    expect(Blade::render('<x-mobile.profile-link href="/profile" icon="users" label="Пользователи" :badge="null" />'))
        ->toContain('Пользователи');
});
