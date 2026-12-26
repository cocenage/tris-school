<?php

namespace App\Filament\Resources\Users\Support;

final class UserCardFields
{
    public const SESSION_KEY = 'academy.users.card_fields';

    public static function options(): array
    {
        return [
            'role' => 'Роль',
            'birthday' => 'День рождения',
            'anniversary' => 'Годовщина работы',
            'active' => 'Активность',
            'status' => 'Доступ',
            'dip' => 'DIP',
            'telegram' => 'Telegram',
            'email' => 'Email',
            'started' => 'Дата начала работы',
            'last_login' => 'Последний вход',
            'avatar' => 'Фото',
        ];
    }

    public static function defaults(): array
    {
        return ['role', 'birthday', 'anniversary'];
    }

    public static function normalize(mixed $fields): array
    {
        return is_array($fields) ? array_values(array_intersect(array_keys(self::options()), array_filter($fields, 'is_string'))) : self::defaults();
    }

    public static function selected(): array
    {
        return self::normalize(session()->get(self::SESSION_KEY, self::defaults()));
    }
}
