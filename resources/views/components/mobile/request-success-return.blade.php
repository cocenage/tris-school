@props(['message' => null, 'clearDraftEvent' => null])
<div x-data="{ returning: false, sheetOpen: @entangle('successSheetOpen').live }"
    x-effect="if (sheetOpen && !returning) {
        returning = true;
        $nextTick(() => {
            const eventName = @js($clearDraftEvent);
            if (eventName) window.dispatchEvent(new CustomEvent(eventName));
            try {
                sessionStorage.setItem('tris-request-success', JSON.stringify({ type: 'success', title: 'Заявка отправлена', message: @js($message), duration: 5000 }));
            } catch (e) {}
            const url = @js(route('page-applications'));
            if (@js(app()->environment('mobiledev')) && window.Livewire?.navigate) window.Livewire.navigate(url);
            else window.location.assign(url);
        });
    }" hidden></div>
