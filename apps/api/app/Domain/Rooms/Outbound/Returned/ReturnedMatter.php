<?php

namespace App\Domain\Rooms\Outbound\Returned;

use App\Domain\Actions\Actor;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;
use Illuminate\Database\Eloquent\Builder;

/**
 * Věc, která se po schválení zprávy může změnit a pak vrátit (úprava nabídky a její zahození), a zpráva o ní proto
 * neodešla. Modul v doméně věci registrovaný pod {@see RoomsServiceProvider::RETURNED_MATTERS}. Kdy se zpráva počítá za
 * neodeslanou kvůli změně, která pominula, rozhoduje jádro ({@see ReturnedMessages}); že obsah platí, říká
 * {@see Recheck}. Modul říká jen to, co se u jeho věci liší. Metody čtou ve firmě z kontextu volajícího.
 */
interface ReturnedMatter extends Named
{
    /**
     * Zprávy z `$stopped`, které patří k věci `$matterId`. Když jich může být víc, seřadí napřed tu, která má přednost;
     * jinak platí nejnovější.
     *
     * @param  Builder<RoomMessage>  $stopped
     * @return Builder<RoomMessage>
     */
    public function messages(Builder $stopped, string $matterId): Builder;

    /**
     * Co se zprávou `$message` po vrácené změně: zeptat se řemeslníka větou o téhle věci, nebo ji poslat rovnou podle
     * dohody. Zpráva by dnes odejít mohla a zákazník ji nemá.
     *
     * @param  Actor  $actor  Bára, případně za řemeslníka, který změnu vrátil
     * @param  string  $key  klíč vrácení, jedinečný pro každé vrácení a stejný při opakovaném zpracování
     * @param  string|null  $followsId  karta, kterou se změna vrátila
     */
    public function settle(RoomMessage $message, string $matterId, Actor $actor, string $key, ?string $followsId): void;

    /** Fakt pro Báru do věty o vrácené změně, dokud zpráva `$message` neodešla; prázdný, když není co říct. Začíná mezerou. */
    public function note(RoomMessage $message): string;
}
