<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;

/**
 * Oznámení AI (ADR 0033, návrh §6.1): první zpráva parťáka v kanálu místnosti říká, že píše AI
 * asistent nebo asistentka řemeslníka, jménem z persony. Kdy ho zpráva nese, rozhoduje
 * převzetí odchozí zprávy k odeslání ({@see Actions\ClaimMessage}) pro všechny zprávy parťáka
 * podle pravidla tady; podle téhož pravidla se Bára před odpovědí dozví, že jí představení
 * začne ({@see CustomerOutbox::openingDisclosure()}, #720).
 */
final class AiDisclosure
{
    /** Pozdrav zákazníkovi; představení ho nese a zpráva bez představení, která zahajuje téma, ho dostane při převzetí. */
    public const string GREETING = 'Dobrý den';

    public static function text(AssistantPersona $persona): string
    {
        return $persona->gender->pick(
            self::GREETING.", jsem {$persona->name}, AI asistentka řemeslníka.",
            self::GREETING.", jsem {$persona->name}, AI asistent řemeslníka.",
        );
    }

    /**
     * Začne zpráva oznámením? Jen zpráva parťáka (zprávu, kterou řemeslník napsal sám, oznámení
     * nezačíná, #180), která ho ještě nenese (opakovaný pokus `resend_message` ho nese z minula),
     * když mu v kanálu ještě chybí.
     */
    public static function opens(RoomMessage $message): bool
    {
        return $message->author_kind === AuthorKind::Assistant && ! $message->ai_disclosure
            && self::owedIn($message->room_id, $message->channel);
    }

    /** Dluží parťák zákazníkovi v kanálu místnosti oznámení? Dokud mu tam žádná jeho zpráva nedošla. */
    public static function owedIn(string $roomId, string $channel): bool
    {
        return ! app(RoomTimeline::class)->assistantReached($roomId, $channel);
    }
}
