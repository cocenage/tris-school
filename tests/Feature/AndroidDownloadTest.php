<?php

use Illuminate\Support\Facades\Blade;

beforeEach(function (): void {
    $this->withoutVite();
    (require database_path('migrations/2026_12_08_120000_create_android_releases_table.php'))->up();
});

it('shows a public download page without authentication and hides the unpublished APK', function () {
    config(['android_download.enabled' => false]);
    $this->get(route('academy.download'))->assertOk()
        ->assertSee('TRIS Academy')->assertSee('Скоро будет доступно')
        ->assertSee('images/brand/tris-academy-mark.svg')->assertSee('data-state="download"', false)->assertSee('tris-auth-primary', false)
        ->assertDontSee('href="'.route('academy.download.android', [], false).'"', false);
    $this->get(route('academy.download.android'))->assertNotFound();
});

it('does not advertise a missing APK even if publication is enabled', function () {
    config(['android_download.enabled' => true, 'android_download.path' => storage_path('app/releases/not-present-test.apk')]);
    $this->get(route('academy.download'))->assertOk()->assertSee('Скоро будет доступно');
    $this->get(route('academy.download.android'))->assertNotFound();
});

it('serves the explicitly published APK with download headers and version metadata', function () {
    $file = tempnam(sys_get_temp_dir(), 'tris-apk-');
    try {
        file_put_contents($file, str_repeat('a', 1048576));
        config(['android_download.enabled' => true, 'android_download.version' => '1.1', 'android_download.path' => $file]);
        $this->get(route('academy.download'))->assertOk()->assertSee('Android · 1.1')->assertSee('1 МБ')->assertSee('Скачать для Android');
        $this->get(route('academy.download.android'))->assertOk()
            ->assertDownload('TRIS-Academy.apk')->assertHeader('Content-Type', 'application/vnd.android.package-archive')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    } finally {
        unlink($file);
    }
});

it('renders the download entry in the existing profile card style', function () {
    $html = Blade::render('<x-mobile.academy-download-card />');
    expect($html)->toContain('О приложении', 'TRIS Academy', 'Скачать приложение', 'href="/download"')
        ->not->toContain('wire:navigate');
});
