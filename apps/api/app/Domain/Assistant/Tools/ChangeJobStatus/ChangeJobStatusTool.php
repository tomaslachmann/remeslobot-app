<?php

namespace App\Domain\Assistant\Tools\ChangeJobStatus;

use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\ChangeJobStatus\Watcher\ChangeJobStatusOnAnswerTool;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatusPolicy;

/**
 * Stav zakázky z věty řemeslníka `change_job_status(job_id, status, close_reason, note)` (#1574, story #55 UC-4): „Novák
 * padlo, moc drahý“, „u Nováka hotovo“, „Horáková to zrušila“. Vážný krok, proto vlastní nástroj, ne součást drobných
 * úprav zakázky. Stav, důvod z výčtu {@see CloseReason} i poznámku určí model z věty; kód jen zavolá ruční přepis
 * {@see OverrideJobStatus} s aktuální verzí a odmítnutí z {@see JobStatusPolicy::refusal()} vrátí modelu jako fakt.
 * Jádro sdílí s variantou Hlídače ({@see JobStatusChange}).
 *
 * Zakladatel 25. 11. 2026: stav se mění rovnou, bez karty, s krokem v deníku, který jde vrátit (`ChangeJobStatusStep`);
 * uzavřenou zakázku vrátí `status: reopen` do stavu před uzavřením a v deníku zůstane obojí; omylem založená zakázka se
 * nemaže, uzavře se s důvodem `created_by_mistake`. Zákazníkovi nic neodchází.
 *
 * Schéma není strict: strict nástroje režimu řemeslníka hlídá rozpočet schémat ({@see SchemaBudget}), vstup ověří kód.
 *
 * Jen režim řemeslníka. Odpověď řemeslníka na otázku myšlení („Jak to dopadlo?“) nepřichází v jeho rozhovoru: založí
 * podnět a zpracuje ji další myšlení, které stav mění variantou {@see ChangeJobStatusOnAnswerTool} (#1914). Zákazník
 * stav nemění (`ToolModeSidesTest`, `CustomerNever`).
 */
final readonly class ChangeJobStatusTool implements TurnTool
{
    public const string NAME = 'change_job_status';

    /** Hodnota `status`, která uzavřenou zakázku vrátí do stavu před uzavřením. */
    public const string REOPEN = JobStatusChange::REOPEN;

    public const string UNKNOWN_JOB = JobStatusChange::UNKNOWN_JOB;

    public const string NOT_REOPENABLE = JobStatusChange::NOT_REOPENABLE;

    public const string NOT_REOPENABLE_CLOSED = 'Stav se nezměnil: zakázka vznikla rovnou uzavřená a stav před uzavřením nemá, takže ji vrátit nejde. Řekni to řemeslníkovi.';

    public const string LIVE_APPOINTMENT = 'Termín zakázky se tím nezrušil: má čekající nebo domluvený termín. Zeptej se řemeslníka, jestli ho zrušit (cancel_appointment).';

    public const string CHANGED = 'Stav zakázky je změněný z %s na %s. Zákazníkovi nic neodešlo. Řekni řemeslníkovi, co jsi změnila.';

    public const string ALREADY = 'Stav zakázky už je změněný na %s, nic dalšího se nezměnilo. Zákazníkovi nic neodešlo. Řekni řemeslníkovi, co jsi změnila.';

    public const string CONFLICT = JobStatusChange::CONFLICT;

    private const string DESCRIPTION = 'Změní stav zakázky podle toho, co řemeslník řekl: jak to dopadlo, že je hotovo, že to zákazník zrušil, nebo že padlo. '
        .'Mění se rovnou, zákazníkovi nic neodchází. Termíny a nabídky zakázky se tím nemění; když má zakázka termín, výsledek to řekne. Zakázku najdi přes search_records nebo get_record a pošli její job_id; když nepoznáš, kterou myslí, zeptej se. '
        .JobStatusChange::RULES
        .'Když řemeslník řekne, že uzavření byl omyl, pošli status reopen a zakázka se vrátí do stavu před uzavřením. '
        .'Když stav nejde změnit, výsledek řekne proč; řekni mu to lidsky a nabídni stav, který jde.';

    public function __construct(private JobStatusChange $change) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object($this->change->properties()), StrictSchema::JSON_FLAGS));
    }

    /** Třída rizika je typ akce (ADR 0041): volná za uživatele, zákazník nikdy. */
    public function riskType(): string
    {
        return OverrideJobStatus::class;
    }

    /** Zákazník zakázky z `job_id`; místnost tah řemeslníka nemá. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::ofJob($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return $this->change->run($call, $run, [
            'changed' => self::CHANGED,
            'already' => self::ALREADY,
            'live' => self::LIVE_APPOINTMENT,
            'notReopenableClosed' => self::NOT_REOPENABLE_CLOSED,
        ]);
    }
}
