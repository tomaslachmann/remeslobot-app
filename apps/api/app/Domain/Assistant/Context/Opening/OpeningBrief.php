<?php

namespace App\Domain\Assistant\Context\Opening;

use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\Outbound\Initiated\InitiatedChannel;
use App\Domain\Rooms\Outbound\PersonContact;

/**
 * Věta pro model, že jeho zprávu zákazníkovi začne představení (oznámení AI, ADR 0033), které přidá kód (#720,
 * zakladatel: „Model ví a nezdraví“). Jedna věta pro každý tah, jehož text jde zákazníkovi: odpověď v rozhovoru
 * (`CustomerContext`) i vlastní zprávu Báry z myšlení Hlídače (`WatcherOpening`, #2033) a z rozhovoru s řemeslníkem
 * (`write_customer`, #1997). Bez představení věta není a model
 * pozdraví sám, když se to hodí: jiný pozdrav kód před jeho text nelepí. Text modelu kód nečte ani nemění (ADR 0041).
 */
final readonly class OpeningBrief
{
    private const string TEXT = 'Před tvoji odpověď se v této zprávě sama přidá věta „%s“. Pozdrav i představení tedy zákazník dostane v ní, ty se v textu nezdrav, nepředstavuj a jdi rovnou k věci.';

    /** Věta pro představení `$disclosure`; bez představení `null`. */
    public static function of(?string $disclosure): ?string
    {
        return $disclosure === null ? null : sprintf(self::TEXT, $disclosure);
    }

    /**
     * Věta pro zahajovanou zprávu do místnosti `$room` firmy `$companyId`: kanál je ten, kterým zpráva odejde (`$channel`,
     * který Bára u zprávy vybrala, #1592, jinak {@see InitiatedChannel}), o oznámení platí totéž pravidlo jako při převzetí ({@see AiDisclosure::owedIn()}) a jeho
     * text je týž ({@see FirstContact::opening()}); `null`, když zprávu představení nezačne. Čte ve firmě volajícího.
     */
    public static function ofRoom(string $companyId, string $room, ?string $channel = null): ?string
    {
        $channel ??= app(InitiatedChannel::class)->of($room);

        return self::of($channel !== null && AiDisclosure::owedIn($room, $channel) ? app(FirstContact::class)->opening($companyId, $room) : null);
    }

    /**
     * Věta pro zprávu člověku `$person`, který místnost ještě nemá (vznikne až ve volání nástroje, #1936): nikdy nepsal ani
     * nic nedostal, takže představení s firmou je dlužné vždy, když mu jde napsat; `null`, když mu napsat nejde. Pravidlo
     * představení tak leží celé tady, vedle {@see ofRoom()}. Čte ve firmě volajícího.
     */
    public static function ofPerson(string $companyId, string $person): ?string
    {
        return self::of(app(PersonContact::class)->offer($person)->replyChannel !== null ? app(FirstContact::class)->opening($companyId, null) : null);
    }
}
