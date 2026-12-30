<?php

namespace App\Domain\Assistant\InitiatedMessage\Writing;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rules\Authorization\Decision;
use App\Support\Registry\Named;

/**
 * Jak `write_customer` píše zákazníkovi v jednom režimu tahu (#1997), modul registrovaný pod
 * {@see AssistantServiceProvider::CUSTOMER_WRITINGS}; jméno modulu je hodnota režimu. Nástroj se podle režimu
 * nevětví: komu zpráva jde, s jakým původem, co ji zastaví, kolik zpráv tah unese, jestli jím tah končí, co pak
 * řemeslník dostane i věty pro model k režimu říká modul. Text, kontrola tvrzení a doručení jsou pro všechny režimy stejné.
 *
 * @phpstan-type Target array{room_id: string, person_id: ?string, job_id: ?string, job_proposed: bool}
 */
interface CustomerWriting extends Named
{
    /** Věta popisu nástroje k režimu: kdy a komu v něm Bára píše. */
    public function brief(): string;

    /**
     * Pole schématu, která modul čte navíc k `text` a `topic` (nepovinná).
     *
     * @return array<string, array<string, mixed>>
     */
    public function fields(): array;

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

    /** Text pro model, když místnost příjemce nemá kanál, kterým zahajovaná zpráva odejde. */
    public function noChannel(): string;

    /**
     * Proč zpráva příjemci `$target` s tématem `$topic` neodejde (pojistky, dohoda o zprávách), nebo `null`. Čte ve firmě
     * tahu; běží před kontrolou tvrzení, ať se za zprávu, která odejít nemůže, neplatí.
     *
     * @param  Target  $target
     */
    public function refusal(ToolCall $call, ToolRun $run, array $target, ?string $topic): ?string;

    /**
     * Smí řemeslník kartou pustit zákaz ze své dohody, který se zprávy týká jistě a který by ji odmítl v {@see refusal()}? Vrátí
     * odmítnutí pro případ, že zprávu nechtěl: to řekne až kontrola ({@see origin()}); `null`, když pustit nejde. Čte ve firmě tahu.
     *
     * @param  Target  $target
     */
    public function liftable(ToolRun $run, array $target): ?string;

    /**
     * Má model v kontextu tahu větu o představení pro výchozí kanál místnosti (`OpeningBrief::ofRoom()` bez kanálu)? Jinou
     * větu (jiný kanál z volání, nebo žádnou v kontextu) dostane od nástroje (`OpeningCheck`, review #2070 S3).
     */
    public function openingInContext(): bool;

    /**
     * Potřebuje zpráva příjemci `$target`, o které dohody rozhodly `$decision` ({@see OwnTextAgreement::of()}), souhlas řemeslníka? Pak z textu, který projde kontrolou
     * tvrzení, vznikne karta se zněním místo odeslání (#2072). Čte ve firmě tahu; běží po {@see refusal()} bez důvodu
     * a před kontrolou: zákaz zadaný během ní zprávu zastaví v odchozích zprávách a karta z ní nevznikne.
     *
     * @param  Target  $target
     */
    public function needsApproval(ToolCall $call, ToolRun $run, array $target, Decision $decision): bool;

    /**
     * Drží zprávu příjemci `$target` okno zpráv nebo denní strop? Pak z ní vznikne karta jako u {@see needsApproval()}. Ptá se až po
     * kontrole, protože záleží na původu ({@see origin()}). Čte ve firmě tahu.
     *
     * @param  Target  $target
     * @param  array<string, bool>  $answers  odpovědi kontroly na otázky kanálu modulu (`AsksCheck`); prázdné, když se ho na nic neptal
     */
    public function held(ToolCall $call, ToolRun $run, array $target, array $answers): bool;

    /**
     * Podklady kontroly tvrzení pro zprávu příjemci `$target` navíc k podkladům tahu (`CheckFacts`): dodá je kód, model
     * na žádnou oporu neodkazuje (#2064 D2). Čte ve firmě tahu; běží až po {@see refusal()}.
     *
     * @param  Target  $target
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public function facts(ToolCall $call, ToolRun $run, array $target): array;

    /**
     * Původ zprávy v odchozích zprávách: podle něj platí tiché hodiny, strop a zákaz kontaktu. Čte ve firmě tahu sám.
     *
     * @param  array<string, bool>  $answers  jako u {@see held()}
     */
    public function origin(ToolCall $call, ToolRun $run, array $answers): InitiatedBy;

    /** Text pro model, když zprávu po kontrole odmítnou odchozí zprávy; `%s` je jejich důvod. */
    public function notSent(): string;

    /** Text pro model, když je zpráva zařazená k odeslání; `$personId` je její příjemce (u obnoveného tahu `null`). */
    public function queued(ToolRun $run, ?string $personId): string;

    /**
     * Text pro model, když zpráva čeká na souhlas řemeslníka ({@see needsApproval()}); `$personId` je její příjemce
     * (u obnoveného tahu `null`). Na co čeká a id připojí jádro tahu (`WaitingStepNote`).
     */
    public function pending(ToolRun $run, ?string $personId): string;

    /** Končí zařazená zpráva tah? */
    public function endsTurn(): bool;

    /** Oznámení řemeslníkovi, které jádro tahu založí po předání, nebo `null`. */
    public function notice(ToolCall $call, ToolRun $run, ?string $topic): ?PendingNotice;
}
