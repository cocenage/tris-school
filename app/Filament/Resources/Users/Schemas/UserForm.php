<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Models\User;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Доступ и роль')
                    ->description('Главное: может ли пользователь заходить на сайт, какая у него роль и работает ли он сейчас')
                    ->schema([
                        Select::make('status')
                            ->label('Доступ к сайту')
                            ->options([
                                'new' => 'Анкета не отправлена',
                                'pending' => 'Ожидает доступ',
                                'approved' => 'Доступ разрешён',
                                'rejected' => 'Доступ запрещён',
                            ])
                            ->required()
                            ->default('pending')
                            ->native(false),

                        Select::make('role')
                            ->label('Роль')
                            ->options([
                                'cleaner' => 'Клинер',
                                'supervisor' => 'Супервайзер',
                                'admin' => 'Администратор',
                            ])
                            ->required()
                            ->live()
                            ->native(false),

                        Toggle::make('is_active')
                            ->label('Работает в компании')
                            ->default(true)
                            ->helperText('Выключи, если сотрудник уволен или больше не работает'),

                        Toggle::make('dip')
                            ->label('DIP')
                            ->default(false)
                             ->helperText('Выключи, если сотрудник Dip'),
                    ])
                    ->columns(2),

                Section::make('Отдел качества')
                    ->description('Рабочий профиль, который видят клинеры. Контакты заполняются отдельно от личной анкеты.')
                    ->visible(fn (Get $get): bool => $get('role') === 'supervisor' && \Illuminate\Support\Facades\Schema::hasColumn('users', 'quality_visible'))
                    ->schema([
                        Toggle::make('quality_visible')->label('Показывать в отделе качества')->default(true),
                        TextInput::make('quality_sort')->label('Порядок отображения')->integer()->minValue(0)->maxValue(100000)->default(0)->required(),
                        TextInput::make('quality_name')->label('Отображаемое имя')->maxLength(100)->helperText('Если пусто, используется имя профиля.'),
                        TextInput::make('quality_specialization')->label('Специализация')->maxLength(160),
                        Textarea::make('quality_duties')->label('Направления работы')->rows(4)->maxLength(1600)->helperText('Каждое направление с новой строки. До 12 пунктов.')->columnSpanFull(),
                        Textarea::make('quality_bio')->label('Описание сотрудника')->rows(4)->maxLength(1600)->columnSpanFull(),
                        TextInput::make('quality_phone')->label('Рабочий телефон')->tel()->maxLength(40)->regex('/^\+?[0-9\s().-]{6,40}$/D'),
                        TextInput::make('quality_telegram')->label('Рабочий Telegram')->maxLength(64)->regex('/^@?[a-zA-Z][a-zA-Z0-9_]{4,31}$/D'),
                    ])
                    ->columns(2),

                Section::make('Личная информация')
                    ->schema([
                        Placeholder::make('current_profile_avatar')
                            ->label('Текущий аватар')
                            ->visible(fn (?User $record): bool => $record !== null)
                            ->content(fn (?User $record) => $record?->avatar_url
                                ? new HtmlString('<img src="'.e($record->avatar_url).'" alt="Аватар" class="h-20 w-20 rounded-full object-cover" />')
                                : 'Фото не установлено'),
                        FileUpload::make('profile_avatar_path')
                            ->label('Фото профиля')
                            ->visible(fn (?User $record): bool => $record !== null && auth()->user()?->isAdmin() === true && \Illuminate\Support\Facades\Schema::hasColumn('users', 'profile_avatar_path'))
                            ->disk('public')
                            ->directory(fn (?User $record): string => 'profile-avatars/'.$record?->id)
                            ->visibility('public')
                            ->image()
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->maxSize(5120)
                            ->preventFilePathTampering()
                            ->getUploadedFileNameForStorageUsing(fn (\Livewire\Features\SupportFileUploads\TemporaryUploadedFile $file): string => (string) \Illuminate\Support\Str::uuid().'.'.match ($file->getMimeType()) {
                                'image/png' => 'png',
                                'image/webp' => 'webp',
                                default => 'jpg',
                            })
                            ->helperText('Используется во всех профилях, в том числе в отделе качества. Если убрать фото, будет использован аватар Telegram.'),

                        Placeholder::make('tris_id_display')
                            ->label('TRIS ID')
                            ->content(fn (?User $record): string => $record?->tris_id ?? 'Присваивается автоматически'),

                        Placeholder::make('registration_summary')
                            ->label('Анкета сотрудника')
                            ->visible(fn (?User $record): bool => ! empty($record?->registration_data))
                            ->content(fn (?User $record): string => collect($record?->registration_data ?? [])
                                ->except('phone')
                                ->map(fn ($value, $key) => (['name' => 'Имя и фамилия', 'contact_phone' => 'Контактный телефон', 'contact_username' => 'Контактный Telegram', 'residence_area' => 'Район проживания', 'first_name' => 'Имя', 'last_name' => 'Фамилия', 'birthday' => 'Дата рождения', 'requested_role' => 'Запрошенная должность', 'city' => 'Город / зона', 'work_started_at' => 'Начало работы', 'supervisor' => 'Супервайзер'][$key] ?? $key).': '.(string) $value)
                                ->implode(' · ')),

                        TextInput::make('name')
                            ->label('ФИО')
                            ->required()
                            ->maxLength(255),

                        Select::make('residence_zone')
                            ->label('Зона проживания')
                            ->options(array_combine(range(1, 6), range(1, 6)))
                            ->placeholder('Не указана')
                            ->nullable()
                            ->native(false)
                            ->helperText('Не путать с рабочим районом. Оставьте пустым, если зона неизвестна.')
                            ->visible(fn (): bool => auth()->user()?->isAdmin() ?? false)
                            ->dehydrated(fn (): bool => auth()->user()?->isAdmin() ?? false),

                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->maxLength(255),

                        DatePicker::make('birthday')
                            ->label('Дата рождения')
                            ->displayFormat('d.m.Y')
                            ->format('Y-m-d')
                            ->placeholder('дд.мм.гггг')
                            ->native(true),

                        DatePicker::make('work_started_at')
                            ->label('Начало работы')
                            ->displayFormat('d.m.Y')
                            ->format('Y-m-d')
                            ->placeholder('дд.мм.гггг')
                            ->required()
                            ->native(true)
                            ->default(fn () => now()->toDateString())
                            ->afterStateHydrated(function ($component, $state, $record) {
                                if (filled($state)) {
                                    return;
                                }

                                if ($record?->created_at) {
                                    $component->state($record->created_at->toDateString());
                                    return;
                                }

                                $component->state(now()->toDateString());
                            }),

                        Textarea::make('work_started_at_reason')
                            ->label('Причина изменения даты начала работы')
                            ->rows(2)
                            ->maxLength(1000)
                            ->dehydrated(false)
                            ->visible(fn (Get $get, ?User $record): bool => $record !== null
                                && ($get('work_started_at') ?: null) !== $record->work_started_at?->toDateString())
                            ->required(fn (Get $get, ?User $record): bool => $record !== null
                                && ($get('work_started_at') ?: null) !== $record->work_started_at?->toDateString()),
                    ])
                    ->columns(2),


 Section::make('Настройки')
                    ->description('Выходные дни, зарплаты и тд')
                    ->schema([
CheckboxList::make('weekend_days')
    ->label('Выходные дни')
    ->options([
        1 => 'Понедельник',
        2 => 'Вторник',
        3 => 'Среда',
        4 => 'Четверг',
        5 => 'Пятница',
        6 => 'Суббота',
        7 => 'Воскресенье',
    ])
    ->columns(2)
    ->disabled()
    ->dehydrated(false)
    ->helperText('Меняйте график на вкладке «История графика» — изменения сохраняются с датой вступления в силу.'),

        ])
                    ->columns(2),

                Section::make('Telegram')
                    ->description('Данные, которые пришли из Telegram Mini App')
                    ->schema([
                        Placeholder::make('avatar_preview')
                            ->label('Аватар')
                            ->content(function ($record) {
                                if (! $record?->avatar_url) {
                                    return 'Нет аватара';
                                }

                                return new HtmlString(
                                    '<img src="' . e($record->avatar_url) . '" class="h-20 w-20 rounded-full object-cover ring-2 ring-gray-200" />'
                                );
                            }),

                        TextInput::make('telegram_username')
                            ->label('Username')
                            ->prefix('@')
                            ->maxLength(255),

                        TextInput::make('telegram_id')
                            ->label('Telegram ID')
                            ->maxLength(255)
                            ->disabled()
                            ->dehydrated(true),

                        TextInput::make('telegram_first_name')
                            ->label('Имя в Telegram')
                            ->maxLength(255),

                        TextInput::make('telegram_last_name')
                            ->label('Фамилия в Telegram')
                            ->maxLength(255),

                        TextInput::make('telegram_photo_url')
                            ->label('Telegram photo URL')
                            ->maxLength(1000)
                            ->disabled()
                            ->dehydrated(true),

                        TextInput::make('telegram_avatar_path')
                            ->label('Путь к аватару')
                            ->maxLength(255)
                            ->disabled()
                            ->dehydrated(true),

                        TextInput::make('telegram_login_source')
                            ->label('Источник входа')
                            ->maxLength(255)
                            ->disabled()
                            ->dehydrated(true),
                            
                    ])
                    ->columns(2),



                Section::make('Доступ к типам календаря')
                    ->description('Какие типы событий пользователь будет видеть в календаре')
                    ->schema([
                        Toggle::make('calendar_workflow')
                            ->label('Рабочие процессы')
                            ->dehydrated(false),

                        Toggle::make('calendar_finance')
                            ->label('Финансы')
                            ->dehydrated(false),

                        Toggle::make('calendar_holiday')
                            ->label('Праздники')
                            ->dehydrated(false),

          Toggle::make('calendar_peak')
    ->label('Пики загрузки')
    ->default(true)
    ->dehydrated(false),

Toggle::make('calendar_vacation')
    ->label('Выходные и отпуска')
    ->default(true)
    ->dehydrated(false),

Toggle::make('calendar_strike')
    ->label('Забастовки')
    ->default(true)
    ->dehydrated(false),
                    ])
                    ->columns(2),

                Section::make('Доступ к панелям')
                    ->description('Админ видит все панели автоматически. Для остальных доступ выдаётся здесь')
                    ->schema([
                        Toggle::make('access_finance')
                            ->label('Финансы')
                       ,

                        Toggle::make('access_education')
                            ->label('Обучение')
                            ->helperText('Контроли, коучинги и календари')
                       ,
                    ])
                    ->columns(2),

                Section::make('Системная информация')
                    ->description('Технические данные пользователя. Обычно редактировать их не нужно')
                    ->schema([
                        Placeholder::make('id')
                            ->label('ID')
                            ->content(fn ($record) => $record?->id ?? 'Новый пользователь'),

                        Placeholder::make('approved_at')
                            ->label('Доступ одобрен')
                            ->content(fn ($record) => $record?->approved_at?->format('d.m.Y H:i') ?? 'Нет'),

                        Placeholder::make('approved_by')
                            ->label('Кем одобрен')
                            ->content(fn ($record) => $record?->approved_by ?? 'Нет'),

                        Placeholder::make('last_login_at')
                            ->label('Последний вход')
                            ->content(fn ($record) => $record?->last_login_at?->format('d.m.Y H:i') ?? 'Нет'),

                        Placeholder::make('telegram_write_access_granted_at')
                            ->label('Доступ к сообщениям Telegram')
                            ->content(fn ($record) => $record?->telegram_write_access_granted_at?->format('d.m.Y H:i') ?? 'Нет'),

                        Placeholder::make('telegram_last_auth_at')
                            ->label('Последняя авторизация Telegram')
                            ->content(fn ($record) => $record?->telegram_last_auth_at?->format('d.m.Y H:i') ?? 'Нет'),

                        Placeholder::make('email_verified_at')
                            ->label('Email подтверждён')
                            ->content(fn ($record) => $record?->email_verified_at?->format('d.m.Y H:i') ?? 'Нет'),

                        Placeholder::make('created_at')
                            ->label('Создан')
                            ->content(fn ($record) => $record?->created_at?->format('d.m.Y H:i') ?? 'Нет'),

                        Placeholder::make('updated_at')
                            ->label('Обновлён')
                            ->content(fn ($record) => $record?->updated_at?->format('d.m.Y H:i') ?? 'Нет'),
                    ])
                    ->columns(3),
            ]);
    }
}
