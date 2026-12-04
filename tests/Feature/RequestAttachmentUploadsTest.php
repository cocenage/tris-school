<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

it('appends request attachments across successive selections and removes only the chosen file', function (string $form) {
    config(['livewire.temporary_file_upload.disk' => 'local']);
    Storage::fake('local');

    $component = Livewire::test('forms.page-'.$form)
        ->assertSee('wire:model="attachments"', false)
        ->set('attachments', [UploadedFile::fake()->create('first.jpg', 64, 'image/jpeg')])
        ->assertHasNoErrors();

    expect($component->get('attachments'))->toHaveCount(1);

    $component->set('attachments', [UploadedFile::fake()->create('second.jpg', 96, 'image/jpeg')])
        ->assertHasNoErrors();

    expect(collect($component->get('attachments'))->map->getClientOriginalName()->all())
        ->toBe(['first.jpg', 'second.jpg']);

    $component->call('removeAttachment', 0)->assertHasNoErrors();

    expect(collect($component->get('attachments'))->map->getClientOriginalName()->all())
        ->toBe(['second.jpg']);

    $component->call('resetForm')->assertSet('attachments', []);
})->with(['feedback', 'salary', 'schedule']);

it('keeps the request submit disabled until all required fields are filled', function (string $form) {
    $component = Livewire::test('forms.page-'.$form)
        ->assertSee('data-form-ready="false"', false)
        ->set('type', 'Другое')
        ->assertSee('data-form-ready="false"', false)
        ->set('comment', '  ')
        ->assertSee('data-form-ready="false"', false)
        ->set('comment', 'Описание ситуации');

    if ($form === 'salary') {
        $component->assertSee('data-form-ready="false"', false)
            ->set('period', 'other');
    }

    $component->assertSee('data-form-ready="true"', false)
        ->set('comment', '')
        ->assertSee('data-form-ready="false"', false);
})->with(['feedback', 'salary', 'schedule']);
