<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Actions\Rejection;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use Illuminate\Support\Str;

/**
 * Otázka, kterou odpověď Báry řemeslníkovi doopravdy položila nástrojem (`ask_for_decision`, ADR 0049 dodatek): pole
 * `question_cards` s ID čekajících karet, na které se ptala; prázdný seznam je otázka, která o žádné kartě není. Pole
 * chybí, když odpověď otázku nenese (neptala se, nebo kontrola odpověď nahradila jinou větou). Je to fakt o tom, co
 * odešlo, vedle rychlých odpovědí ({@see QuickReplies}); aplikace ho nedostává. Textu kód nerozumí (ADR 0041).
 */
final class QuestionCards
{
    public const string FIELD = 'question_cards';

    /**
     * Tvar pole v obsahu záznamu: seznam ID karet, i prázdný.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws Rejection
     */
    public static function validate(array $body): void
    {
        if (self::stored($body) === null) {
            throw new Rejection(EntryContent::INVALID, 'Pole '.self::FIELD.' musí být seznam ID karet.');
        }
    }

    /**
     * Karty otázky uložené v obsahu záznamu (ID malými písmeny); `null`, když odpověď otázku nenese.
     *
     * @param  array<string, mixed>  $body
     * @return list<string>|null
     */
    public static function stored(array $body): ?array
    {
        $ids = $body[self::FIELD] ?? null;
        if (! is_array($ids) || ! array_is_list($ids)) {
            return null;
        }
        $cards = [];
        foreach ($ids as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                return null;
            }
            $cards[] = strtolower($id);
        }

        return array_values(array_unique($cards));
    }
}
