<?php

namespace App\Services;

/**
 * Local work-domain intent expansion, not an embedding model or answer generator.
 * Each rule requires all cue groups to match complete words or their stems.
 */
final class SearchConcepts
{
    private const RULES = [
        ['cues' => ['отпуск|vacation|ferie'], 'terms' => ['отпуск']],
        ['cues' => ['выходн\p{L}*|отгул\p{L}*|riposo', 'взят\p{L}*|взять|прос\p{L}*|получ\p{L}*|оформ\p{L}*|нуж\p{L}*|хоч\p{L}*|как|день|дня|giorno'], 'terms' => ['выходной']],
        ['cues' => ['смен\p{L}*|график\p{L}*|расписани\p{L}*|turno|orario', 'меня\p{L}*|поменя\p{L}*|измен\p{L}*|перен\p{L}*|замен\p{L}*|сдвин\p{L}*|cambiare'], 'terms' => ['график', 'расписание']],
        ['cues' => ['зарплат\p{L}*|выплат\p{L}*|деньг\p{L}*|оплат\p{L}*|stipendio', 'задерж\p{L}*|приш\p{L}*|получ\p{L}*|начисл\p{L}*|вопрос\p{L}*|когда|где|не|manc\p{L}*'], 'terms' => ['зарплата']],
        ['cues' => ['перчат\p{L}*|guanti'], 'terms' => ['перчатки']],
        ['cues' => ['пылесос\p{L}*|aspirapolvere'], 'terms' => ['пылесос']],
        ['cues' => ['стирал\p{L}*|lavatrice'], 'terms' => ['стиральная машина', 'стирал']],
        ['cues' => ['интернет\p{L}*|вайфай|wifi|wi-fi|роутер\p{L}*|router'], 'terms' => ['wi-fi', 'интернет']],
        ['cues' => ['плесен\p{L}*|плеснь|грибок|грибк\p{L}*|muffa'], 'terms' => ['плесен', 'плесень']],
        ['cues' => ['известков\p{L}*|накип\p{L}*|calcare'], 'terms' => ['известков', 'накип']],
        ['cues' => ['бел\p{L}*', 'налет\p{L}*', 'душ\p{L}*|кран\p{L}*|стекл\p{L}*|сантехник\p{L}*'], 'terms' => ['известков', 'налет']],
        ['cues' => ['жир\p{L}*|маслян\p{L}*|масля\p{L}*|unto', 'пятн\p{L}*|налет\p{L}*|плит\p{L}*|духов\p{L}*|отмы\p{L}*|убра\p{L}*|удал\p{L}*|pulire'], 'terms' => ['жир', 'обезжирив']],
        ['cues' => ['ключ(?:и|ей|а|у|ом|е|ам|ами|ах)?|chiavi', 'потер\p{L}*|забы\p{L}*|замен\p{L}*|найти|где|smarr\p{L}*'], 'terms' => ['ключи', 'ключ']],
        ['cues' => ['постель\p{L}*|простын\p{L}*|пододеяльник\p{L}*|наволоч\p{L}*|lenzuola'], 'terms' => ['постельное белье', 'белье']],
        ['cues' => ['инвентар\p{L}*|расходник\p{L}*|материал\p{L}*', 'заказ\p{L}*|пополн\p{L}*|законч\p{L}*|нуж\p{L}*|достав\p{L}*'], 'terms' => ['инвентарь']],
        ['cues' => ['антикапл\p{L}*|antigoccia|анти гочча'], 'terms' => ['антикапля', 'antigoccia']],
        ['cues' => ['провер\p{L}*|контрол\p{L}*', 'качеств\p{L}*|результат\p{L}*|истори\p{L}*|оценк\p{L}*'], 'terms' => ['контроли']],
    ];

    public static function alternatives(string $query): array
    {
        $query = AcademySearch::normalize($query);

        // Identifiers, addresses with numbers, URLs and short prefixes stay literal.
        if (mb_strlen($query) < 4 || mb_strlen($query) > 160 || preg_match('/[\p{N}@#\/]/u', $query)) {
            return [];
        }

        $matched = [];
        foreach (self::RULES as $rule) {
            foreach ($rule['cues'] as $cue) {
                if (!preg_match('/(?<![\p{L}\p{N}])(?:'.$cue.')(?![\p{L}\p{N}])/u', $query)) {
                    continue 2;
                }
            }
            $matched[] = $rule['terms'];
        }

        // Do not guess which topic the user meant when multiple concepts match.
        if (count($matched) !== 1) {
            return [];
        }

        return array_values(array_filter($matched[0], fn ($term) => $term !== $query));
    }
}
