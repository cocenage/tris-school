<div data-tris-download-page style="background:#F3F3F3;padding:16px;min-height:100%">
    <div style="background:white;border-radius:24px;padding:24px">
        <img src="{{ asset('images/brand/tris-academy-mark.svg') }}" style="width:76px;height:76px;margin-bottom:20px" alt="Академия">
        <h1 style="font-size:30px;font-weight:650;letter-spacing:-1.2px">TRIS Academy</h1>
        <p style="color:#777;margin-top:8px">Android · {{ $version }} @if($available) · {{ $sizeMb }} МБ @endif</p>
        <p style="font-size:18px;margin-top:24px">Твой рабочий день.<br>Всё под рукой.</p>
    </div>

    @if(is_file(public_path('images/releases/academy-1.0-widget.webp')))
        <img src="{{ asset('images/releases/academy-1.0-widget.webp') }}" style="width:100%;border-radius:24px;margin-top:12px" alt="Фокус и Планер">
    @endif

    <div style="background:white;border-radius:24px;padding:24px;margin-top:12px">
        <h2 style="font-size:22px;font-weight:600">Новая Академия</h2>
        <p style="margin-top:12px;line-height:1.6">Новый дизайн, Фокус и Планер, виджеты и обновлённые рабочие инструменты.</p>
        <p style="margin-top:16px;font-weight:600">Приложение доступно только для Android.</p>
    </div>


<section class="tris-install">
    <h2>Как установить</h2>
    <div><i>1</i><span>Скачай приложение<small>Открой загруженный APK-файл.</small></span></div>
    <div><i>2</i><span>Разреши установку<small>Если Android запросит разрешение.</small></span></div>
    <div><i>3</i><span>Войди в Академию<small>Через Telegram или TRIS ID.</small></span></div>
</section>

</div>

<style>
.tris-app-shell:has([data-tris-download-page])>header{display:none!important}
.tris-app-shell:has([data-tris-download-page]),
.tris-app-shell>main:has([data-tris-download-page]){background:#F3F3F3}
.tris-app-shell:has([data-tris-download-page])::after{
    content:"";position:absolute;inset:auto 0 0;
    height:calc(var(--tris-dock-bottom,40px) + 145px);
    background:linear-gradient(transparent,#F3F3F3 55%);
    pointer-events:none;z-index:30;
}
.tris-download-actions{
    left:var(--tris-nav-track-center,50%);
    width:min(calc(100% - 24px),var(--tris-nav-track-width,420px));
}
.tris-download-actions .tris-page-actions-inner{padding:0;gap:4px}
.tris-download-actions .tris-page-actions-content{flex:1}
.tris-download-actions .tris-action-primary{width:100%;text-decoration:none}
.tris-install{background:#fff;border-radius:24px;padding:24px;margin-top:12px}
.tris-install h2{font-size:21px;font-weight:650;margin-bottom:12px}
.tris-install>div{display:flex;align-items:center;gap:14px;padding:13px 0}
.tris-install>div+div{border-top:1px solid #f1f1f1}
.tris-install i{display:grid;place-items:center;width:34px;height:34px;flex-shrink:0;border-radius:50%;background:#F3F3F3;font-style:normal;font-weight:600}
.tris-install span{font-size:15px;font-weight:600}
.tris-install small{display:block;color:#888;font-size:13px;font-weight:400;margin-top:3px}
</style>

<div id="tris-download-status" role="status" aria-live="polite" hidden>
    <strong id="tris-download-title"></strong>
    <p id="tris-download-message"></p>
</div>

<style>
#tris-download-status{
    position:fixed;z-index:90;left:50%;
    transform:translateX(-50%);
    bottom:calc(env(safe-area-inset-bottom,0px) + 165px);
    width:min(calc(100% - 32px),360px);
    background:#213259;color:#fff;
    border-radius:18px;padding:16px 18px;
    font-size:14px;
}
#tris-download-status[hidden]{display:none}
#tris-download-status p{
    margin-top:5px;font-size:13px;
    opacity:.85;line-height:1.45
}
</style>

<script>
if (!window.__trisDownloadFeedback) {
    window.__trisDownloadFeedback = true;

    document.addEventListener('click', async function(e) {
        const a = e.target.closest('a[download]');
        const box = document.getElementById('tris-download-status');

        if (!a || !box || new URL(a.href).pathname !== '/download/android') return;

        const title = document.getElementById('tris-download-title');
        const message = document.getElementById('tris-download-message');

        box.hidden = false;
        title.textContent = 'Скачивание приложения';
        message.textContent = 'Проверь загрузки браузера или папку «Загрузки».';

        const plugin = window.Capacitor?.Plugins?.TrisReleaseDownload;

        if (typeof plugin?.start === 'function') {
            e.preventDefault();
            e.stopImmediatePropagation();

            try {
                await plugin.start({url:a.href});
                title.textContent = 'Загрузка началась';
                message.textContent = 'Следи за загрузкой в уведомлениях Android. APK появится в папке «Загрузки».';
            } catch {
                title.textContent = 'Не удалось начать загрузку';
                message.textContent = 'Открой страницу в обычном браузере и попробуй снова.';
            }
        }

        clearTimeout(window.__trisDownloadTimer);
        window.__trisDownloadTimer = setTimeout(() => {
            box.hidden = true;
        }, 8000);
    }, true);
}
</script>
