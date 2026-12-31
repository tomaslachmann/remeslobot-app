<?php

namespace App\Domain\Assistant\Modes\Watcher;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\InitiatedMessage\InitiatedDelivery;
use App\Domain\Assistant\Internal\TurnStop;
use App\Domain\Assistant\Modes\Watcher\Answers\AnsweringMember;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Rules\Authorization\Consent;

/**
 * Co Hlídač předá zákazníkovi z výsledku volání ({@see WatcherMode::handOver()}, ADR 0044): šablonu nebo vlastní text
 * po kontrole do místnosti zákazníka ze složky subjektu tahu. Předání samo je sdílené doručení zahajované zprávy
 * ({@see InitiatedDelivery}, #1997); Hlídač k němu přidá jen místnost a to, že tah, který přestal platit, nic nepošle.
 *
 * TODO(#1281): místnost vlastního textu se tu čte přes `SendCustomerTemplateTool::room()`, nástroj ji pro kontrolu čte
 * z téhož ohniska zvlášť; jedno místo v neutrálním modulu zahajované zprávy (review #1348 L3).
 */
final readonly class WatcherDelivery
{
    public const string NOT_SENT = InitiatedDelivery::NOT_SENT;

    public const string STOPPED = 'Mezitím se to změnilo, zpráva zákazníkovi neodešla.';

    public function __construct(private InitiatedDelivery $delivery, private SendCustomerTemplateTool $tool, private TemplateGuards $guards, private AnsweringMember $members) {}

    /**
     * Pošle šablonu nebo vlastní text z výsledku `$outcome`; výsledek bez nich vrátí beze změny. Tah, který přestal
     * platit, nic nepošle. Odmítnutí odchozími zprávami je chyba volání ({@see InitiatedDelivery::handOver()}).
     */
    public function handOver(Actor $actor, AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        if ($outcome->handover->template === null && $outcome->handover->reply === null) {
            return $outcome;
        }
        $room = $this->tool->room($turn);
        if ($room === null || app(TurnStop::class)->applies($turn)) {
            return ToolOutcome::endingError(self::STOPPED);
        }

        // Vlastní text, kterým Bára předává odpověď člena na svou kartu, pustil on; jinak dohoda.
        $relayed = $outcome->handover->reply !== null && $this->members->ofRoom($turn, $room) !== null;

        return $this->delivery->handOver($actor, $turn, $room, $callKey, $outcome, released: $relayed ? Consent::Member : Consent::Agreement);
    }

    /** Předal tah zákazníkovi zprávu? Rozhoduje, co odchozí zprávy přijaly, ne výsledek volání. */
    public function sent(AssistantTurn $turn): bool
    {
        return $this->guards->sent($turn);
    }
}
