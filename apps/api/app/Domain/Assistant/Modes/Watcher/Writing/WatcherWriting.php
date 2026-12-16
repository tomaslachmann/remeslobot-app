<?php

namespace App\Domain\Assistant\Modes\Watcher\Writing;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\Outgoing\WatcherMessage\WatcherMessageChannel;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Support\Tenancy\CompanyContext;

/**
 * Hlídač píše zákazníkovi z myšlení (#1281, ADR 0044): příjemce je zákazník ze složky subjektu tahu, nikdy argument
 * modelu ({@see TemplateDraft::reachableFocus()}; kdo ještě nenapsal, dostane místnost na zapsaný kontakt, #1936).
 * Zpráva jde s původem `assistant`, takže ji drží strop zahajovaných zpráv a tiché hodiny. Nejvýš jedna zpráva nebo
 * karta na tah i dohromady se šablonou a tím tah končí ({@see TemplateGuards::already()}). Před kontrolou zastaví zprávu
 * zákaz kontaktu, „nikdy nezahajuj“, „mluvím jen já“, tvrdý strop útraty ({@see TemplateGuards::initiating()}) a dohoda
 * o zprávách ({@see OwnTextAgreement}); při úrovni „udělá a dá vědět“ dostane řemeslník po předání oznámení s textem
 * zprávy ({@see TemplateNotice::queued()}; zakladatel 14. 12. 2026: „Oznámení po odeslání (Doporučeno)“).
 *
 * Dohoda a pojistky se berou z kontejneru až při volání: registr nástrojů žije celý běh workeru ({@see TurnTools})
 * a test nahradí port brány až po jeho sestavení.
 */
final readonly class WatcherWriting implements CustomerWriting
{
    public function __construct(private TemplateDraft $drafts, private TemplateGuards $guards, private TemplateNotice $notices) {}

    public function name(): string
    {
        return AssistantMode::Watcher->value;
    }

    public function channel(): string
    {
        return WatcherMessageChannel::NAME;
    }

    /** Zákazník místnosti, kam zpráva půjde, ze složky subjektu tahu; nikdy z argumentu modelu. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return $this->drafts->focus($turn->companyId, $turn->subjectType, $turn->subjectId)['person_id'] ?? null;
    }

    public function already(ToolRun $run): ?ToolOutcome
    {
        return $this->guards->already($run->turn);
    }

    /** Argumenty cíle (`room_id`, `person_id`, `name`) Hlídač nebere: cíl je subjekt tahu. */
    public function target(ToolCall $call, ToolRun $run): array|ToolOutcome
    {
        $focus = $this->drafts->reachableFocus($run);
        $room = $focus['room_id'] ?? null;

        return $room === null ? ToolOutcome::error(WriteCustomerTool::NO_CUSTOMER) : ['room_id' => $room, 'person_id' => $focus['person_id'] ?? null, 'job_id' => $focus['job_id'] ?? null];
    }

    public function refusal(ToolRun $run, array $target, ?string $topic): ?string
    {
        return $this->guards->initiating($run->turn, $target['room_id'], CustomerStop::agreementTopic(null, $topic), $target['job_id'])
            ?? app(OwnTextAgreement::class)->refusal($run, $target['room_id'], $target['person_id'], $topic);
    }

    public function queued(): string
    {
        return WriteCustomerTool::QUEUED;
    }

    public function endsTurn(): bool
    {
        return true;
    }

    /**
     * Oznámení, když ho dohoda chce ({@see OwnTextAgreement::tells()}). Text složí jádro tahu až po předání ze zprávy pod
     * klíčem volání a podle jejího stavu: zpráva zdržená na okno zpráv „odejde“, jinak „napsala jsem“. Obnovený tah ho
     * dostane stejně; založení drží klíč volání.
     */
    public function notice(ToolCall $call, ToolRun $run, ?string $topic): ?PendingNotice
    {
        return CompanyContext::run($run->turn->companyId, function () use ($run, $topic): ?PendingNotice {
            $focus = $this->drafts->reachableFocus($run);
            $room = $focus['room_id'] ?? null;

            return $room !== null && app(OwnTextAgreement::class)->tells($run, $room, $focus['person_id'] ?? null, $topic)
                ? new PendingNotice(fn (): string => $this->notices->queued($run->turn, $run->idempotencyKey), null)
                : null;
        });
    }
}
