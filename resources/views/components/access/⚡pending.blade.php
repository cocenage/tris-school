<?php

use Livewire\Component;

new class extends Component {
    public bool $hasWriteAccess = false;

    public function mount(): void
    {
        $this->refreshAccess();
    }

    public function refreshAccess(): void
    {
        if (! auth()->check()) {
            $this->redirectRoute('landing.page', navigate: true);
            return;
        }

        if (auth()->user()->accessRouteName() !== 'access.pending') {
            $destination = auth()->user()->accessRouteName();
            if (app()->environment('mobiledev') && auth()->user()->isApproved()) {
                $destination = 'access.approved';
            }
            $this->redirectRoute($destination, navigate: ! app()->environment('mobiledev'));
            return;
        }

        $this->hasWriteAccess = ! is_null(auth()->user()->telegram_write_access_granted_at);
    }
};
?>

<x-slot:header>
    <div class="w-full h-[73px] flex items-center justify-between px-[15px]">
        <div class="flex h-[40px] min-w-[40px] items-center justify-center rounded-full bg-transparent"></div>

        <span class="flex items-center justify-center text-[18px] leading-none">
            Ожидание доступа
        </span>

        <form method="POST" action="{{ route('logout') }}">
            @csrf

            <button
                type="submit"
                class="flex h-[40px] min-w-[40px] items-center justify-center rounded-full group cursor-pointer bg-[#E1E1E1] backdrop-blur-md text-white transition-all duration-300 hover:bg-[#7D7D7D]"
            >
                <x-heroicon-o-arrow-right-on-rectangle class="h-[20px] w-[20px] stroke-[2.4] group-active:scale-[0.95]" />
            </button>
        </form>
    </div>
</x-slot:header>

<div wire:poll.5s="refreshAccess" class="flex h-full min-h-0 flex-col bg-[#F4F7FB]">
    <div class="flex-1 min-h-0 overflow-y-auto">
        <div class="min-h-full rounded-t-[38px] bg-white">
            <div class="p-[20px] pb-[28px]">

                @if(app()->environment('mobiledev'))
                    <div wire:ignore><x-mobile.auth-wave :progress="88" state="pending" label="Анкета отправлена, ожидаем решения" /></div>
                @endif
                <div class="rounded-[30px] border border-[#E7E7E7] bg-[#F8F8F8] p-[20px]">
                    <div class="mb-[22px] flex h-[68px] w-[68px] items-center justify-center rounded-[26px] bg-white border border-[#E7E7E7] text-[#213259]">
                        <x-heroicon-o-clock class="h-[31px] w-[31px] stroke-[2]" />
                    </div>

                    <h1 class="text-[28px] font-semibold leading-[1.1] tracking-[-0.03em] text-[#111111]">
                        Заявка отправлена
                    </h1>

                    <p class="mt-[14px] text-[15px] leading-[1.5] text-black/55">
                        Аккаунт ожидает подтверждения администратора. Когда доступ одобрят — вы получите уведомление в Telegram.
                    </p>
                </div>

                <div class="mt-[14px] rounded-[30px] border border-[#E7E7E7] bg-white p-[18px]">
                    <div class="flex items-start gap-[12px]">
                        <div class="flex h-[44px] w-[44px] shrink-0 items-center justify-center rounded-[18px] bg-[#F4F7FB] text-[#213259]">
                            <x-heroicon-o-paper-airplane class="h-[22px] w-[22px] stroke-[2]" />
                        </div>

                        <div class="min-w-0">
                            <h2 class="text-[16px] font-medium text-[#213259]">
                                Telegram уведомления
                            </h2>

                            @if ($hasWriteAccess)
                                <p class="mt-[6px] text-[14px] leading-[1.45] text-[#168A3A]">
                                    Всё готово. Бот сможет прислать сообщение, когда доступ одобрят.
                                </p>
                            @else
                                <p class="mt-[6px] text-[14px] leading-[1.45] text-black/50">
                                    Разрешите боту писать вам, чтобы получить уведомление об одобрении.
                                </p>
                            @endif
                        </div>
                    </div>

                    @if (! $hasWriteAccess)
                        <div class="mt-[16px]">
                            <x-ui.button
                                id="telegram-write-access-btn"
                                type="button"
                                variant="primary"
                            >
                                Разрешить уведомления
                            </x-ui.button>
                        </div>
                    @endif

                    <div class="mt-[10px]">
                        <x-ui.button
                            variant="secondary"
                            href="https://t.me/{{ config('services.telegram.bot_username') }}"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            Открыть бота
                        </x-ui.button>
                    </div>
                </div>

                <div
                    id="write-access-success"
                    class="hidden mt-[14px] rounded-[23px] border border-[#BDECCB] bg-[#F0FDF4] px-[16px] py-[14px] text-[15px] leading-[1.45] text-[#166534]"
                >
                    Отлично! Теперь бот сможет присылать вам уведомления.
                </div>

                <div
                    id="write-access-error"
                    class="hidden mt-[14px] rounded-[23px] border border-[#F5C2C2] bg-[#FDF2F2] px-[16px] py-[14px] text-[15px] leading-[1.45] text-[#9B1C1C]"
                >
                    Не удалось получить разрешение. Попробуйте открыть страницу внутри Telegram.
                </div>

                <div class="mt-[14px] rounded-[23px] bg-[#F4F7FB] px-[16px] py-[14px]">
                    <div class="flex items-start gap-[10px]">
                        <div class="mt-[1px] flex h-[26px] w-[26px] shrink-0 items-center justify-center rounded-full bg-white text-[#213259]">
                            <x-heroicon-o-information-circle class="h-[18px] w-[18px] stroke-[2]" />
                        </div>

                        <p class="text-[14px] leading-[1.45] text-black/50">
                            Если вы не получите уведомление, просто откройте приложение позже — после одобрения вход станет доступен автоматически.
                        </p>
                    </div>
                </div>

                <form method="POST" action="{{ route('logout') }}" class="mt-[16px]">
                    @csrf

                    <x-ui.button
                        type="submit"
                        variant="secondary"
                    >
                        Выйти
                    </x-ui.button>
                </form>
            </div>
        </div>
    </div>

    <script src="https://telegram.org/js/telegram-web-app.js"></script>

    <script>
        const writeAccessBtn = document.getElementById('telegram-write-access-btn');
        const successBlock = document.getElementById('write-access-success');
        const errorBlock = document.getElementById('write-access-error');

        if (writeAccessBtn) {
            writeAccessBtn.addEventListener('click', () => {
                const tg = window.Telegram?.WebApp;

                if (!tg || typeof tg.requestWriteAccess !== 'function') {
                    errorBlock.classList.remove('hidden');
                    successBlock.classList.add('hidden');
                    return;
                }

                tg.requestWriteAccess(async function (granted) {
                    if (!granted) {
                        errorBlock.classList.remove('hidden');
                        successBlock.classList.add('hidden');
                        return;
                    }

                    try {
                        const response = await fetch('{{ route('telegram.write-access') }}', {
                            method: 'POST',
                            credentials: 'include',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                                'Accept': 'application/json',
                            },
                            body: JSON.stringify({
                                granted: true,
                            }),
                        });

                        if (!response.ok) {
                            throw new Error('save failed');
                        }

                        writeAccessBtn.remove();

                        successBlock.classList.remove('hidden');
                        errorBlock.classList.add('hidden');
                    } catch (e) {
                        console.error(e);

                        errorBlock.classList.remove('hidden');
                        successBlock.classList.add('hidden');
                    }
                });
            });
        }
    </script>
</div>