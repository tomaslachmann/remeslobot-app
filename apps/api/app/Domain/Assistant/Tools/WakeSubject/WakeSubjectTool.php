<?php

namespace App\Domain\Assistant\Tools\WakeSubject;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\WakeCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Subjects\ExistingSubject;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Events\CueSubject;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Porada vyvolá zamyšlení nad jedním člověkem nebo zakázkou `wake_subject(subject_type, subject_id)` (#263,
 * ADR 0044): založí podnět `event` se zdrojem `briefing:{turn_id}:{subject}` a budí ho jako každý jiný podnět,
 * tedy přes stráže a stropy. Porada sama jednotlivým lidem nic neposílá; co se s věcí stane, rozhodne až
 * tah nad ní. Kdy se nad kým zamyslet, posoudí Bára; kód jen ověří, že subjekt je ve firmě (`ExistingSubject`)
 * a že to není firma sama (ta se probouzí časem). Druhé volání pro tentýž subjekt v tahu nic nezaloží (UNIQUE).
 */
final readonly class WakeSubjectTool implements TurnTool
{
    public const string NAME = 'wake_subject';

    private const string DESCRIPTION = 'Zavolej v poradě, když u člověka nebo zakázky zjistíš něco, nad čím se má zamyslet jeho vlastní tah. '
        .'Sama nikomu nepíšeš, jen na věc upozorníš. Tím tah neskončí.';

    public const string WOKEN = 'Hotovo, nad tou věcí se zamyslí samostatný tah.';

    public const string ALREADY = 'Nad tou věcí jsi tah už vyvolala, znovu ho nevyvolávej.';

    public const string NOT_FOUND = 'Takový člověk ani taková zakázka ve firmě není.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'subject_type' => ['type' => 'string', 'enum' => self::types(), 'description' => 'Druh věci: room je člověk (jeho místnost), job je zakázka.'],
            'subject_id' => ['type' => 'string', 'description' => 'ID místnosti nebo zakázky ze složky.'],
        ]), StrictSchema::JSON_FLAGS));
    }

    /** Založení podnětu nic neposílá ani nemění data mimo podněty: třída rizika Free. */
    public function riskType(): string
    {
        return RecordCue::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    /** Jen porada Hlídače. */
    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $type = $call->input['subject_type'] ?? null;
        $id = $call->input['subject_id'] ?? null;
        if (! is_string($type) || ! in_array($type, self::types(), true) || ! is_string($id) || ! Str::isUuid($id)) {
            return ToolOutcome::error(self::NOT_FOUND);
        }
        $subject = app(TurnSubjects::class)->get($type);
        $company = $run->turn->companyId;
        if (! $subject instanceof ExistingSubject || ! CompanyContext::run($company, fn () => $subject->existsInCompany($id))) {
            return ToolOutcome::error(self::NOT_FOUND);
        }
        $actions = app(Actions::class);
        $result = $actions->run($run->actor(), new RecordCue(
            $type, $id, CueKind::Event, "briefing:{$run->turn->id}:{$id}",
            now()->toIso8601ZuluString('microsecond'),
            (string) CompanyContext::run($company, fn () => TurnClock::timezone()->localDate(now())),
        ), $run->idempotencyKey);
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, "Nešlo vyvolat: {$result->reason}");
        }
        $cueId = $result->data['cue_id'] ?? null;
        if (($result->data['wake'] ?? false) === true && is_string($cueId)) {
            $actions->run($run->actor(), new WakeCue($cueId, immediate: true));
        }

        return ToolOutcome::fromAction($result, ($result->data['created'] ?? false) === true ? self::WOKEN : self::ALREADY);
    }

    /**
     * Druhy subjektu, nad kterými se dá zamyslet zvlášť: bez firmy, ta se probouzí časem.
     *
     * @return list<string>
     */
    private static function types(): array
    {
        return array_values(array_diff(CueSubject::TYPES, [CueSubject::COMPANY]));
    }
}
