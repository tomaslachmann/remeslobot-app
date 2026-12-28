<?php

namespace App\Domain\Rooms\Outbound\Stops;

use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;

/**
 * Úkon, o kterém rozhodují dohody ({@see Authorization}, ADR 0051), složený z údajů zprávy, kterou Bára zákazníkovi
 * zahajuje. Jedno místo pro všechny cesty: volání nástroje, kartu se zněním, její schválení, zařazení do fronty,
 * převzetí k odeslání i výčet zpráv, které po zákazu neodejdou. Každá z nich tak o téže zprávě rozhoduje nad týmž
 * úkonem a dohoda, která přijde mezi vznikem zprávy a odesláním, ji zastaví stejně jako při vzniku (zakladatel
 * 27. 12. 2026: „dohody jsou autorizace pro báru na všechny tooly atd“).
 *
 * - Vlastní text Báry ({@see self::ownText()}): téma označila ona, proto důvěryhodné není a drží ho zákaz na jakékoli
 *   téma (orchestrátor 23. 11. 2026: kontrola smíšenou zprávu, termín a k tomu doplatek zálohy s tématem
 *   `appointments`, na Haiku chytila jen v 1 ze 3 běhů, živý běh #1405). Bez zakázky se může týkat kterékoli otevřené
 *   zakázky zákazníka: rozsah je nejistý ({@see Act::$scopeCertain}, invariant 2). Při volání nástroje a schválení
 *   karty ho drží dohody příjemce, zákazníka místnosti i zákazníků, za které příjemce píše ({@see StopPeople::ofText()}).
 *   Fronta text nástroje od jiné zprávy bez šablony nepozná, tak tam lidi dává {@see StopPeople::ofQueued()}: liší se
 *   jen u příjemce, který je zákazník a zároveň kontaktní osoba jiného (TODO(#137)).
 * - Zpráva, kterou složil kód ({@see self::composed()}: šablona, zpráva nástroje termínů): téma i zakázku dává záznam,
 *   o kterém je; záznam bez zakázky se žádné netýká a rozsah je jistý.
 *
 * Oblast (`$area`) nese jen úkon, u kterého se rozhoduje i o tom, jestli zprávu Bára smí poslat bez ptaní (volání
 * nástroje). Zpráva, která už vznikla (karta, fronta), se ptá jen, jestli ji nedrží zákaz. Čte ve firmě z
 * `CompanyContext::run()` volajícího.
 */
final readonly class InitiatedActs
{
    public function __construct(private StopPeople $people) {}

    /**
     * Vlastní text do místnosti `$roomId` jako odpověď na vstup `$replyToId` (určuje příjemce), s tématem `$topic`,
     * které označila Bára, a se zakázkou `$jobId`, je-li známá.
     */
    public function ownText(string $roomId, ?string $replyToId, ?string $topic, ?string $jobId, ?string $area = null, bool $needsSignature = false): Act
    {
        return $this->text($roomId, $this->people->ofText($roomId, $replyToId), $topic, $jobId, $area, $needsSignature);
    }

    /**
     * Zpráva složená kódem do místnosti `$roomId`: téma `$topic` z její šablony (`null` = neznámé, drží ji každý zákaz)
     * a zakázka `$jobId` ze záznamu, o kterém je.
     *
     * @param  list<string>  $also  lidé vedle člověka místnosti ({@see StopPeople})
     */
    public function composed(string $roomId, ?string $topic, ?string $jobId, array $also = []): Act
    {
        return Act::initiatedMessage(null, $topic, $topic !== null, RoomCustomer::of($roomId), $also, $jobId);
    }

    /**
     * Zpráva, kterou fronta zařazuje nebo odesílá: bez šablony je to text (když ho zahajuje Bára, platí pro něj totéž
     * co pro {@see self::ownText()}), jinak zpráva složená kódem s uloženým tématem `$topic` ({@see CustomerStop::storedTopic()}).
     */
    public function queued(string $roomId, ?string $replyToId, bool $heldAsAssistant, ?string $template, ?string $topic, ?string $jobId): Act
    {
        $people = $this->people->ofQueued($roomId, $replyToId, $heldAsAssistant);

        // Text, který Bára nezahajuje (odpověď v rozhovoru, slova řemeslníka), dohody o zahajování nedrží; lidi nese kvůli zákazu kontaktu.
        return $template === null && $heldAsAssistant
            ? $this->text($roomId, $people, $topic, $jobId)
            : $this->composed($roomId, $template === null ? null : $topic, $jobId, $people);
    }

    /** @param  list<string>  $people  lidé vedle člověka místnosti */
    private function text(string $roomId, array $people, ?string $topic, ?string $jobId, ?string $area = null, bool $needsSignature = false): Act
    {
        $act = Act::initiatedMessage($area, $topic, false, RoomCustomer::of($roomId), $people, $jobId, $needsSignature);

        return $jobId === null ? $act->withUncertainScope() : $act;
    }
}
