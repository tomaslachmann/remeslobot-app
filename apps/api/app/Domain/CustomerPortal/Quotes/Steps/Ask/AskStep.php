<?php

namespace App\Domain\CustomerPortal\Quotes\Steps\Ask;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\Steps\PortalStep;
use App\Domain\CustomerPortal\Steps\PortalStepInput;
use App\Domain\CustomerPortal\Steps\StepRejection;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * „Mám dotaz“ k nabídce (#274, návrh 18b a 34c): text zákazníka jde jedinou cestou příchozích zpráv
 * ({@see Inbox::receive()}, kanál `portal`) do místnosti zákazníka zakázky. Tah nad ní pak, jako u každé
 * příchozí zprávy, připraví řemeslníkovi návrh (#31). Odesílatel je příjemce odkazu a místnost je zákazníka
 * zakázky odkazu, obojí jen z odkazu, nikdy ze vstupu (kontaktní osoba píše do místnosti zákazníka).
 *
 * Předmětem je nabídka zakázky odkazu, která už odešla (zákazník ji viděl). Vazbu dotazu na nabídku zpráva
 * nenese: příchozí zpráva pro ni strukturované pole nemá a nový sloupec se kvůli tomu nepřidává (rozhodnutí
 * orchestrátora 22. 11. 2026, #274); o kterou nabídku jde, pozná tah z kontextu zakázky.
 *
 * Klíč idempotence formuláře je ID zprávy u poskytovatele: dvojí odeslání se uloží jednou.
 */
final readonly class AskStep implements PortalStep
{
    /** Zpráva se do místnosti neuložila (odesílatel vyřazený filtrem, odmítnutí příjmu). */
    public const string NOT_RECEIVED = 'question_not_received';

    public function __construct(private Inbox $inbox) {}

    public function name(): string
    {
        return 'ask';
    }

    public function run(Actor $actor, PortalLink $link, PortalStepInput $input): ?Result
    {
        $room = CompanyContext::run($link->company_id, function () use ($link, $input): ?string {
            $quote = Quote::query()->where('job_id', $link->job_id)->whereKey($input->subject)->first();

            return $quote === null || SentQuotes::latest($quote->id) === null ? null : JobCustomer::of($link->job_id);
        });
        // Formulář bez textu stránka nevykresluje; nabídku, která neodešla, stránka neukazuje.
        if ($room === null || $input->text === null) {
            return null;
        }
        // Zprávu vkládá systém firmy jako u výlohy: příjem není akce zakázky, strop odkazu by ho odmítl.
        $received = $this->inbox->receive($link->company_id, new IncomingMessage(
            channel: 'portal',
            provider: 'portal',
            providerMessageId: $input->key,
            body: $input->text,
            senderPersonId: $link->person_id,
            roomPersonId: $room,
        ));

        return $received->messageId !== null
            ? new Result(Outcome::Ok, null, ['message_id' => $received->messageId, 'room_id' => $received->roomId])
            : StepRejection::of(self::NOT_RECEIVED, $received->reason ?? 'Dotaz se do místnosti neuložil.');
    }
}
