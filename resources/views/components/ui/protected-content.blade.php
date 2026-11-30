@props([
    'message' => 'Контент скрыт',
    'description' => 'Вернитесь в приложение, чтобы продолжить просмотр',
])

<div
    x-data="{
        hidden: false,
        hideTimer: null,
        listeners: null,
        telegramHandlers: [],
        listen(target, event, callback, options = {}) { target.addEventListener(event, callback, { ...options, signal: this.listeners.signal }); },
        destroy() {
            this.listeners?.abort();
            clearTimeout(this.hideTimer);
            for (const [event, handler] of this.telegramHandlers) window.Telegram?.WebApp?.offEvent?.(event, handler);
        },

        hide(ms = 700) {
            this.hidden = true

            clearTimeout(this.hideTimer)

            this.hideTimer = setTimeout(() => {
                this.hidden = false
            }, ms)
        },

        forceHide() {
            this.hidden = true
        },

        forceShow() {
            this.hidden = false
        },

        block(e) {
            if (e.target?.closest?.('[data-article-search]')) return;
            e.preventDefault()
            this.hide()
        },

        init() {
            this.listeners = new AbortController();
            this.listen(document, 'copy', (e) => this.block(e))
            this.listen(document, 'cut', (e) => this.block(e))
            this.listen(document, 'contextmenu', (e) => this.block(e))
            this.listen(document, 'selectstart', (e) => this.block(e))
            this.listen(document, 'dragstart', (e) => this.block(e))

            this.listen(document, 'keydown', (e) => {
                const key = e.key.toLowerCase()
                if (e.target?.closest?.('[data-article-search]') && ['a','c','x'].includes(key)) return

                if (
                    (e.ctrlKey || e.metaKey) &&
                    ['c', 'x', 'u', 's', 'a', 'p'].includes(key)
                ) {
                    e.preventDefault()
                    this.hide(1200)
                }

                if (e.key === 'PrintScreen') {
                    e.preventDefault()

                    navigator.clipboard?.writeText('')

                    this.hide(1200)
                }
            })

            this.listen(document, 'visibilitychange', () => {
                if (document.hidden) {
                    this.forceHide()
                } else {
                    this.forceShow()
                }
            })

            this.listen(window, 'blur', () => {
                this.forceHide()
            })

            this.listen(window, 'focus', () => {
                this.forceShow()
            })

            this.listen(window, 'beforeprint', () => {
                this.forceHide()
            })

            this.listen(window, 'afterprint', () => {
                this.forceShow()
            })

            this.listen(document, 'touchstart', (e) => {
                if (e.touches.length > 1) {
                    this.hide(900)
                }
            }, { passive: false })

            this.listen(document, 'touchmove', (e) => {
                if (e.touches.length > 1) {
                    e.preventDefault()
                    this.hide(900)
                }
            }, { passive: false })

            this.listen(document, 'gesturestart', (e) => {
                e.preventDefault()
                this.hide(900)
            })

            this.listen(document, 'gesturechange', (e) => {
                e.preventDefault()
                this.hide(900)
            })

            this.listen(document, 'gestureend', (e) => {
                e.preventDefault()
                this.hide(900)
            })

            if (window.Telegram && window.Telegram.WebApp) {
                const viewport = () => { if (!this.$el.querySelector('[data-article-search]:focus')) this.hide(800) }
                const popup = () => this.hide(500)
                this.telegramHandlers = [['viewportChanged', viewport], ['popupClosed', popup]]
                for (const [event, handler] of this.telegramHandlers) Telegram.WebApp.onEvent(event, handler)

                Telegram.WebApp.disableVerticalSwipes?.()
                Telegram.WebApp.expand?.()
                Telegram.WebApp.ready?.()
            }
        }
    }"
    class="relative overflow-hidden"
    style="
        user-select: none;
        -webkit-user-select: none;
        -webkit-touch-callout: none;
        -webkit-tap-highlight-color: transparent;
    "
>
    <style>
        .protected-content-area,
        .protected-content-area * {
            user-select: none !important;
            -webkit-user-select: none !important;
            -webkit-touch-callout: none !important;
        }

        .protected-content-area img,
        .protected-content-area video {
            pointer-events: none !important;
            -webkit-user-drag: none !important;
            user-drag: none !important;
        }

        body {
            overscroll-behavior: none;
        }

        @media print {
            body * {
                display: none !important;
                visibility: hidden !important;
            }

            body::before {
                content: "Печать этой страницы недоступна";
                display: flex !important;
                visibility: visible !important;
                align-items: center;
                justify-content: center;
                min-height: 100vh;
                padding: 40px;
                font-size: 24px;
                font-weight: 700;
                color: #111;
                text-align: center;
            }
        }
    </style>

    <div
        class="protected-content-area transition duration-200"
        :class="hidden
            ? 'opacity-0 blur-[22px] scale-[1.015] pointer-events-none'
            : ''
        "
    >
        {{ $slot }}
    </div>

    <div
        x-show="hidden"
        x-transition.opacity
        class="fixed inset-0 z-[999999] flex items-center justify-center px-[20px]"
        style="
            background: rgba(255,255,255,.9);
            backdrop-filter: blur(26px);
            -webkit-backdrop-filter: blur(26px);
        "
    >
        <div class="w-full max-w-[310px] rounded-[35px] bg-white/95 p-[28px] text-center shadow-2xl">
            <div class="text-[22px] font-semibold leading-tight text-[#111]">
                {{ $message }}
            </div>

            <div class="mt-[10px] text-[15px] leading-[1.3] text-[#777]">
                {{ $description }}
            </div>
        </div>
    </div>
</div>