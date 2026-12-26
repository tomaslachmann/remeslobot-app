<?php

namespace App\Domain\Rooms\Outbound\Returned;

/**
 * Jedno vrácení změny věci, jak ho jádro ({@see ReturnedChanges}) předá modulu {@see ReturnedMatter}.
 */
final readonly class ReturnedChange
{
    /**
     * @param  string  $matterId  věc, jejíž změna se vrátila
     * @param  string  $key  klíč vrácení: jedinečný pro každé vrácení a stejný při opakovaném zpracování
     * @param  string|null  $followsId  karta, jejímž vyřízením se změna vrátila
     */
    public function __construct(public string $matterId, public string $key, public ?string $followsId) {}
}
