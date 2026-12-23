<?php

namespace App\Domain\Proposals\Types\Question\Contents\CollisionResolution;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\ProposeAppointmentTime\ProposeAppointmentTimeCommand;
use App\Domain\Proposals\Commands\StepwiseCommand;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\AnsweredBySentence;
use App\Domain\Proposals\Types\Question\AskedDespiteAgreement;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use LogicException;

/**
 * Návrh řešení srážky dvou zákazníků od Hlídače (#352, rozhodnutí orchestrátora 22. 11. 2026, D1 a volba A):
 * `{"kind": "collision_resolution", "text": …, "reason": …, "appointment_id": …, "version": …, "other_appointment_id": …,
 * "other_version": …, "command": {"type": …, "input": {…}}}`. `appointment_id` sporný čas dostane, `other_appointment_id`
 * o něj přijde, oba ve verzi, nad kterou karta vznikla. `text` je věta karty, kterou složil kód z kroků (co se po
 * souhlasu provede), `reason` důvod od modelu, který kód neověřuje (ADR 0041). `command` je přesně schválené řešení:
 * jeden odložený příkaz termínu, nebo řetěz dvou ({@see StepwiseCommand}).
 *
 * `accept` provede `command`, `decline` nic. Vlastní slova řemeslníka („dej to Dvořákovi“) nic neprovedou: otázka
 * z myšlení ho probudí (#1178) a myšlení navrhne upravené řešení. Kód hlídá, že každý krok je jeden z příkazů, které
 * strany srážky vyrábějí ({@see self::STEP_COMMANDS}), jde na termín karty v její verzi a vítěz prohrané srážky je
 * druhý termín karty, takže návrh nezmění termín jiného zákazníka mimo schválení. Karta přestane platit, když se
 * kterýkoli z obou termínů změní (stáhne ji `StaleQuestions` podle `appointment_id`/`version`
 * a `other_appointment_id`/`other_version`). Řemeslník smí odpovědět i větou v rozhovoru a Bára ji zapíše jako ťuknutí
 * ({@see AnsweredBySentence}, #1809). Ptá se i s povolením oblasti termínů ({@see AskedDespiteAgreement}).
 */
final readonly class CollisionResolutionContent extends QuestionContentModule implements AnsweredBySentence, AskedDespiteAgreement
{
    public const string NAME = 'collision_resolution';

    /** Souhlas s řešením; čte ho i {@see PendingResolutions::resolving()}. */
    public const string ACCEPT = 'accept';

    private const string DECLINE = 'decline';

    /** Příkazy, které strany srážky vyrábějí: potvrzení podržení, ztráta srážky, stažení nabídky, jiný čas. */
    public const array STEP_COMMANDS = ['confirm_appointment', 'release_lost_collision', 'release_appointment', ProposeAppointmentTimeCommand::NAME];

    /** Řetěz dvou kroků příkazu. */
    private const string CHAIN = ChainCommand::NAME;

    public function __construct(private DeferredCommands $commands, private PendingResolutions $pending, private Parties $parties) {}

    public function name(): string
    {
        return self::NAME;
    }

    protected function shape(): array
    {
        return PayloadSchema::object([
            'kind' => PayloadSchema::names(self::NAME),
            'text' => PayloadSchema::TEXT,
            'reason' => PayloadSchema::TEXT,
            'appointment_id' => PayloadSchema::ID,
            'version' => PayloadSchema::COUNT,
            'other_appointment_id' => PayloadSchema::ID,
            'other_version' => PayloadSchema::COUNT,
            'command' => self::call(
                [self::CHAIN, ...self::STEP_COMMANDS],
                ['anyOf' => [$this->stepInput(), PayloadSchema::object(['steps' => PayloadSchema::listOf(self::call(self::STEP_COMMANDS, $this->stepInput()))])]],
            ),
        ]);
    }

    /**
     * Odložený příkaz `{type, input}` jednoho z příkazů `$types` se vstupem `$input`.
     *
     * @param  list<string>  $types
     * @param  array<string, mixed>  $input
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function call(array $types, array $input): array
    {
        return PayloadSchema::object(['type' => PayloadSchema::names(...$types), 'input' => $input]);
    }

    /**
     * Vstup jednoho kroku: příkaz termínu karty (potvrzení, uvolnění, prohraná srážka s vítězem, jiný čas s částmi
     * a aktérem, který ho vybral).
     * Jestli vstup sedí ke svému příkazu, ověří modul příkazu; `chosen_by` je jméno aktéra termínu ({@see Parties}).
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private function stepInput(): array
    {
        $part = PayloadSchema::object(['starts_at' => PayloadSchema::DATE_TIME, 'ends_at' => PayloadSchema::DATE_TIME]);

        return PayloadSchema::object(
            ['appointment_id' => PayloadSchema::ID, 'version' => PayloadSchema::COUNT],
            ['winner_appointment_id' => PayloadSchema::ID, 'parts' => PayloadSchema::listOf($part), 'chosen_by' => PayloadSchema::names(...$this->parties->names())],
        );
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::text($payload, 'text', $code);
        PayloadFields::text($payload, 'reason', $code);
        $versions = [
            (string) PayloadFields::id($payload, 'appointment_id', $code) => PayloadFields::count($payload, 'version', $code),
            (string) PayloadFields::id($payload, 'other_appointment_id', $code) => PayloadFields::count($payload, 'other_version', $code),
        ];
        if (count($versions) !== 2) {
            throw new Rejection($code, 'Srážka je mezi dvěma různými termíny.');
        }
        $call = self::commandOf($payload, $code);
        $command = in_array($call->name, [self::CHAIN, ...self::STEP_COMMANDS], true) ? $this->commands->find($call->name) : null;
        if ($command === null) {
            throw new Rejection($code, "Příkaz {$call->name} řešením srážky není.");
        }
        // Příkazy termínu patří k termínu karty, ne k místnosti, kde karta čeká.
        $command->validate($call->input, new SubjectRef(AppointmentSubject::NAME, (string) array_key_first($versions)));

        foreach ($command instanceof StepwiseCommand ? $command->steps($call->input) : [$call] as $step) {
            self::checkStep($step, $versions, $code);
        }
        // K jedné srážce jedna karta i při souběhu dvou myslících tahů (review #1322 kolo 2, L2).
        $this->pending->requireNoneLocked(...array_keys($versions));
    }

    /**
     * Krok jde na termín karty v její verzi; vítěz prohrané srážky je druhý termín karty.
     *
     * @param  array<string, int>  $versions  verze termínů karty podle ID
     *
     * @throws Rejection
     */
    private static function checkStep(CommandCall $step, array $versions, string $code): void
    {
        $id = $step->input['appointment_id'] ?? null;
        $valid = in_array($step->name, self::STEP_COMMANDS, true) && is_string($id) && array_key_exists($id, $versions)
            && ($step->input['version'] ?? null) === $versions[$id];
        if (array_key_exists('winner_appointment_id', $step->input)) {
            $winner = $step->input['winner_appointment_id'];
            $valid = $valid && is_string($winner) && $winner !== $id && array_key_exists($winner, $versions);
        }
        if (! $valid) {
            throw new Rejection($code, 'Řešení srážky mění jen termíny, o kterých karta je, v jejich verzi.');
        }
    }

    public function options(array $payload): array
    {
        return [self::ACCEPT, self::DECLINE];
    }

    public function command(array $payload, array $answer): ?CommandCall
    {
        if (($answer['option'] ?? null) !== self::ACCEPT) {
            return null;
        }
        try {
            return self::commandOf($payload, 'invalid_payload');
        } catch (Rejection $rejection) {
            throw new LogicException("Řešení srážky neprošlo ověřením při vzniku karty: {$rejection->getMessage()}", previous: $rejection);
        }
    }

    /** Oba termíny srážky: karta se k nim váže a po změně kteréhokoli přestane platit. */
    public function appointmentIds(array $payload): array
    {
        return [(string) PayloadFields::id($payload, 'appointment_id', 'invalid_payload'), (string) PayloadFields::id($payload, 'other_appointment_id', 'invalid_payload')];
    }

    /** Karta rozhoduje o termínu: k témuž tématu druhá karta nevznikne (#1181). */
    public function decisionTopic(array $payload): string
    {
        return DecisionTopic::WORK_DATE;
    }

    /**
     * Kartu zakládá myšlení probuzené událostí srážky, mimo tah zákazníka, který termín podržel: tah se o ní dozví
     * z výsledku nástroje podržení (`ToolOutcome::$pendingQuestion`) a druhou kartu k termínu nepoloží (#1181). Odkaz
     * na kartu, která už čeká (`ALREADY_PROPOSED`), `pendingQuestion` nenese, takže se k tématu nepočítá (review #1343, L2).
     */
    public function raisedOutsideTurn(): bool
    {
        return true;
    }

    /** Bára se ptá a čeká: odpověď tlačítkem i vlastními slovy je odpověď na větu karty i s důvodem. */
    public function spokenQuestion(array $payload): ?string
    {
        $text = $payload['text'] ?? null;
        $reason = $payload['reason'] ?? null;

        return is_string($text) ? trim($text.' '.(is_string($reason) ? $reason : '')) : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws Rejection
     */
    private static function commandOf(array $payload, string $code): CommandCall
    {
        $command = PayloadFields::object($payload, 'command', $code);
        PayloadSchema::only($command, self::call([], []), $code);

        return new CommandCall(PayloadFields::text($command, 'type', $code), PayloadFields::object($command, 'input', $code));
    }
}
