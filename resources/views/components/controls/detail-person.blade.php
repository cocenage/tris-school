@props(['person' => null, 'fallback' => 'Сотрудник не указан', 'label' => 'Досье сотрудника'])
@if(\App\Services\EmployeeDossier::canView(auth()->user(), $person))
    <a href="{{ route('page-users.show', ['employee' => $person->id, 'tab' => 'dossier']) }}" wire:navigate
        aria-label="{{ $label }}: {{ $person->name }}" {{ $attributes->class(['tris-mobile-press break-words focus-visible:underline']) }}>{{ $person->name ?: $fallback }}</a>
@else
    <span {{ $attributes->class(['break-words']) }}>{{ $person?->name ?: $fallback }}</span>
@endif
