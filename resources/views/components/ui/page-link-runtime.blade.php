@php($trisAppLinkPackage = config('android_app_links.package'))
@if(is_string($trisAppLinkPackage) && preg_match('/^[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*)+$/D', $trisAppLinkPackage))
    <meta name="tris-app-link-package" content="{{ $trisAppLinkPackage }}">
@endif
@if(!auth()->check() && ($trisPendingPageLink = \App\Services\PageLinkDestination::pending()))
    <meta name="tris-app-link-target" content="{{ $trisPendingPageLink }}">
@endif
<script src="{{ asset('js/tris-page-links.js').'?v='.filemtime(public_path('js/tris-page-links.js')) }}" defer data-navigate-once></script>
