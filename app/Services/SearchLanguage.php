<?php

namespace App\Services;

final class SearchLanguage
{
    /** Conservative phrase aliases: no inferred instructions or generated answers. */
    private const ALIASES = [
        'не пришли деньги' => 'зарплата', 'не пришла зарплата' => 'зарплата',
        'хочу отдохнуть' => 'выходной', 'день отдыха' => 'выходной', 'отгул' => 'выходной',
        'не выходит пятно' => 'пятно', 'не отмывается пятно' => 'пятно',
        'стиралка' => 'стиральная машина', 'не работает стиралка' => 'стиральная машина',
        'закончились перчатки' => 'перчатки', 'нужны перчатки' => 'перчатки',
        'сломался пылесос' => 'пылесос', 'не работает пылесос' => 'пылесос',
        'не работает интернет' => 'wi-fi', 'нет интернета' => 'wi-fi',
        'хочу в отпуск' => 'отпуск', 'нужен отпуск' => 'отпуск',
        'нужен выходной' => 'выходной', 'хочу выходной' => 'выходной',
        'нужно поменять смену' => 'график', 'хочу изменить график' => 'график',
        'вайфай' => 'wi-fi', 'вай фай' => 'wi-fi', 'анти гочча' => 'antigoccia',
    ];

    public static function alternatives(string $needle): array
    {
        $needle = AcademySearch::normalize($needle);
        $latin = preg_split('//u', 'qwertyuiop[]asdfghjkl;\'zxcvbnm,.', -1, PREG_SPLIT_NO_EMPTY);
        $russian = preg_split('//u', 'йцукенгшщзхъфывапролджэячсмитьбю', -1, PREG_SPLIT_NO_EMPTY);
        $variants = [self::ALIASES[$needle] ?? null];
        if (mb_strlen($needle) >= 3 && preg_match('/[a-z]/', $needle) && !preg_match('/[а-я]/u', $needle)) {
            $variants[] = strtr($needle, array_combine($latin, $russian));
        } elseif (mb_strlen($needle) >= 3 && preg_match('/[а-я]/u', $needle) && !preg_match('/[a-z]/', $needle)) {
            $variants[] = strtr($needle, array_combine($russian, $latin));
        }
        foreach ($variants as $variant) {
            if ($variant && isset(self::ALIASES[$variant])) $variants[] = self::ALIASES[$variant];
        }
        return array_values(array_unique(array_filter($variants, fn ($value) => $value && $value !== $needle)));
    }

    /** At most one Unicode insertion, deletion, replacement or adjacent transposition. */
    public static function oneEdit(string $a, string $b): bool
    {
        $a = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $b = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $n = count($a); $m = count($b);
        if (abs($n - $m) > 1) return false;
        if ($n > $m) { [$a, $b] = [$b, $a]; [$n, $m] = [$m, $n]; }
        $i = 0;
        while ($i < $n && $a[$i] === $b[$i]) $i++;
        if ($i === $n) return true;
        if ($n !== $m) return array_slice($a, $i) === array_slice($b, $i + 1);
        if (array_slice($a, $i + 1) === array_slice($b, $i + 1)) return true;
        return $i + 1 < $n && $a[$i] === $b[$i + 1] && $a[$i + 1] === $b[$i]
            && array_slice($a, $i + 2) === array_slice($b, $i + 2);
    }

    public static function fuzzy(string $needle, mixed ...$fields): bool
    {
        if (AcademySearch::matches($needle, ...$fields)) return true;
        $needle = AcademySearch::normalize($needle);
        if (!preg_match('/^\p{L}{5,40}$/u', $needle)) return false;
        $haystack = implode(' ', array_map(fn ($value) => AcademySearch::normalize($value), $fields));
        $words = array_slice(preg_split('/[^\p{L}]+/u', mb_substr($haystack, 0, 12000), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 1000);
        foreach (array_unique($words) as $word) {
            if (abs(mb_strlen($word) - mb_strlen($needle)) <= 1 && self::oneEdit($needle, $word)) return true;
        }
        return false;
    }
}
