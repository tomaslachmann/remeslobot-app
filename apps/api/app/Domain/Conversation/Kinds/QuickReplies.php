<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;

/**
 * Rychlé odpovědi pod zprávou Báry (#1816, ADR 0049 zásada 8): 2 až 4 krátké věty v 1. osobě řemeslníka, které
 * k odpovědi připojila. Patří k té zprávě, nejsou to karty, nic nečeká a nemají stav. Uložené jsou v obsahu
 * odpovědi (`quick_replies`), aplikace je dostane jen u zprávy, po které nepřišla další. Kód hlídá jen tvar
 * (počet a délku), textu nerozumí (ADR 0041); ťuknutí je obyčejná zpráva řemeslníka, nic neschvaluje.
 */
final class QuickReplies
{
    public const string FIELD = 'quick_replies';

    public const int MIN = 2;

    public const int MAX = 4;

    /** Znaků na jednu odpověď; výzkum UX (#1814) udává 20 až 25, ale „Omluv se a nabídni jiný čas“ z tabulky ticketu má 27. */
    public const int MAX_LENGTH = 40;

    /**
     * Tvar seznamu odpovědí: 2 až 4 různé neprázdné texty do {@see self::MAX_LENGTH} znaků.
     *
     * @return list<string>
     *
     * @throws Rejection
     */
    public static function check(mixed $replies): array
    {
        $list = PayloadFields::texts(['replies' => $replies], 'replies', EntryContent::INVALID);

        if (count($list) < self::MIN || count($list) > self::MAX) {
            throw new Rejection(EntryContent::INVALID, sprintf('Rychlých odpovědí je %d až %d.', self::MIN, self::MAX));
        }
        foreach ($list as $reply) {
            if (mb_strlen($reply) > self::MAX_LENGTH) {
                throw new Rejection(EntryContent::INVALID, sprintf('Rychlá odpověď má nejvýš %d znaků.', self::MAX_LENGTH));
            }
        }

        return $list;
    }

    /**
     * Tvar pole v obsahu záznamu.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws Rejection
     */
    public static function validate(array $body): void
    {
        self::check($body[self::FIELD] ?? null);
    }

    /**
     * Rychlé odpovědi uložené v obsahu záznamu; `null`, když je záznam nemá.
     *
     * @param  array<string, mixed>  $body
     * @return list<string>|null
     */
    public static function stored(array $body): ?array
    {
        try {
            return array_key_exists(self::FIELD, $body) ? self::check($body[self::FIELD]) : null;
        } catch (Rejection) {
            return null;
        }
    }

    /**
     * Co aplikace u záznamu ukáže: uložené odpovědi, dokud po zprávě nepřišla další, ať řemeslníkova (jakýkoli druh
     * záznamu, který píše on, {@see EntryKinds::writtenBy()}), nebo další odpověď téhož druhu; pak `null`. Dotaz jde jen
     * u záznamu, který nějaké odpovědi má.
     *
     * @param  list<string>|null  $stored
     * @return list<string>|null
     */
    public static function offered(ConversationEntry $entry, ?array $stored): ?array
    {
        if ($stored === null) {
            return null;
        }
        $later = ConversationEntry::query()->where('user_id', $entry->user_id)->where('seq', '>', $entry->seq)->whereIn('kind', [$entry->kind, ...app(EntryKinds::class)->writtenBy(EntryAuthor::Tradesman)])->exists();

        return $later ? null : $stored;
    }
}
