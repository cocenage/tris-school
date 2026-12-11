<section class="flex flex-col gap-2.5">
    <h2 class="px-1 text-[13px] font-medium text-[#777777]">О приложении</h2>
    <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-4 py-1">
        <div class="flex min-h-[72px] items-center gap-3 py-3">
            <x-mobile.profile-data-icon name="device-phone-mobile" />
            <div class="min-w-0 flex-1">
                <p class="text-[15px] font-medium">TRIS Academy</p>
                <p class="mt-1 text-[12px] text-[#777777]">Релиз {{ config('android_download.version') }}</p>
            </div>
        </div>
        <x-mobile.profile-link :href="route('academy.download', [], false)" icon="arrow-down-tray" label="Скачать приложение" :navigate="false" />
    </div>
</section>
