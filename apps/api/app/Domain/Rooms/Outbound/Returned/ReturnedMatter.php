<?php

namespace App\Domain\Rooms\Outbound\Returned;

use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;
use Illuminate\Database\Eloquent\Builder;

/**
 * Věc, která se po schválení zprávy může změnit a pak vrátit (úprava nabídky a její zahození), a zpráva o ní proto
 * neodešla (CONTEXT: Vrácená změna; ADR 0050). Modul leží u příkazu, který zprávu o věci posílá nebo změnu vrací
 * (`Proposals/Commands/…/Returned`), a registruje se pod {@see RoomsServiceProvider::RETURNED_MATTERS}. Kdy se zpráva
 * počítá za neodeslanou kvůli změně, která pominula, a kdy se pravidlo spustí, rozhoduje jádro ({@see ReturnedChanges});
 * že obsah platí, říká {@see Recheck}. Modul říká jen to, co se u jeho věci liší. Metody čtou ve firmě z kontextu
 * volajícího.
 */
interface ReturnedMatter extends Named
{
    /**
     * Věc, jejíž změnu událost `$event` vrátila (zahozená úprava, storno platby, padlý přesun); `null`, když se
     * události netýká. Jediné místo, kde se pravidlo pro věc spouští: jádro se ptá u každé události.
     */
    public function returnedBy(StoredEvent $event): ?string;

    /**
     * Zprávy z `$stopped`, které patří k věci `$matterId` a které řemeslník schválil. Když jich může být víc, seřadí
     * napřed tu, která má přednost; jinak platí nejnovější.
     *
     * @param  Builder<RoomMessage>  $stopped
     * @return Builder<RoomMessage>
     */
    public function messages(Builder $stopped, string $matterId): Builder;

    /**
     * Odpovídá zpráva `$message` (jedna z {@see self::messages()}) na dotaz zákazníka? Takovou nahradí, co mu na dotaz
     * mezitím odpověděl někdo jinak, a pravidlo ji pak neřeší. Zpráva, kterou o věci zahajujeme sami („Posílám nabídku“,
     * připomínka platby, potvrzení termínu), na dotaz neodpovídá, i když `reply_to_id` nese: je v něm jen poslední
     * zpráva zákazníka, podle které se vybral kanál.
     */
    public function answers(RoomMessage $message): bool;

    /**
     * Co se zprávou `$message` po vrácené změně `$change`: zeptat se řemeslníka větou o téhle věci, nebo ji poslat
     * rovnou podle dohody. Zpráva by dnes odejít mohla, zákazník ji nemá a do konce transakce je zamčená.
     */
    public function settle(RoomMessage $message, ReturnedChange $change): void;

    /** Fakt pro Báru do věty o vrácené změně, dokud zpráva `$message` neodešla; prázdný, když není co říct. */
    public function note(RoomMessage $message): string;
}
