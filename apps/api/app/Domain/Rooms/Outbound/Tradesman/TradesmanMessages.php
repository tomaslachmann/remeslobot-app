<?php

namespace App\Domain\Rooms\Outbound\Tradesman;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Result;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use LogicException;

/**
 * „Píšu sám“ (#180): řemeslník napíše zákazníkovi do místnosti sám, bez parťáka. Text jde
 * přímo přes odchozí zprávy (#36, hranice {@see CustomerOutbox}) beze změny, pod jménem
 * řemeslníka (`author_kind = tradesman`), s původem `tradesman`, takže ho tiché hodiny nedrží
 * a do stropu zahajovaných zpráv se nepočítá (K10). Okno na vrácení u mailu a SMS platí jako
 * u každé odchozí zprávy.
 *
 * Kanál vybírá řemeslník; bez volby jde zpráva kanálem, kterým zákazník psal naposledy,
 * převedeným na kanál psané odpovědi ({@see Channel::replyVia()}).
 */
final readonly class TradesmanMessages
{
    public function __construct(private CustomerOutbox $outbox) {}

    /**
     * Pošle text `$text` zákazníkovi místnosti `$roomId` kanálem `$channel` (`null` = výchozí).
     * Jde jen kanálem z nabídky {@see CustomerOutbox::channels()}, i bez volby; jinak je
     * odmítnutí `unreachable_channel` (rozhodnutí manažera k PR #463). Odmítnutí (není kam
     * poslat, kanál je hovor, kanálem nejde doručit) je výsledek, ne výjimka.
     *
     * @throws LogicException aktér není řemeslník sám (parťák pod jeho jménem psát nesmí)
     */
    public function write(Actor $tradesman, string $roomId, string $text, ?string $channel, string $idempotencyKey): Result
    {
        if ($tradesman->kind !== ActorKind::Tradesman) {
            throw new LogicException('„Píšu sám“ posílá jen řemeslník osobně, parťák za něj ne.');
        }

        return $this->outbox->send($tradesman, $roomId, new TradesmanText($text), InitiatedBy::Tradesman, $idempotencyKey, via: $channel, reachableOnly: true);
    }
}
