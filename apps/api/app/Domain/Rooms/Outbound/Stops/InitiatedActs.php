<?php

namespace App\Domain\Rooms\Outbound\Stops;

use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Precision;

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
 * Oblast (`$area`) nese úkon na každé cestě: vlastní text oblast zpráv vlastními slovy ({@see self::OWN_TEXT_AREA}),
 * zpráva ze šablony oblast šablony ({@see self::areaOf()}). Při volání nástroje se podle ní rozhoduje, jestli zprávu
 * Bára smí poslat bez ptaní. Zpráva, která už vznikla (karta, fronta), se ptá jen, jestli ji nedrží zákaz; oblast
 * potřebuje i tak, protože zákaz přebije přesnější dohoda o samostatnosti ({@see Precision}) a ta mluví jen o úkonu
 * s oblastí. Bez ní by nástroj zprávu pustil a fronta ji zastavila. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class InitiatedActs
{
    /** Oblast vlastního textu, který Bára zákazníkovi zahajuje sama: typ `InitiatedText` je v oblasti zpráv (drží test). */
    public const string OWN_TEXT_AREA = MessagesArea::NAME;

    public function __construct(private StopPeople $people, private MessageTemplates $templates, private TemplateAreas $areas) {}

    /**
     * Vlastní text do místnosti `$roomId` jako odpověď na vstup `$replyToId` (určuje příjemce), s tématem `$topic`,
     * které označila Bára, a se zakázkou `$jobId`, je-li známá. `$area` je oblast typu z registru, když ji volající zná
     * (nástroj; oznámení o šabloně se ptá oblastí šablony); jinak oblast vlastního textu.
     */
    public function ownText(string $roomId, ?string $replyToId, ?string $topic, ?string $jobId, ?string $area = null, bool $needsSignature = false): Act
    {
        return $this->text($roomId, $this->people->ofText($roomId, $replyToId), $topic, $jobId, $area, $needsSignature);
    }

    /**
     * Zpráva složená kódem do místnosti `$roomId`: téma `$topic` z její šablony (`null` = neznámé, drží ji každý zákaz)
     * a zakázka `$jobId` ze záznamu, o kterém je. `$area` je oblast její šablony ({@see self::areaOf()}); zpráva bez
     * šablony (nástroj termínů) ji nemá a přesnější dohoda u ní zákaz nepřebije. Povolení v oblasti, která chce podpis,
     * se počítá jen podepsané.
     *
     * @param  list<string>  $also  lidé vedle člověka místnosti ({@see StopPeople})
     */
    public function composed(string $roomId, ?string $topic, ?string $jobId, array $also = [], ?string $area = null): Act
    {
        return Act::initiatedMessage($area, $topic, $topic !== null, RoomCustomer::of($roomId), $also, $jobId, $area !== null && $this->areas->autonomySigned($area));
    }

    /**
     * Jméno oblasti samostatnosti šablony `$template` (`MessageTemplate::area()`), nebo `null`: šablona bez oblasti
     * i šablona, kterou registr nezná.
     */
    public function areaOf(?string $template): ?string
    {
        $area = $template === null ? null : $this->templates->find($template)?->area();

        return $area === null ? null : $this->areas->ofClass($area)?->name();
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
            : $this->composed($roomId, $template === null ? null : $topic, $jobId, $people, $this->areaOf($template));
    }

    /** @param  list<string>  $people  lidé vedle člověka místnosti */
    private function text(string $roomId, array $people, ?string $topic, ?string $jobId, ?string $area = null, bool $needsSignature = false): Act
    {
        $act = Act::initiatedMessage($area ?? self::OWN_TEXT_AREA, $topic, false, RoomCustomer::of($roomId), $people, $jobId, $needsSignature);

        return $jobId === null ? $act->withUncertainScope() : $act;
    }
}
