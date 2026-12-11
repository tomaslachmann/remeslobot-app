<?php

namespace App\Domain\Assistant\Tools\ChangeJobStatus\Watcher;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\CallActor;
use App\Domain\Assistant\Modes\Watcher\Answers\AnsweringMember;
use App\Domain\Assistant\Modes\Watcher\Decisions\TurnConclusion;
use App\Domain\Assistant\Tools\ChangeJobStatus\ChangeJobStatusTool;
use App\Domain\Assistant\Tools\ChangeJobStatus\JobStatusChange;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\FollowsTradesmanAnswer;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Jobs\Actions\OverrideJobStatus;

/**
 * Stav zakázky z odpovědi řemeslníka na otázku myšlení (#1914, návrh varianta A, díl T2): „Jak to dopadlo?“ → „padlo“.
 * Varianta {@see ChangeJobStatusTool} pro Hlídače, jádro sdílí ({@see JobStatusChange}). Zakladatel 11. 12. 2026 (volba
 * doslova): „Rovnou, s krokem v deníku (Doporučeno)“, odpověď řemeslníka je jeho pokyn, stejně jako když to řekne
 * v rozhovoru; a „ty asi nechapes ze watcher je "vedomi" bary co pracuje kdyz ona spi - je to porad bara“.
 *
 * Značka {@see FollowsTradesmanAnswer}: volání řekne kartu (`card_id`) a zakázku (`job_id`). Jestli je to opravdu
 * odpověď člena, kterou vzal tenhle tah, nad touto zakázkou nebo místností jejího zákazníka, ověří kód režimu
 * ({@see AnsweringMember}); teprve pak volání jedná za toho, kdo odpověděl ({@see CallActor}), jinak jedná jako Hlídač
 * a třída rizika {@see OverrideJobStatus} (zákazník nikdy) ho odmítne. Zakázka z `answerRef()` je tatáž, do které
 * provedení zapíše ({@see JobPerson::jobId()} v obou). Provedení nečte nic, co podle `actsForUser()` pozná rozhovor.
 *
 * Krok v deníku má jako varianta rozhovoru (`ChangeJobStatusOnAnswerStep`); zákazníkovi nic neodchází, řemeslníkovi
 * nic nového nepřijde (odpověď už dal), změnu vrátí `reopen` jako v rozhovoru. Změna stavu je podnět jako z rozhovoru,
 * takže mimo uzavření bez otevřeného dokladu probudí další myslící tah; ten už odpověď nemá a stav znovu nezmění.
 *
 * Známá mezera mimo tento nástroj (review #1937 L3): tah, který jen změnil stav, zapíše závěr tahu
 * ({@see TurnConclusion}) jako mlčení, protože za čin bere jen návrh nebo zprávu zákazníkovi. Deník kroků je pravdivý.
 */
final readonly class ChangeJobStatusOnAnswerTool implements FollowsTradesmanAnswer
{
    public const string NAME = 'change_job_status_on_answer';

    public const string CHANGED = 'Stav zakázky je změněný z %s na %s podle odpovědi řemeslníka. Zákazníkovi nic neodešlo. Řemeslník to ví ze své odpovědi: na změnu stavu se ho znovu neptej a neoznamuj mu ji.';

    public const string ALREADY = 'Stav zakázky už je změněný na %s, nic dalšího se nezměnilo. Zákazníkovi nic neodešlo. Na změnu stavu se řemeslníka znovu neptej a neoznamuj mu ji.';

    public const string LIVE_APPOINTMENT = 'Termín zakázky se tím ale nezrušil: má čekající nebo domluvený termín. O termínu dej řemeslníkovi vědět (notify_tradesman), ať rozhodne, jestli ho zrušit.';

    public const string NOT_REOPENABLE_CLOSED = 'Stav se nezměnil: zakázka vznikla rovnou uzavřená a stav před uzavřením nemá, takže ji vrátit nejde. Dej to řemeslníkovi vědět (notify_tradesman).';

    private const string DESCRIPTION = 'Zavolej, když ti řemeslník odpověděl na tvou otázku z přemýšlení (je v settled_cards) a z jeho odpovědi plyne, jak zakázka dopadla: že padlo, že je hotovo, že to zákazník zrušil. '
        .'Holé „ne“ ani odpověď na jinou otázku k tomu nestačí. '
        .'Stav změníš rovnou, jako by ti to řekl v rozhovoru; zákazníkovi nic neodchází. Do card_id dej id té otázky a do job_id zakázku, které se odpověď týká. '
        .'Bez jeho odpovědi stav neměň, ani podle toho, co napsal zákazník; když z odpovědi nepoznáš, jaký stav nebo kterou zakázku myslí, zeptej se ho. '
        .'Důvod do close_reason ber z jeho odpovědi; když z ní neplyne, dej other. '
        .'Termíny a nabídky zakázky se tím nemění; když má zakázka termín, výsledek to řekne. '
        .JobStatusChange::RULES
        .'Když stav nejde změnit, výsledek řekne proč.';

    private const string CARD_DESCRIPTION = 'id tvé otázky ze settled_cards, na kterou řemeslník odpověděl.';

    public function __construct(private JobStatusChange $change) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'card_id' => ['type' => 'string', 'description' => self::CARD_DESCRIPTION],
            ...$this->change->properties(),
        ]), StrictSchema::JSON_FLAGS));
    }

    /** Třída rizika je typ akce (ADR 0041): volná za uživatele, zákazník nikdy; Hlídač bez ověřené odpovědi taky ne. */
    public function riskType(): string
    {
        return OverrideJobStatus::class;
    }

    /** Karta z `card_id` a zakázka z `job_id` v témž tvaru, v jakém do ní provedení zapíše. */
    public function answerRef(ToolCall $call): ?array
    {
        $card = $call->input['card_id'] ?? null;

        return is_string($card) ? ['cardId' => $card, 'jobId' => JobPerson::jobId($call) ?? ''] : null;
    }

    /** Zákazník zakázky z `job_id`; brána ho porovná se subjektem tahu. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::ofJob($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    /** Jen Hlídač: v rozhovoru mění stav {@see ChangeJobStatusTool}. */
    public function modes(): array
    {
        return [AssistantMode::Watcher];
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
