<?php

use App\Services\Antigoccia\AntigocciaAssessment;

it('links the Antigoccia form from the Controls page without replacing other controls', function (): void {
    $checks = file_get_contents(base_path('resources/views/components/⚡page-checks.blade.php'));

    expect($checks)
        ->toContain("route('antigoccia.index')")
        ->toContain('Антикапля')
        ->not->toContain('wire:click="submitAntigoccia"')
        ->toContain('page-checks.control.focus-v2')
        ->toContain('page-coachings.create');
});

it('provides progress, severity, photo and saved states without changing independent answers', function (): void {
    $view = file_get_contents(base_path('resources/views/components/antigoccia/⚡page-antigoccia.blade.php'));

    expect($view)
        ->toContain('getCompletionProperty(): array')
        ->toContain("'completed' => " . '$completed')
        ->toContain("'needs_photo' => " . '$needsPhoto')
        ->toContain("'has_photo' => " . '$hasPhoto')
        ->toContain("'label' => " . '$needsPhoto')
        ->toContain('role="progressbar"')
        ->toContain('Нужно фото')
        ->toContain('Есть остатки')
        ->toContain('В процессе')
        ->toContain('Не начато')
        ->toContain('Заполнено')
        ->toContain('wire:click="setDirt(')
        ->toContain('wire:click="setRemoval(')
        ->toContain('wire:model.live="answers.{{ $surface }}.remaining"')
        ->toContain("this.\$wire.upload('photos.' + surface, file,")
        ->toContain('temporaryUrl()')
        ->toContain('wire:click="removePhoto(')
        ->toContain('event.detail.progress')
        ->toContain('multiple accept="application/x-tris-gallery-1,image/jpeg,image/png,image/webp"')
        ->toContain('tris-page-actions tris-shift-actions')
        ->not->toContain('tris-page-actions tris-form-actions')
        ->toContain('wire:submit="submit"')
        ->toContain('x-bind:disabled="uploading" wire:loading.attr="disabled" wire:target="submit"')
        ->toContain('Анкета сохранена')
        ->toContain('wire:click="newForm"')
        ->toContain('data-focus-field="date"')
        ->toContain('data-focus-field="search"')
        ->toContain('divide-y divide-[#EEEEEE] rounded-[24px] bg-white')
        ->not->toContain('Мои ответы')
        ->not->toContain('wire:click="requestDelete(')
        ->not->toContain('wire:click="setRemaining(');
});

it('keeps all four surfaces and the four independent removal choices', function (): void {
    expect(AntigocciaAssessment::SURFACES)->toHaveCount(4)
        ->and(array_keys(AntigocciaAssessment::REMOVAL_OPTIONS))->toBe(['easy', 'medium', 'hard', 'no_dirt']);

    $view = file_get_contents(base_path('resources/views/components/antigoccia/⚡page-antigoccia.blade.php'));

    expect($view)
        ->toContain('AntigocciaAssessment::SURFACES as $surface => $label')
        ->toContain('AntigocciaAssessment::REMOVAL_OPTIONS as $value => $option')
        ->toContain('in_array($dirt, [0, 1, 2], true)')
        ->toContain("in_array(" . '$remaining' . ", ['yes', 'no'], true)")
        ->toContain("isset(" . '$this->photos[$surface]' . ")")
        ->toContain('Фото поверхности');
});

it('compiles Antigoccia markup without PHP syntax errors', function (): void {
    $source = file_get_contents(base_path('resources/views/components/antigoccia/⚡page-antigoccia.blade.php'));
    $compiled = app('blade.compiler')->compileString($source);

    expect(fn () => token_get_all($compiled, TOKEN_PARSE))->not->toThrow(\ParseError::class);
});

it('uses the existing native gallery with a single photo in Antigoccia', function (): void {
    $source = file_get_contents(base_path('tools/mobile/media-picker/android/TrisMediaChromeClient.java'));
    expect($source)
        ->toContain('boolean photoOnly = "/antigoccia".equals(page.getPath())')
        ->toContain('photoOnly ? 1 : limit')
        ->toContain('if (!photoOnly) actions.addView(captureIcon(true)')
        ->toContain('photoOnly ? PHOTO_MIME : MIME');
});
