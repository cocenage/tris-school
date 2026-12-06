@extends('layouts.tris-recovery')
@section('title', $heading)
@section('content')
    <div class="error-content" data-tris-error="{{ $status }}">
        <div class="error-number" aria-hidden="true">{{ $status }}</div>
        <div class="error-copy">
            <h1>{{ $heading }}</h1>
            <p class="muted">{{ $description }}</p>
        </div>
    </div>
    <div class="actions bottom">
        <a class="button primary full" href="/">{{ $action }}</a>
    </div>
@endsection
