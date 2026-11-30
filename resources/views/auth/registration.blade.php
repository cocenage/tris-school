<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TRIS — Анкета сотрудника</title>
    @if(app()->environment('mobiledev'))
        <link rel="stylesheet" href="{{ asset('css/tris-auth-wave.css').'?v='.filemtime(public_path('css/tris-auth-wave.css')) }}">
    @endif
</head>
<body>
    <main @if(app()->environment('mobiledev')) class="tris-auth-document" @endif>
        @if(app()->environment('mobiledev'))
                    <x-mobile.auth-wave :progress="25" state="registration" label="Заполнение анкеты" />
                @endif
        <h1>Анкета сотрудника</h1>
        <p>Заполните все поля, чтобы отправить заявку на доступ.</p>

        @if ($errors->any())
            <ul role="alert">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        <form action="{{ route('access.registration.store') }}" method="POST" id="tris-registration-form">
            @csrf
            <p><label>Имя <input name="first_name" required maxlength="100" value="{{ old('first_name', $user->telegram_first_name) }}" autocomplete="given-name"></label></p>
            <p><label>Фамилия <input name="last_name" required maxlength="100" value="{{ old('last_name', $user->telegram_last_name) }}" autocomplete="family-name"></label></p>
            <p><label>Дата рождения <input name="birthday" type="date" required value="{{ old('birthday') }}"></label></p>
            <p><label>Должность
                <select name="requested_role" required>
                    <option value="">Выберите должность</option>
                    <option value="cleaner" @selected(old('requested_role') === 'cleaner')>Клинер</option>
                    <option value="supervisor" @selected(old('requested_role') === 'supervisor')>Супервайзер</option>
                </select>
            </label></p>
            <p><label>Город / зона <input name="city" required maxlength="120" value="{{ old('city') }}"></label></p>
            <p><label>Дата начала работы <input name="work_started_at" type="date" required value="{{ old('work_started_at') }}"></label></p>
            <p><label>Супервайзер <input name="supervisor" required maxlength="150" value="{{ old('supervisor') }}"></label></p>
            <button type="submit">Отправить заявку</button>
        </form>

        <form action="{{ route('logout') }}" method="POST">
            @csrf
            <button type="submit">Выйти</button>
        </form>
    </main>
    @if(app()->environment('mobiledev'))
    <script>
        (() => {
            const form = document.getElementById('tris-registration-form');
            const wave = document.querySelector('[data-tris-auth-wave]');
            if (!form || !wave) return;
            const fields = [...form.querySelectorAll('[required]')];
            const update = () => {
                const count = fields.filter(field => field.value.trim() && field.validity.valid).length;
                const progress = 25 + Math.round(55 * count / Math.max(1, fields.length));
                wave.style.setProperty('--wave-progress', progress + '%');
                wave.setAttribute('aria-label', 'Анкета: заполнено ' + count + ' из ' + fields.length + ' полей');
                wave.setAttribute('aria-valuenow', String(progress));
            };
            form.addEventListener('input', update);
            form.addEventListener('change', update);
            update();
        })();
    </script>
    @endif
</body>
</html>
