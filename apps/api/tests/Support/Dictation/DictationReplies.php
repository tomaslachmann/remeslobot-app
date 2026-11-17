<?php

namespace Tests\Support\Dictation;

use App\Domain\Ai\Reply;

/**
 * Odpovědi modelu v okně diktátu podle strict schémat (`WindowSchemas`): první okno řekne druh
 * věty a komu (Router), další okna změny slotů druhu věty.
 */
final class DictationReplies
{
    /** @param  array<string, mixed>|null  $who */
    public static function router(string $kind, ?array $who): Reply
    {
        return self::json(['sentence_kind' => $kind, 'who' => $who]);
    }

    /**
     * Změny termínu (druh věty bez řádků) s prázdnými seznamy, které případ nepřepíše.
     *
     * @param  array<string, mixed>  $output
     */
    public static function appointment(array $output = []): Reply
    {
        return self::json([...['sentence_kind' => 'appointment', 'changes' => [], 'corrections' => [], 'questions' => [], 'remainder' => ''], ...$output]);
    }

    /**
     * Změny faktury (druh věty s řádky) s prázdnými seznamy, které případ nepřepíše.
     *
     * @param  array<string, mixed>  $output
     */
    public static function invoice(array $output = []): Reply
    {
        return self::withRows('invoice', $output);
    }

    /**
     * Změny druhu věty `$kind` s řádky (položka ceníku, testovací druh) s prázdnými seznamy, které
     * případ nepřepíše.
     *
     * @param  array<string, mixed>  $output
     */
    public static function withRows(string $kind, array $output = []): Reply
    {
        return self::json([...['sentence_kind' => $kind, 'changes' => [], 'new_rows' => [], 'corrections' => [], 'questions' => [], 'remainder' => ''], ...$output]);
    }

    /** @return array{kind: string, said: string} */
    public static function about(string $said): array
    {
        return ['kind' => 'text', 'said' => $said];
    }

    /** @param  array<string, mixed>  $output */
    private static function json(array $output): Reply
    {
        return Reply::withText(json_encode($output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
