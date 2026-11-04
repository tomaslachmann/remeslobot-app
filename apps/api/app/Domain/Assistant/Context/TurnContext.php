<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Ai\Message;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Tool;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersonas;

/**
 * Kontext tahu ve vrstvách 1–6 (návrh §1.2): deterministicky z režimu, firmy, subjektu a vstupů.
 *
 * 1. nástroje režimu ve stabilním pořadí; 2. sdílený systém (`constitution.md`); 3. instrukce
 * režimu; 4. firma, persona parťáka ({@see PersonaBrief}) a scénář ({@see Script}); 5. subjekt
 * ({@see TurnSubject::describe()}); 6. vstupy v obalu `{source, received_at, body}`. Vrstvy 2–4
 * jsou stabilní prefix, 5 proměnná část systému, 6 první zpráva rozhovoru. Obnovený tah kontext
 * neskládá znovu, bere ho ze záznamu volání modelu.
 */
final readonly class TurnContext
{
    public function __construct(
        private TurnModes $modes,
        private TurnTools $tools,
        private Script $script,
        private AssistantPersonas $personas,
    ) {}

    /** Čte ve firmě tahu z `CompanyContext::run()` volajícího. */
    public function build(AssistantTurn $turn, TurnSubject $subject, TurnInputs $inputs): Prompt
    {
        $mode = $this->modes->of($turn->mode);

        return new Prompt(
            system: $subject->describe($turn, $inputs),
            messages: [Message::user($inputs->envelopeJson())],
            purpose: Prompt::PURPOSE_TURN,
            tools: $this->definitions($turn->mode),
            effort: $mode->effort(),
            thinking: $mode->thinking(),
            parallelToolCalls: $mode->parallelToolCalls(),
            stablePrefix: [
                PrefixSegment::short(self::constitution()),
                PrefixSegment::short($mode->instructions()),
                PrefixSegment::long($this->company($turn, $inputs)),
            ],
        );
    }

    /**
     * Verze agenta tahu (`assistant_turns.agent_version`, návrh §1.2): otisk vrstev 1–3, které
     * jsou pro všechny firmy stejné a mění se jen s kódem.
     */
    public function agentVersion(AssistantMode $mode): string
    {
        $definitions = array_map(fn (Tool $tool) => [$tool->name, $tool->description, $tool->parametersSchema, $tool->strict], $this->definitions($mode));

        return substr(hash('sha256', json_encode([self::constitution(), $this->modes->of($mode)->instructions(), $definitions], JSON_THROW_ON_ERROR)), 0, 16);
    }

    /**
     * @return list<Tool>
     */
    private function definitions(AssistantMode $mode): array
    {
        return array_map(fn (TurnTool $tool) => $tool->definition(), $this->tools->forMode($mode));
    }

    private function company(AssistantTurn $turn, TurnInputs $inputs): string
    {
        $company = Company::query()->findOrFail($turn->companyId);

        return "Firma: {$company->name}\n\n".PersonaBrief::of($this->personas->of($turn->companyId))."\n\nScénář:\n"
            .$this->script->for($turn->companyId, $inputs->personId, $inputs->last()->source, $turn->startedAt);
    }

    private static function constitution(): string
    {
        return (string) file_get_contents(__DIR__.'/constitution.md');
    }
}
