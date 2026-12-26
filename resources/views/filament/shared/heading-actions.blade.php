@if (auth()->user()?->isApproved())
    <details data-tris-title-menu class="relative inline-block align-middle">
        <summary class="flex h-9 w-9 cursor-pointer list-none items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-800"
            aria-label="Действия с заголовком" title="Действия с заголовком">
            <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" class="h-5 w-5"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg>
        </summary>
        <div class="absolute left-0 z-50 mt-1 min-w-56 space-y-1 rounded-xl border border-gray-200 bg-white p-2 shadow-lg dark:border-gray-700 dark:bg-gray-900">
            <div class="flex items-center gap-2">
                @include('filament.shared.workspace-bookmarks')
                <span class="text-sm">Избранное</span>
            </div>
            <x-ui.copy-page-link />
            <div data-tris-shortcuts hidden>
                <div data-tris-favorites-section hidden>
                    <p class="px-2 pt-2 text-xs text-gray-500">Избранное</p>
                    <div data-tris-favorites-list></div>
                </div>
            </div>
        </div>
    </details>
@endif
