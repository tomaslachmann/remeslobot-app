<?php

namespace App\Domain\CustomerPortal\Messages;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\CustomerPortal\Messages\Actions\RecordUnsentMessage;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\People\Person;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Morning\MorningSend;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Authorization\Consent;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Zpráva zákazníkovi s odkazem do portálu (#277, sdílená cesta se story Nabídka #1530 a předávacím protokolem #1579):
 * jediné místo, které vydá odkaz do portálu pro zákazníka dokladu, nabídky nebo podepsaného předávacího protokolu
 * ({@see PortalLinks::issueLinked()}): odkaz zakázky, u dokladu bez zakázky odkaz na jeho člověka (#1907, dodatek
 * ADR 0047; zakázku, zákazníka a záznam určí volající modul v {@see PortalMessageRecipient}, komu odkaz patří jen
 * `PortalLink`). Vykreslí s ním šablonu a předá ji hranici odchozích zpráv ({@see CustomerOutbox}). Zpráva nese odkaz,
 * ne adresu: text má zástupné místo a adresu s tokenem složí až odeslání (dodatek ADR 0047, {@see PortalMessageLink}).
 * Volající modul přidává jen vlastní šablonu (modul registru `MessageTemplates` s odkazem `portal`), svá tvrzení
 * a původ zprávy; podle druhu záznamu se tu nevětví.
 *
 * Původ (`$initiatedBy` v {@see self::send()}) určí, která pravidla odchozích zpráv zprávu drží; rozhoduje o nich
 * hranice podle modulu původu, ne tahle třída:
 * - `tradesman` (výchozí): zprávu posílá parťák na výslovný souhlas řemeslníka na kartě (faktura, dobropis, nabídka).
 *   Odejde hned v kterémkoli kanálu, do stropu zahajovaných zpráv se nepočítá a tiché hodiny ji nedrží (ADR 0041),
 *   jen zprávu, kterou karta posílá jako následek svého úkonu (`$followUp`), v noci podrží do rána
 *   ({@see MorningSend::holdsFollowUp()}). Zákazníkovi, který řekl „nepište mi“, ale neodejde (#277 a #1530, tabulka
 *   chování; původ `tradesman` sám zákaz kontaktu nedrží). Kanál je ten, který řemeslník schválil na kartě.
 * - `assistant`: zprávu posílá kód bez karty jako následek úkonu (podepsaný předávací protokol, #1579, zakladatel
 *   12. 12. 2026: „Jako zpráva Báry (Doporučeno)“), stejně jako potvrzení termínu (`CustomerConfirmations`): drží ji
 *   tiché hodiny, strop, dohoda „nikdy nezahajuj“, režim „mluvím jen já“ i zákaz kontaktu. Kanál vybere volající
 *   ({@see self::defaultChannel()}).
 * Oznámení AI zprávě přidá převzetí jako každé šabloně parťáka (ADR 0033). Zákazník bez kanálu, kterým jde teď doručit,
 * zprávu nedostane. Zákazník, který ještě nenapsal, ji dostane na zapsaný kontakt a místnost mu založí odeslání
 * ({@see PersonContact}, #1921).
 *
 * Odeslání je oddělené od toho, co ho spustilo (vystavení dokladu, odeslání nabídky, render protokolu): běží v uloženém
 * bodě transakce, takže odmítnutí ani výjimka spouštěč nevrátí a nezablokuje. Odkaz se vydá jen se zprávou, která
 * opravdu vznikne; když hranice zprávu odmítne, vrátí se i vydání. Výsledek ({@see PortalMessageOutcome}) zůstane:
 * zařazená zpráva pod klíčem, nebo stopa {@see RecordUnsentMessage} s důvodem. Opakované odeslání pod týmž klíčem
 * výsledek jen přečte. Zpráva jde jen kanálem `$channel` ({@see CustomerOutbox::send()}, `reachableOnly`).
 * Zákazník je ten z {@see PortalMessageRecipient}; kontaktní osoba zakázky odkaz touto cestou nedostává.
 */
final readonly class PortalMessages
{
    public function __construct(private CustomerOutbox $outbox, private PortalLinks $links, private MessageTemplates $templates, private Actions $actions, private PersonContact $contact) {}

    /**
     * Kanál, kterým by zpráva zákazníkovi `$recipient` odešla bez volby ({@see CustomerOutbox::offer()}); `null`,
     * když zákazníkovi není kudy psát ({@see PersonContact::offer()}), nebo řekl „nepište mi“. Čte ve firmě z kontextu volajícího.
     */
    public function defaultChannel(PortalMessageRecipient $recipient): ?string
    {
        return RoomCustomer::personRefused($recipient->personId) ? null : $this->contact->offer($recipient->personId)->replyChannel;
    }

    /**
     * Proč zpráva zákazníkovi `$recipient` bez kanálu neodejde: řekl „nepište mi“, jinak nemá žádný kontakt, nebo ho má,
     * ale teď na něj nejde psát ({@see ReachableRoom::refusalOf()}, #2035; {@see PortalMessageOutcome}). Čte ve firmě
     * z kontextu volajícího.
     */
    public function unsentReason(PortalMessageRecipient $recipient): string
    {
        if (RoomCustomer::personRefused($recipient->personId)) {
            return PortalMessageOutcome::CUSTOMER_REFUSED;
        }

        return PortalMessageOutcome::OF_PERSON_REFUSAL[ReachableRoom::refusalOf(Person::query()->with('identifiers')->find($recipient->personId))];
    }

    /**
     * Pošle zákazníkovi `$recipient` šablonu `$templateId` s odkazem do portálu kanálem `$channel` pod klíčem
     * `$idempotencyKey` s původem `$initiatedBy` (viz popis třídy); bez kanálu nic neposílá a zapíše proč. Zpráva, kterou karta posílá jako následek svého úkonu
     * (`$followUp`), v noci počká na ráno podle okna zpráv šablony ({@see MorningSend::holdsFollowUp()}). Tvrzení šablony
     * skládá `$claims` až v uloženém bodě, takže ani jejich chyba odeslání neprotáhne ven. S `$heldAsAssistant` drží
     * zprávu zákazy psaní jako tu, kterou Bára zahajuje sama (`RenderedTemplate::initiated()`; faktura vystavená podle
     * dohody, #1617), původ se nemění. Pod klíčem, který už výsledek má, vrátí ten.
     *
     * @param  Closure(): list<TemplateClaim>  $claims
     */
    public function send(Actor $actor, PortalMessageRecipient $recipient, string $templateId, string $idempotencyKey, ?string $channel, Closure $claims, bool $followUp = false, InitiatedBy $initiatedBy = InitiatedBy::Tradesman, bool $heldAsAssistant = false): PortalMessageOutcome
    {
        $companyId = $actor->companyId ?? throw new LogicException('Zprávu s odkazem do portálu posílá parťák za firmu.');

        return CompanyContext::run($companyId, function () use ($actor, $companyId, $recipient, $templateId, $idempotencyKey, $channel, $claims, $followUp, $initiatedBy, $heldAsAssistant): PortalMessageOutcome {
            $done = $this->outcome($companyId, $idempotencyKey);
            if ($done !== null) {
                return $done;
            }
            $outcome = $channel === null ? PortalMessageOutcome::unsent($this->unsentWithoutChannel($recipient)) : $this->deliver($actor, $recipient, $templateId, $idempotencyKey, $channel, $claims, $followUp, $initiatedBy, $heldAsAssistant);
            if ($outcome->code !== null) {
                $this->actions->run(Actor::system($companyId), new RecordUnsentMessage($recipient->recordId, $outcome->code), self::unsentKey($idempotencyKey));
            }

            return $outcome;
        });
    }

    /**
     * Jak dopadla zpráva pod klíčem `$idempotencyKey` firmy `$companyId`: kanál zařazené zprávy a do kdy ještě čeká na
     * okno zpráv (`held_until`, jen dokud je ve frontě); zpráva, která k zákazníkovi nedojde (vrácená, stažená,
     * neodeslaná, {@see OutboundStatus::dropped()}), jako neodeslaná s kódem svého stavu; důvod z uložené stopy, nebo
     * `null`, když se ještě neposílala. Čte se živě: zpráva čekající na ráno se mezitím může vrátit nebo stáhnout.
     */
    public function outcome(string $companyId, string $idempotencyKey): ?PortalMessageOutcome
    {
        return CompanyContext::run($companyId, function () use ($companyId, $idempotencyKey): ?PortalMessageOutcome {
            $message = RoomMessage::query()->where('idempotency_key', $idempotencyKey)->where('direction', MessageDirection::Outbound)->first(['channel', 'status', 'held_until']);
            if ($message !== null && $message->status !== null && in_array($message->status, OutboundStatus::dropped(), true)) {
                return PortalMessageOutcome::unsent($message->status->value);
            }
            if ($message !== null) {
                return PortalMessageOutcome::sent($message->channel, $message->status === OutboundStatus::Queued ? $message->held_until : null);
            }
            $code = $this->actions->completed(Actor::system($companyId), RecordUnsentMessage::class, self::unsentKey($idempotencyKey))?->data['code'] ?? null;

            return is_string($code) ? PortalMessageOutcome::unsent($code) : null;
        });
    }

    /**
     * Zpráva kanálem `$channel` v uloženém bodě: zákazník se zákazem kontaktu ji nedostane a odkaz se nevydá; zákazníkovi
     * bez místnosti ji založí ({@see PersonContact::room()}); odmítnutí vydání nebo hranice (i nedoručitelný kanál)
     * a výjimka uložený bod vrátí, i se založenou místností.
     *
     * @param  Closure(): list<TemplateClaim>  $claims
     */
    private function deliver(Actor $actor, PortalMessageRecipient $recipient, string $templateId, string $idempotencyKey, string $channel, Closure $claims, bool $followUp, InitiatedBy $initiatedBy, bool $heldAsAssistant): PortalMessageOutcome
    {
        $customer = $recipient->personId;
        if (RoomCustomer::personRefused($customer)) {
            return PortalMessageOutcome::unsent(PortalMessageOutcome::CUSTOMER_REFUSED);
        }
        // Okno zprávy je okno šablony; výpočet z kontejneru až tady (scoped služby, volající žije celý běh workeru).
        $waitsForWindow = $followUp && app(MorningSend::class)->holdsFollowUp((string) $actor->companyId, $this->templates->get($templateId)->sendWindow());
        // Uložený bod: odmítnutí i výjimka vrátí vydání odkazu i zprávu, transakce volajícího (vystavení) běží dál.
        DB::beginTransaction();
        try {
            $room = $this->contact->room($actor, $customer, $idempotencyKey) ?? throw new Rejection(PortalMessageOutcome::NO_CONTACT, 'Zákazník je sloučený s jiným člověkem, místnost mu založit nejde.');
            // Kanál, kterým teď doručit nejde, odmítne hranice (`unreachable_channel`).
            $link = new MessageLinkRef(PortalMessageLink::NAME, $this->links->issueLinked($actor, $recipient->jobId, $customer, "{$idempotencyKey}:link"));
            $rendered = $this->templates->renderLinked($templateId, $link, ...$claims());
            $result = $this->outbox->send($actor, $room, $heldAsAssistant ? $rendered->initiated() : $rendered, $initiatedBy, $heldAsAssistant ? Consent::Agreement : Consent::Member, $idempotencyKey, via: $channel, reachableOnly: true, waitsForWindow: $waitsForWindow, jobId: $recipient->jobId);
            if (! $result->ok()) {
                throw new Rejection($result->rejectionCode(PortalMessageOutcome::SEND_FAILED), $result->reason ?? 'Zpráva neodešla.');
            }
            DB::commit();

            return PortalMessageOutcome::sent($channel);
        } catch (Rejection $rejection) {
            DB::rollBack();

            return PortalMessageOutcome::unsent($rejection->reasonCode);
        } catch (Throwable $failure) {
            DB::rollBack();
            report($failure);

            return PortalMessageOutcome::unsent(PortalMessageOutcome::SEND_FAILED);
        }
    }

    /**
     * Proč neodejde zpráva karty bez kanálu: dnešní důvod ({@see self::unsentReason()}), nebo
     * {@see PortalMessageOutcome::REACHABLE_SINCE_CARD}, když zákazníkovi od vzniku karty psát jde. Ani pak se nic
     * neposílá: souhlas patří kartě, která odeslání neslibovala.
     */
    private function unsentWithoutChannel(PortalMessageRecipient $recipient): string
    {
        return $this->defaultChannel($recipient) === null ? $this->unsentReason($recipient) : PortalMessageOutcome::REACHABLE_SINCE_CARD;
    }

    private static function unsentKey(string $idempotencyKey): string
    {
        return "{$idempotencyKey}:unsent";
    }
}
