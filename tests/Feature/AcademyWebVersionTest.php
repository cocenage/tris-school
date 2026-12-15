<?php

it('serves the current web version without caching', function () {
    $this->getJson('/__version?t=123')
        ->assertOk()
        ->assertJsonPath('version', \App\Support\AcademyWebVersion::current())
        ->assertHeader('Pragma', 'no-cache');

    expect($this->getJson('/__version')->headers->get('Cache-Control'))->toContain('no-store');
});
