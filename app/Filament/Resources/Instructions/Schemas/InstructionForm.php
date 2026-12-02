<?php

namespace App\Filament\Resources\Instructions\Schemas;

use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class InstructionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('Инструкция')
                ->tabs([
                    Tab::make('Основное')
                        ->schema([
                            Section::make('Данные статьи')
                                ->schema([
                                    Grid::make(2)->schema([
                                        TextInput::make('title')
                                            ->label('Заголовок')
                                            ->required()
                                            ->live(onBlur: true)
                                            ->afterStateUpdated(function ($state, callable $set, string $operation): void {
                                                if ($operation === 'create') {
                                                    $set('slug', Str::slug((string) $state));
                                                }
                                            }),

                                        TextInput::make('slug')
                                            ->label('Slug')
                                            ->required()
                                            ->unique(ignoreRecord: true)
                                            ->disabledOn('edit'),
                                    ]),

                                    TagsInput::make('telegram_keywords')
                                        ->label('Поисковые слова')
                                        ->separator(',')
                                        ->placeholder('Введите слово или фразу')
                                        ->helperText('Дополнительные поисковые слова для базы знаний и Telegram. Нажмите Enter, чтобы добавить.')
                                        ->columnSpanFull(),

                                    Select::make('tags')
                                        ->label('Теги знаний')
                                        ->multiple()
                                        ->relationship('tags', 'name')
                                        ->searchable()
                                        ->preload()
                                        ->createOptionForm([
                                            TextInput::make('name')
                                                ->label('Название тега (без #)')
                                                ->required()
                                                ->maxLength(80)
                                                ->unique(table: \App\Models\Tag::class, column: 'name'),
                                        ])
                                        ->createOptionUsing(function (array $data): int {
                                            $name = Str::lower(trim(ltrim(trim($data['name']), '#')));
                                            $slug = Str::slug($name);
                                            if ($slug === '') {
                                                throw \Illuminate\Validation\ValidationException::withMessages([
                                                    'name' => 'Укажите название буквами или цифрами.',
                                                ]);
                                            }

                                            return \App\Models\Tag::firstOrCreate(['slug' => $slug], ['name' => $name])->getKey();
                                        })
                                        ->helperText('Используйте существующие теги. Они связывают материалы независимо от категории.')
                                        ->columnSpanFull(),

                                    Textarea::make('short_description')
                                        ->label('Краткое описание')
                                        ->rows(3)
                                        ->columnSpanFull(),

                                    Grid::make(2)->schema([
                                        Select::make('instruction_category_id')
                                            ->label('Основная категория')
                                            ->helperText('Определяет основное расположение и действующие ограничения видимости.')
                                            ->relationship('category', 'title')
                                            ->searchable()
                                            ->preload(),

                                        Select::make('status')
                                            ->label('Статус')
                                            ->options([
                                                'draft' => 'Черновик',
                                                'published' => 'Опубликована',
                                                'archived' => 'Архив',
                                            ])
                                            ->default('draft')
                                            ->required(),
                                    ]),

                                    Select::make('additionalCategories')
                                        ->label('Дополнительные категории')
                                        ->multiple()
                                        ->relationship('additionalCategories', 'title')
                                        ->searchable()
                                        ->preload()
                                        ->helperText('Одна запись может находиться в нескольких разделах без копирования. Основную категорию повторять не нужно. Доступ не расширяется.')
                                        ->columnSpanFull(),

                                    Select::make('importance')
                                        ->label('Важность')
                                        ->options(\App\Models\Instruction::IMPORTANCE_OPTIONS)
                                        ->default('normal')
                                        ->required()
                                        ->helperText('Пока только классификация; подтверждение ознакомления не требуется.'),

                                    FileUpload::make('cover_image')
                                        ->label('Обложка')
                                        ->image()
                                        ->disk('public')
                                        ->directory('instructions/covers')
                                        ->columnSpanFull(),

                                    Grid::make(3)->schema([
                                        TextInput::make('emoji')
                                            ->label('Emoji')
                                            ->maxLength(10),

                                        TextInput::make('icon')
                                            ->label('Иконка')
                                            ->placeholder('heroicon-o-document-text'),

                                        ColorPicker::make('color')
                                            ->label('Цвет'),
                                    ]),

                                    Grid::make(3)->schema([
                                        Toggle::make('is_featured')
                                            ->label('Закрепить'),

                                        Toggle::make('is_public')
                                            ->label('Публичная')
                                            ->default(true),

                                        Toggle::make('is_emergency_safe')
                                            ->label('Разрешена для Emergency TRIS')
                                            ->helperText('Публикуйте во внешней аварийной версии только после проверки инструкции на пароли, коды доступа и личные данные.')
                                            ->default(false),

                                        TextInput::make('sort_order')
                                            ->label('Сортировка')
                                            ->numeric()
                                            ->default(0),
                                    ]),

                                    DateTimePicker::make('published_at')
                                        ->label('Дата публикации'),
                                ]),
                        ]),

                    Tab::make('Контент')
                        ->schema([
                            Section::make('Конструктор статьи')
                                ->description('Собери инструкцию из готовых блоков.')
                                ->schema([
                                    Builder::make('blocks')
                                        ->label('Блоки')
                                        ->columnSpanFull()
                                        ->reorderable()
                                        ->collapsible()
                                        ->cloneable()
                                        ->blocks([
                                            Block::make('hero')
                                                ->label('Вступление')
                                                ->schema([
                                                    TextInput::make('title')
                                                        ->label('Заголовок'),

                                                    Textarea::make('description')
                                                        ->label('Описание')
                                                        ->rows(3),

                                                    TextInput::make('badge')
                                                        ->label('Бейдж')
                                                        ->placeholder('Например: 3 минуты'),
                                                ]),

                                            Block::make('text')
                                                ->label('Текст')
                                                ->schema([
                                                    TextInput::make('title')
                                                        ->label('Заголовок'),

                                                    RichEditor::make('content')
                                                        ->label('Текст')
                                                        ->columnSpanFull(),
                                                ]),

                                            Block::make('warning')
                                                ->label('Важный блок')
                                                ->schema([
                                                    TextInput::make('title')
                                                        ->label('Заголовок')
                                                        ->default('Важно'),

                                                    Textarea::make('content')
                                                        ->label('Текст')
                                                        ->rows(4),

                                                    Select::make('type')
                                                        ->label('Тип')
                                                        ->options([
                                                            'info' => 'Информация',
                                                            'warning' => 'Предупреждение',
                                                            'danger' => 'Критично',
                                                            'success' => 'Успешно',
                                                        ])
                                                        ->default('warning'),

                                                    View::make('filament.instructions.callout-preview')
                                                        ->viewData(fn (Get $get): array => [
                                                            'type' => $get('type') ?? 'warning',
                                                            'title' => $get('title') ?? '',
                                                            'content' => $get('content') ?? '',
                                                        ])
                                                        ->columnSpanFull(),
                                                ]),

                                            Block::make('steps')
                                                ->label('Шаги')
                                                ->schema([
                                                    TextInput::make('title')
                                                        ->label('Заголовок')
                                                        ->default('Пошаговая инструкция'),

                                                    Repeater::make('items')
                                                        ->label('Шаги')
                                                        ->schema([
                                                            TextInput::make('title')
                                                                ->label('Название шага')
                                                                ->required(),

                                                            Textarea::make('text')
                                                                ->label('Описание')
                                                                ->rows(3),
                                                        ])
                                                        ->addActionLabel('Добавить шаг')
                                                        ->reorderable()
                                                        ->columnSpanFull(),
                                                ]),

                                            Block::make('checklist')
                                                ->label('Чеклист')
                                                ->schema([
                                                    TextInput::make('title')
                                                        ->label('Заголовок')
                                                        ->default('Проверьте перед отправкой'),

                                                    Repeater::make('items')
                                                        ->label('Пункты')
                                                        ->schema([
                                                            TextInput::make('text')
                                                                ->label('Пункт')
                                                                ->required(),
                                                        ])
                                                        ->addActionLabel('Добавить пункт')
                                                        ->reorderable()
                                                        ->columnSpanFull(),
                                                ]),

                                            Block::make('faq')
                                                ->label('FAQ')
                                                ->schema([
                                                    TextInput::make('title')
                                                        ->label('Заголовок')
                                                        ->default('Частые вопросы'),

                                                    Repeater::make('items')
                                                        ->label('Вопросы')
                                                        ->schema([
                                                            TextInput::make('question')
                                                                ->label('Вопрос')
                                                                ->required(),

                                                            Textarea::make('answer')
                                                                ->label('Ответ')
                                                                ->rows(3)
                                                                ->required(),
                                                        ])
                                                        ->addActionLabel('Добавить вопрос')
                                                        ->reorderable()
                                                        ->columnSpanFull(),
                                                ]),

                                            Block::make('tips')
                                                ->label('Советы')
                                                ->schema([
                                                    TextInput::make('title')
                                                        ->label('Заголовок')
                                                        ->default('Полезные советы'),

                                                    Repeater::make('items')
                                                        ->label('Советы')
                                                        ->schema([
                                                            TextInput::make('text')
                                                                ->label('Совет')
                                                                ->required(),
                                                        ])
                                                        ->addActionLabel('Добавить совет')
                                                        ->reorderable()
                                                        ->columnSpanFull(),
                                                ]),

                                            Block::make('image')
                                                ->label('Изображение')
                                                ->schema([
                                                    FileUpload::make('image')
                                                        ->label('Изображение')
                                                        ->image()
                                                        ->disk('public')
                                                        ->directory('instructions/content'),

                                                    TextInput::make('caption')
                                                        ->label('Подпись'),
                                                ]),

                                            Block::make('video')
                                                ->label('Видео')
                                                ->schema([
                                                    TextInput::make('url')
                                                        ->label('Ссылка на видео')
                                                        ->url(),

                                                    TextInput::make('title')
                                                        ->label('Название видео'),
                                                ]),

                                            Block::make('links')
                                                ->label('Ссылки')
                                                ->schema([
                                                    TextInput::make('title')
                                                        ->label('Заголовок')
                                                        ->default('Смотрите также'),

                                                    Repeater::make('items')
                                                        ->label('Ссылки')
                                                        ->schema([
                                                            TextInput::make('label')
                                                                ->label('Название')
                                                                ->required(),

                                                            TextInput::make('url')
                                                                ->label('Ссылка')
                                                                ->required(),
                                                        ])
                                                        ->addActionLabel('Добавить ссылку')
                                                        ->reorderable()
                                                        ->columnSpanFull(),
                                                ]),
                                        ]),
                                ]),
                        ]),
                ])
                ->columnSpanFull(),
        ]);
    }
}
