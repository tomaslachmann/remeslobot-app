<?php

namespace App\Domain\CustomerPortal\Quotes\Steps\Ask;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\Steps\PortalStep;
use App\Domain\CustomerPortal\Steps\PortalStepInput;
use App\Domain\CustomerPortal\Steps\StepRejection;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * „Mám dotaz“ k nabídce (#274, návrh 18b a 34c): text zákazníka jde jedinou cestou příchozích zpráv
 * ({@see Inbox::receive()}, kanál `portal`) do místnosti autora. Tah nad ní pak, jako u každé příchozí zprávy,
 * připraví řemeslníkovi návrh (#31). Odesílatel je příjemce odkazu, jen z odkazu, nikdy ze vstupu. Místnost
 * je jeho vlastní, na rozdíl od jeho SMS (#137): kontaktní osoba tak nedostane tah v rozsahu celého zákazníka, tedy ani
 * k jeho jiným zakázkám (rozhodnutí orchestrátora k review #1388, ADR 0047).
 *
 * Předmětem je nabídka zakázky odkazu, která už odešla (zákazník ji viděl). Vazbu dotazu na nabídku zpráva
 * nenese: příchozí zpráva pro ni strukturované pole nemá a nový sloupec se kvůli tomu nepřidává (rozhodnutí
 * orchestrátora 22. 11. 2026, #274); o kterou nabídku jde, pozná tah z kontextu zakázky.
 *
 * Klíč idempotence formuláře je ID zprávy u poskytovatele: dvojí odeslání se uloží jednou.
 */
final readonly class AskStep implements PortalStep
{
    /**
     * Zpráva se do místnosti neuložila: týž klíč s jiným textem (`provider_message_conflict`, třeba zpět
     * v prohlížeči a upravený text), nebo odesílatel odkazu už není známý (smazaný či sloučený člověk).
     */
    public const string NOT_RECEIVED = 'question_not_received';

    public function __construct(private Inbox $inbox) {}

    public function name(): string
    {
        return 'ask';
    }

    public function run(Actor $actor, PortalLink $link, PortalStepInput $input): ?Result
    {
        // Odkaz na člověka zakázku ani nabídky nemá, dotaz přes něj nejde (#1881).
        $sent = CompanyContext::run($link->company_id, fn (): array => $link->withJob(fn (string $jobId): array => SentQuotes::ofJob($jobId), fn (): array => []));
        // Formulář bez textu stránka nevykresluje; nabídku, která neodešla, stránka neukazuje.
        if (! in_array($input->subject, $sent, true) || $input->text === null) {
            return null;
        }
        // Zprávu vkládá systém firmy jako u výlohy: příjem není akce zakázky, strop odkazu by ho odmítl.
        $received = $this->inbox->receive($link->company_id, new IncomingMessage(
            channel: 'portal',
            provider: 'portal',
            providerMessageId: $input->key,
            body: $input->text,
            senderPersonId: $link->person_id,
        ));

        return $received->messageId !== null
            ? new Result(Outcome::Ok, null, ['message_id' => $received->messageId, 'room_id' => $received->roomId])
            : StepRejection::of(self::NOT_RECEIVED, $received->reason ?? 'Dotaz se do místnosti neuložil.');
    }
}
