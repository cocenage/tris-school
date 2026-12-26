@include('components.ui.page-link-runtime')
@if (auth()->user()?->isApproved())
    <script src="{{ asset('js/tris-workspace.js').'?v='.filemtime(public_path('js/tris-workspace.js')) }}" defer data-navigate-once></script>
@endif
