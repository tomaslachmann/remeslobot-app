<?php

namespace App\Domain\CustomerPortal\Messages;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Zpráva zákazníkovi s odkazem do portálu (#277, sdílená cesta se story Nabídka #1530): jediné místo, které vydá
 * odkaz do portálu zakázky pro jejího zákazníka ({@see PortalLinkClaim}), vykreslí s ním šablonu a předá ji hranici
 * odchozích zpráv ({@see CustomerOutbox}). Doklad nebo nabídka přidává jen vlastní šablonu (modul registru
 * `MessageTemplates`, který vyžaduje {@see PortalLinkClaim}) a svá tvrzení; podle druhu dokladu se tu nevětví.
 *
 * Zprávu posílá parťák na výslovný souhlas řemeslníka na kartě (původ `tradesman`): odejde hned v kterémkoli kanálu,
 * do stropu zahajovaných zpráv se nepočítá a tiché hodiny ji nedrží (ADR 0041), oznámení AI jí přidá převzetí jako
 * každé šabloně parťáka (ADR 0033). Zákazníkovi, který řekl „nepište mi“, ale neodejde (#277 a #1530, tabulka
 * chování; původ `tradesman` sám zákaz kontaktu nedrží), stejně jako zákazníkovi bez místnosti nebo kanálu, kterým
 * jde teď doručit: pak se odkaz ani nevydá a volající to řekne řemeslníkovi ({@see self::sentVia()}, {@see self::refused()}).
 *
 * Kanál je ten, který řemeslník schválil na kartě; zpráva jde jen jím ({@see CustomerOutbox::send()}, `reachableOnly`).
 * Zákazník je zákazník zakázky; kontaktní osoba odkaz touto cestou nedostává.
 */
final readonly class PortalMessages
{
    public function __construct(private CustomerOutbox $outbox, private PortalLinks $links, private MessageTemplates $templates) {}

    /**
     * Pošle zákazníkovi zakázky `$jobId` šablonu `$templateId` s odkazem do portálu a tvrzeními `$claims` kanálem
     * `$channel` pod klíčem `$idempotencyKey`. Výsledek hranice odchozích zpráv, nebo `null`, když zpráva neodešla
     * ještě před ní: pod klíčem už zpráva je (opakované provedení nevydá druhý odkaz), zákazník nemá místnost, řekl
     * „nepište mi“, kanálem mu teď doručit nejde, nebo odkaz vydat nešlo.
     *
     * @throws LogicException šablona nevyžaduje přesně {@see PortalLinkClaim} a `$claims` (chyba volajícího)
     */
    public function send(Actor $actor, string $jobId, string $templateId, string $idempotencyKey, string $channel, TemplateClaim ...$claims): ?Result
    {
        $companyId = $actor->companyId ?? throw new LogicException('Zprávu s odkazem do portálu posílá parťák za firmu.');

        return CompanyContext::run($companyId, function () use ($actor, $jobId, $templateId, $idempotencyKey, $channel, $claims): ?Result {
            if ($this->outbox->hasMessage([$idempotencyKey])) {
                return null;
            }
            $customer = JobCustomer::of($jobId);
            $room = RoomCustomer::roomIdOfPerson($customer);
            if ($room === null || RoomCustomer::refused($room) || ! in_array($channel, $this->outbox->offer($room)->channels, true)) {
                return null;
            }
            try {
                $link = PortalLinkClaim::issued($this->links, $actor, $jobId, $customer);
            } catch (Rejection) {
                return null;
            }

            return $this->outbox->send($actor, $room, $this->templates->render($templateId, $link, ...$claims), InitiatedBy::Tradesman, $idempotencyKey, via: $channel, reachableOnly: true);
        });
    }

    /** Kanál zprávy zařazené pod klíčem `$idempotencyKey`, nebo `null`, když žádná není. Čte ve firmě z kontextu volajícího. */
    public function sentVia(string $idempotencyKey): ?string
    {
        $channel = RoomMessage::query()->where('idempotency_key', $idempotencyKey)->where('direction', MessageDirection::Outbound)->value('channel');

        return is_string($channel) ? $channel : null;
    }

    /** Řekl zákazník zakázky `$jobId` „nepište mi“? Čte ve firmě z kontextu volajícího. */
    public function refused(string $jobId): bool
    {
        $room = RoomCustomer::roomIdOfPerson(JobCustomer::of($jobId));

        return $room !== null && RoomCustomer::refused($room);
    }

    /**
     * Jak kanál `$channel` říct ve větě o odeslání („a poslat ji zákazníkovi SMS?“, „odešel do výlohy“); slova kanálů
     * jsou data v `lang/cs/channels.php`, ne větvení podle kanálu.
     *
     * @throws LogicException kanál slovo nemá (nový kanál bez řádku v `lang/cs/channels.php`)
     */
    public static function via(string $channel): string
    {
        $key = "channels.via.{$channel}";
        $words = __($key);

        return is_string($words) && $words !== $key ? $words : throw new LogicException("Kanál {$channel} nemá slovo pro větu o odeslání.");
    }
}
