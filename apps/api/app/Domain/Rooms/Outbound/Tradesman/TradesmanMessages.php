<?php

namespace App\Domain\Rooms\Outbound\Tradesman;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Morning\MorningSend;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\SendWhen;
use App\Domain\Rules\Authorization\Consent;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * „Píšu sám“ (#180): řemeslník napíše zákazníkovi do místnosti sám, bez parťáka. Text jde
 * přímo přes odchozí zprávy (#36, hranice {@see CustomerOutbox}) beze změny, pod jménem
 * řemeslníka (`author_kind = tradesman`), s původem `tradesman`, takže ho tiché hodiny nedrží
 * (ledaže řemeslník v noci zvolí „Ráno v …“, {@see self::morning()}) a do stropu zahajovaných
 * zpráv se nepočítá (K10). Okno na vrácení u mailu a SMS platí jako u každé odchozí zprávy.
 *
 * Kanál vybírá řemeslník; bez volby jde zpráva tomu, kdo psal naposledy (i kontaktní osobě, #137), jeho kanálem
 * převedeným na kanál psané odpovědi ({@see Channel::replyVia()}). Když člověk místnosti ještě nenapsal, je výchozí
 * první kanál jeho zapsaného kontaktu ({@see PersonContact::ofLastWriter()}, #1926).
 *
 * Stejný klíč dá vždy stejný výsledek (#771, tabulka zakladatele): opakování vrátí uložený
 * výsledek dřív, než se znovu odvodí vstup, na který zpráva odpovídá. Zákazník mezitím mohl
 * napsat další zprávu a řemeslník by jinak dostal konflikt klíče, klíč zahodil a poslal zprávu
 * podruhé.
 */
final readonly class TradesmanMessages
{
    public function __construct(
        private CustomerOutbox $outbox,
        private MorningSend $morning,
        private PersonContact $contact,
    ) {}

    /**
     * „Ráno v …“ (#465, rozhodnutí zakladatele 16. 11. 2026, varianta B): kdy by teď napsaná zpráva
     * s touto volbou odešla, tedy začátek okna zpráv firmy ({@see TradesmanText::WINDOW}) ve zdi
     * ({@see MorningSend::at()}). Volba je jen v noci, vedle výchozího „Poslat“; přes den `null`,
     * stejně jako když firma okno zpráv vypnula. Firma je z aktivního kontextu.
     */
    public function morning(Company $company): ?CarbonImmutable
    {
        return $this->morning->at($company, TradesmanText::WINDOW);
    }

    /**
     * Pošle text `$text` zákazníkovi místnosti `$roomId` kanálem `$channel` (`null` = výchozí).
     * Jde jen kanálem z nabídky {@see PersonContact::ofLastWriter()}, i bez volby; jinak je
     * odmítnutí `unreachable_channel` (rozhodnutí manažera k PR #463). Odmítnutí (není kam
     * poslat, kanál je hovor, kanálem nejde doručit) je výsledek, ne výjimka.
     *
     * S `$morning` („Ráno v …“, {@see self::morning()}) zpráva počká na začátek okna zpráv firmy jako
     * držená tichými hodinami (`held_until`) a do té doby jde vrátit. Když je okno zpráv firmy
     * otevřené, není na co čekat a zpráva jde jako „Poslat“; okno vypnuté je odmítnutí
     * `initiation_closed`.
     *
     * @throws LogicException aktér není řemeslník sám (parťák pod jeho jménem psát nesmí)
     * @throws IdempotencyKeyConflict klíč patří jinému textu, kanálu, volbě „Ráno v …“, místnosti nebo členovi firmy
     */
    public function write(Actor $tradesman, string $roomId, string $text, ?string $channel, string $idempotencyKey, bool $morning = false): Result
    {
        if ($tradesman->kind !== ActorKind::Tradesman) {
            throw new LogicException('„Píšu sám“ posílá jen řemeslník osobně, parťák za něj ne.');
        }
        $stored = $this->outbox->stored($tradesman, $roomId, $text, $channel, $idempotencyKey, $morning);
        if ($stored !== null) {
            return $stored;
        }

        try {
            return $this->outbox->send($tradesman, $roomId, new TradesmanText($text, $tradesman->id), InitiatedBy::Tradesman, Consent::Member, $idempotencyKey, $this->contact->lastInput($roomId), $channel ?? $this->contact->ofLastWriter($roomId)->replyChannel, reachableOnly: true, when: $morning ? SendWhen::WindowOpens : SendWhen::ByRules);
        } catch (IdempotencyKeyConflict $conflict) {
            // Souběh: první pokus skončil mezi čtením výše a zámkem klíče a zákazník mezitím napsal.
            return $this->outbox->stored($tradesman, $roomId, $text, $channel, $idempotencyKey, $morning) ?? throw $conflict;
        }
    }
}
