<?php

namespace App\Domain\Assistant\InitiatedMessage\Writing;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Support\Registry\Named;

/**
 * Jak `write_customer` píše zákazníkovi v jednom režimu tahu (#1997), modul v podsložce `Writing/<Režim>` registrovaný
 * pod {@see AssistantServiceProvider::CUSTOMER_WRITINGS}; jméno modulu je hodnota režimu. Nástroj se podle režimu
 * nevětví: komu zpráva jde, co ji zastaví, kolik zpráv tah unese, jestli jím tah končí a co pak řemeslník dostane, říká
 * modul. Text, kontrola tvrzení a doručení jsou pro všechny režimy stejné.
 *
 * @phpstan-type Target array{room_id: string, person_id: ?string, job_id: ?string}
 */
interface CustomerWriting extends Named
{
    /** Kanál odchozího textu (`OutgoingChannels`): pokusy a slova nálezu podle toho, s kým Bára v tahu mluví. */
    public function channel(): string;

    /** Zákazník pro bránu (`TurnTool::person()`), nebo `null`, když ho určí až volání. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string;

    /** Chyba volání, když tah zprávu zákazníkovi už předal a další nesmí, ještě před určením příjemce; jinak `null`. */
    public function already(ToolRun $run): ?ToolOutcome;

    /**
     * Komu zpráva jde: místnost, člověk a zakázka, nebo chyba volání (nikdo, víc kandidátů, nedosažitelný). Čte ve firmě
     * tahu z `CompanyContext::run()` volajícího.
     *
     * @return Target|ToolOutcome
     */
    public function target(ToolCall $call, ToolRun $run): array|ToolOutcome;

    /**
     * Proč zpráva příjemci `$target` s tématem `$topic` neodejde (pojistky, dohoda o zprávách), nebo `null`. Čte ve firmě
     * tahu; běží před kontrolou tvrzení, ať se za zprávu, která odejít nemůže, neplatí.
     *
     * @param  Target  $target
     */
    public function refusal(ToolRun $run, array $target, ?string $topic): ?string;

    /** Text pro model, když je zpráva zařazená k odeslání. */
    public function queued(): string;

    /** Končí zařazená zpráva tah? */
    public function endsTurn(): bool;

    /** Oznámení řemeslníkovi, které jádro tahu založí po předání, nebo `null`. */
    public function notice(ToolCall $call, ToolRun $run, ?string $topic): ?PendingNotice;
}
