<?php

namespace App\Domain\Assistant\Modes\Watcher\Writing;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\InitiatedMessage\InitiatedDelivery;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\Modes\Watcher\Answers\AnsweringMember;
use App\Domain\Assistant\Outgoing\WatcherMessage\WatcherMessageChannel;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\Tools\WriteCustomer\About\MessageJob;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rules\Authorization\Decision;
use App\Support\Tenancy\CompanyContext;

/**
 * Hlídač píše zákazníkovi z myšlení (#1281, ADR 0044): příjemce je zákazník ze složky subjektu tahu, nikdy argument
 * modelu ({@see TemplateDraft::reachableFocus()}; kdo ještě nenapsal, dostane místnost na zapsaný kontakt, #1936).
 * Zpráva jde s původem `assistant`, takže ji drží strop zahajovaných zpráv a tiché hodiny. Nejvýš jedna zpráva nebo
 * karta na tah i dohromady se šablonou a tím tah končí ({@see TemplateGuards::already()}). Před kontrolou zastaví zprávu
 * zákaz kontaktu, „nikdy nezahajuj“, „mluvím jen já“ a tvrdý strop útraty ({@see TemplateGuards::initiating()}). Když
 * nejkonkrétnější dohoda o tématu nebo o zprávách říká „zeptej se“ nebo žádná není ({@see OwnTextAgreement}), vznikne
 * z téhož ověřeného znění karta ({@see needsApproval()}, #1281 A4), stejně jako v rozhovoru s řemeslníkem: o odeslání
 * nebo kartě rozhoduje dohoda, ne model. Když dohoda o komunikaci neříká jinak, dostane řemeslník po předání oznámení s textem
 * zprávy ({@see TemplateNotice::queued()}; zakladatel 14. 12. 2026: „Oznámení po odeslání (Doporučeno)“).
 *
 * Dohoda a pojistky se berou z kontejneru až při volání: registr nástrojů žije celý běh workeru ({@see TurnTools})
 * a test nahradí port brány až po jeho sestavení.
 */
final readonly class WatcherWriting implements CustomerWriting
{
    /** TODO(#746): věty popisu přesunuté z popisu nástroje, upravená je jen první. */
    public const string BRIEF = 'Při zamyšlení píšeš zákazníkovi zamyšlení, když se nehodí žádná šablona (send_customer_template); room_id, person_id ani name nevyplňuj. Pošleš mu nejvýš jednu zprávu za zamyšlení (i dohromady se send_customer_template) a tím zamyšlení končí. Když v ní něco nemá oporu, dostaneš důvod a máš jeden další pokus. '
        .'Smíš předat i to, co ti řemeslník právě odpověděl na tvou otázku (vstup zamyšlení je jeho odpověď na tvou kartu): vlastními slovy, nic nepřidávej a slevu takhle nepředávej. Co má slíbit, potvrdit nebo rozhodnout řemeslník, nepiš a zeptej se ho (ask_for_decision). '
        .'Zpráva ze zamyšlení nemusí odejít hned (večer a v noci čeká do rána), proto v ní nepiš „dnes“ ani „zítra“: den jmenuj dnem v týdnu nebo datem. Den z odpovědi řemeslníka převeď podle toho, kdy odpověděl (answered u jeho odpovědi v settled_cards). '
        .'Zprávu, která zákazníkovi nedošla (undelivered_message ve složce), pošleš sama znovu jiným kanálem: resend s jejím message_id a channel, text nepiš.';

    public function __construct(private TemplateDraft $drafts, private TemplateGuards $guards, private TemplateNotice $notices) {}

    public function name(): string
    {
        return AssistantMode::Watcher->value;
    }

    public function brief(): string
    {
        return self::BRIEF;
    }

    /** Cíl je subjekt tahu, pole navíc Hlídač nečte. */
    public function fields(): array
    {
        return [];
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

    /** Argumenty cíle (`room_id`, `person_id`, `name`) Hlídač nebere: cíl je subjekt tahu; zakázku ({@see MessageJob}) ano. */
    public function target(ToolCall $call, ToolRun $run): array|ToolOutcome
    {
        $focus = $this->drafts->reachableFocus($run);
        $room = $focus['room_id'] ?? null;

        if ($room === null) {
            return ToolOutcome::error(WriteCustomerTool::NO_CUSTOMER);
        }
        $person = $focus['person_id'] ?? null;
        $job = app(MessageJob::class)->of($call, $person);
        if ($job instanceof ToolOutcome) {
            return $job;
        }
        // Slova řemeslníka jsou o zakázce, nad kterou Bára otázku položila: řekl ji záznam karty. Zakázka, nad kterou Bára
        // myslí, neříká, o které zpráva je: tu jen navrhuje.
        $answered = app(AnsweringMember::class)->jobOfRoom($run->turn, $room);
        $job ??= $answered ?? $focus['job_id'] ?? null;

        return ['room_id' => $room, 'person_id' => $person, 'job_id' => $job, 'job_proposed' => $job !== null && $job !== $answered];
    }

    public function noChannel(): string
    {
        return WriteCustomerTool::NO_CUSTOMER;
    }

    public function refusal(ToolCall $call, ToolRun $run, array $target, ?string $topic): ?string
    {
        return $this->guards->initiating($run->turn, $target['room_id'], null, $target['job_id'], $topic);
    }

    /** Zamyšlení je vlastní iniciativa Báry: zákaz, který se zprávy týká jistě, v něm nikdo nepustí. */
    public function liftable(ToolRun $run, array $target): null
    {
        return null;
    }

    /** Větu o představení pro výchozí kanál má Hlídač v kontextu tahu (`WatcherOpening`, #2033). */
    public function openingInContext(): bool
    {
        return true;
    }

    /**
     * Ke schválení jde zpráva, kterou nejkonkrétnější dohoda o tématu nebo o zprávách sama nedovolí, i když firma žádnou
     * nemá. Předání slov řemeslníka z jeho odpovědi dohoda nedrží ({@see OwnTextAgreement::refusal()}). Tiché hodiny ani strop
     * kartu nezakládají: zprávu z myšlení drží odchozí zprávy.
     */
    public function needsApproval(ToolCall $call, ToolRun $run, array $target, Decision $decision): bool
    {
        return app(OwnTextAgreement::class)->refusal($run, $target['room_id'], $decision) !== null;
    }

    /** Okno zpráv a strop drží zprávu z myšlení v odchozích zprávách, karta z nich nevzniká. */
    public function held(ToolCall $call, ToolRun $run, array $target, array $answers): bool
    {
        return false;
    }

    /** Slova řemeslníka z karty dostane kontrola od zdroje tahu (`CueSource`); jeho slova z rozhovoru (`TradesmanSaid`) Hlídač nedostává. */
    public function facts(ToolCall $call, ToolRun $run, array $target): array
    {
        return [];
    }

    /** Zpráva z myšlení je vždy z vlastní iniciativy: drží ji strop a tiché hodiny. */
    public function origin(ToolCall $call, ToolRun $run, array $answers): InitiatedBy
    {
        return InitiatedBy::Assistant;
    }

    public function notSent(): string
    {
        return InitiatedDelivery::NOT_SENT;
    }

    /** Hlídač píše zákazníkovi svého tahu, příjemce výsledku nepřidává. */
    public function queued(ToolRun $run, ?string $personId): string
    {
        return WriteCustomerTool::QUEUED;
    }

    /** Příjemce výsledek nepřidává: řemeslník ho vidí u zprávy a Bára mu v zamyšlení neodpovídá. */
    public function pending(ToolRun $run, ?string $personId): string
    {
        return CustomerCard::PENDING;
    }

    public function endsTurn(): bool
    {
        return true;
    }

    /**
     * Oznámení, když ho dohoda chce ({@see OwnTextAgreement::notifies()}). Text složí jádro tahu až po předání ze zprávy pod
     * klíčem volání a podle jejího stavu: zpráva zdržená na okno zpráv „odejde“, jinak „napsala jsem“. Obnovený tah ho
     * dostane stejně; založení drží klíč volání.
     */
    public function notice(ToolCall $call, ToolRun $run, ?string $topic): ?PendingNotice
    {
        return CompanyContext::run($run->turn->companyId, function () use ($run, $topic): ?PendingNotice {
            $focus = $this->drafts->reachableFocus($run);
            $room = $focus['room_id'] ?? null;

            return $room !== null && app(OwnTextAgreement::class)->notifies($run, $room, $focus['person_id'] ?? null, $topic)
                ? new PendingNotice(fn (): string => $this->notices->queued($run->turn, $run->idempotencyKey), null)
                : null;
        });
    }
}
