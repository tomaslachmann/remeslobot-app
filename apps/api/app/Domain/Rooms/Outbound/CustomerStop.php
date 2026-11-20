<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\RoomCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zastaví zprávu nastavení zákazníka místnosti? Jedno místo pro zařazení ({@see QueueMessage}, odmítnutí s kódem)
 * i převzetí k odeslání ({@see ClaimMessage}, stažení s důvodem), takže zpráva zařazená před změnou neodejde,
 * ať má jakýkoli původ:
 * - zákaz kontaktu (#1038): zákazník řekl „nepište mi“ a zprávu s původem, který zákaz drží
 *   ({@see MessageOrigin::stoppedByContactRefusal()}), nedostane v žádném kanálu; otázka řemeslníkovi k ní není,
 *   „Poslat i tak?“ by ji stáhlo znovu;
 * - režim „mluvím jen já“ (#1175): zpráva, která v něm ven nesmí (`allowed_when_silent`), se stáhne s otázkou
 *   téhož jména.
 *
 * Zákaz má přednost: šablona předání, kterou režim pouští, zákazníkovi se zákazem neodejde. Místnost bez člověka
 * (skryté číslo) nastavení nemá.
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

    /** @throws ModelNotFoundException */
    public static function of(string $roomId, MessageOrigin $origin, bool $allowedWhenSilent): ?self
    {
        $personId = RoomCustomer::of($roomId);
        $person = $personId === null ? null : Person::query()->findOrFail($personId);

        if ($person?->contact_refused === true && $origin->stoppedByContactRefusal()) {
            return new self(ClaimMessage::CONTACT_REFUSED, null, 'Zákazník nechce, aby mu parťák sám psal: odpoví mu, jen když napíše nebo zavolá sám.');
        }
        if (! $allowedWhenSilent && $person?->reply_mode === ReplyMode::Silent) {
            return new self(ClaimMessage::SILENT_MODE, ClaimMessage::SILENT_MODE, 'Zákazník je v režimu „mluvím jen já“: dostane jen šablonu předání.');
        }

        return null;
    }
}
