<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\RoomCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zastaví zprávu nastavení zákazníka místnosti? Jedno místo pravidel pro zařazení (`QueueMessage`, odmítnutí
 * s kódem, {@see self::of()}) i převzetí k odeslání ({@see ClaimMessage}, stažení s důvodem), takže zpráva
 * zařazená před změnou neodejde, ať má jakýkoli původ:
 * - zákaz kontaktu (#1038, {@see self::refusal()}): zákazník řekl „nepište mi“ a zprávu s původem, který zákaz
 *   drží ({@see MessageOrigin::stoppedByContactRefusal()}), nedostane v žádném kanálu. Otázka řemeslníkovi k ní
 *   není, „Poslat i tak?“ by ji stáhlo znovu; převzetí ho proto kontroluje hned, před stářím, přeověřením
 *   a tichými hodinami, které by se řemeslníka ptaly zbytečně;
 * - režim „mluvím jen já“ (#1175, {@see self::silent()}): zpráva, která v něm ven nesmí (`allowed_when_silent`),
 *   se stáhne s otázkou téhož jména; převzetí ho kontroluje až po přeověření, ať se kartou nestane zpráva,
 *   kterou by přeověření tiše zahodilo.
 *
 * Zákaz má přednost: šablona předání, kterou režim pouští, zákazníkovi se zákazem neodejde. Místnost bez člověka
 * (skryté číslo) nastavení nemá.
 *
 * TODO(#260): dohoda „nikdy nezahajuj“ (`never_initiate`) se má vynutit tady, vedle zákazu kontaktu, ať je zastavení
 * zprávy podle zákazníka na jednom místě.
 */
final readonly class CustomerStop
{
    private function __construct(
        /** Kód odmítnutí při zařazení a důvod stažení při převzetí. */
        public string $reason,
        /** Modul otázky řemeslníkovi, kterou stažení zakládá, nebo `null`. */
        public ?string $ask,
        public string $text,
    ) {}

    /**
     * Obě pravidla pro zařazení, zákaz první.
     *
     * @throws ModelNotFoundException
     */
    public static function of(string $roomId, MessageOrigin $origin, bool $allowedWhenSilent): ?self
    {
        return self::refusal($roomId, $origin) ?? self::silent($roomId, $allowedWhenSilent);
    }

    /** @throws ModelNotFoundException */
    public static function refusal(string $roomId, MessageOrigin $origin): ?self
    {
        return $origin->stoppedByContactRefusal() && RoomCustomer::refused($roomId)
            ? new self(ClaimMessage::CONTACT_REFUSED, null, 'Zákazník nechce, aby mu parťák sám psal: odpoví mu, jen když napíše nebo zavolá sám.')
            : null;
    }

    /** @throws ModelNotFoundException */
    public static function silent(string $roomId, bool $allowedWhenSilent): ?self
    {
        return ! $allowedWhenSilent && RoomCustomer::silent($roomId)
            ? new self(ClaimMessage::SILENT_MODE, ClaimMessage::SILENT_MODE, 'Zákazník je v režimu „mluvím jen já“: dostane jen šablonu předání.')
            : null;
    }
}
