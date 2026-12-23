<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\People\Names\NameCase;
use App\Domain\People\Person;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;

/**
 * Oznámení AI (ADR 0033, návrh §6.1): první zpráva parťáka v kanálu místnosti říká, že píše AI
 * asistent nebo asistentka zastupovaného člena („pana Hájka“, #1061), jménem z persony. Kdy ho zpráva nese, rozhoduje
 * převzetí odchozí zprávy k odeslání ({@see Actions\ClaimMessage}) pro všechny zprávy parťáka
 * podle pravidla tady; podle téhož pravidla se Bára před odpovědí dozví, že jí představení
 * začne ({@see CustomerOutbox::openingDisclosure()}, #720).
 */
final class AiDisclosure
{
    /** Pozdrav zákazníkovi; představení ho nese a zpráva bez představení, která zahajuje téma, ho dostane při převzetí. */
    public const string GREETING = 'Dobrý den';

    /**
     * Pozdrav, který převzetí lepí před text šablony ({@see Actions\ClaimMessage}): s potvrzeným oslovením příjemce
     * zprávy („Dobrý den, pane Nováku“, `persons.vocative`, #56), bez něj neutrální. Oslovení je uložený údaj, který
     * řekl nebo potvrdil řemeslník; kód ho ze jména neskládá (ADR 0041).
     */
    public static function greeting(RoomMessage $message): string
    {
        $vocative = Person::vocativeOf(self::recipient($message->room_id, $message->reply_to_id));

        return $vocative === null ? self::GREETING : self::GREETING.", {$vocative}";
    }

    /**
     * Představení parťáka; s `$company` i firmou, za kterou píše („pana Hájka z firmy …“), pro člověka, který ještě
     * nenapsal (`FirstContact`, #1591). Jméno firmy se neskloňuje, pád nese slovo „firmy“.
     */
    public static function text(AssistantPersona $persona, ?string $company = null): string
    {
        $of = $persona->principal()->in(NameCase::Genitive).($company === null ? '' : " z firmy {$company}");

        return $persona->gender->pick(
            self::GREETING.", jsem {$persona->name}, AI asistentka {$of}.",
            self::GREETING.", jsem {$persona->name}, AI asistent {$of}.",
        );
    }

    /**
     * Musí zpráva s oznámením počkat? Dluží ho a jiná zpráva parťáka v kanálu se právě odesílá
     * (`dispatching`): neví se, jestli oznámení doručí. Převzetí ji nechá ve frontě a dispečer ji
     * vezme při dalším průchodu, až ta první dopadne (rozhodnutí zakladatele 14. 11. 2026, #756 A4).
     * Volat před {@see self::opens()}: odesílaná zpráva jde jen dopředu, z `dispatching` do `sent`,
     * `failed` nebo `unknown`, takže zpráva, která mezi oběma čteními dopadne, skončí buď doručená
     * (další bez oznámení), nebo nedoručená (další s ním).
     * Doručenka může zprávu přepnout `sent → failed`, když už další odešla bez oznámení: oznámení se pak
     * neopakuje, stačí, že první zpráva odešla (rozhodnutí zakladatele 15. 11. 2026, „Jen po odeslání“, #1034).
     * Zprávu `failed`, kterou poskytovatel přijal (má jeho ID), proto {@see self::owedIn()} počítá jako odeslanou.
     */
    public static function awaits(RoomMessage $message): bool
    {
        return self::decides($message) && self::owedIn($message->room_id, $message->channel, $message->reply_to_id)
            && app(RoomTimeline::class)->assistantDispatching($message->room_id, $message->channel, self::recipient($message->room_id, $message->reply_to_id));
    }

    /**
     * Začne zpráva oznámením? Jen zpráva parťáka (zprávu, kterou řemeslník napsal sám, oznámení
     * nezačíná, #180), která ho ještě nenese (opakovaný pokus `resend_message` ho nese z minula),
     * když mu v kanálu ještě chybí.
     */
    public static function opens(RoomMessage $message): bool
    {
        return self::decides($message) && self::owedIn($message->room_id, $message->channel, $message->reply_to_id);
    }

    /**
     * Dluží parťák v kanálu místnosti oznámení příjemci zprávy, která odpovídá na `$replyToId` ({@see Addressee::recipient()};
     * bez ní člověku místnosti)? Kontaktní osoba a zákazník v jedné místnosti (#137) se představení dočkají každý zvlášť: dokud mu tam žádná jeho zpráva neodešla
     * ({@see RoomTimeline::assistantReached()}); zpráva `unknown` se nepočítá, oznámení raději dvakrát než ani jednou (#756 A4).
     */
    public static function owedIn(string $roomId, string $channel, ?string $replyToId = null): bool
    {
        return ! app(RoomTimeline::class)->assistantReached($roomId, $channel, self::recipient($roomId, $replyToId));
    }

    private static function recipient(string $roomId, ?string $replyToId): ?string
    {
        return Addressee::recipient(CompanyContext::active(), $roomId, $replyToId)->personId;
    }

    /** Rozhoduje se u zprávy o oznámení? Jen u zprávy parťáka, která ho ještě nenese. */
    private static function decides(RoomMessage $message): bool
    {
        return $message->author_kind === AuthorKind::Assistant && ! $message->ai_disclosure;
    }
}
