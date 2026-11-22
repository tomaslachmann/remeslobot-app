<?php

namespace App\Domain\Proposals\Types\Question\Contents\CollisionResolution;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\StepwiseCommand;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use LogicException;

/**
 * Návrh řešení srážky dvou zákazníků od Hlídače (#352, rozhodnutí orchestrátora 22. 11. 2026, D1 a volba A):
 * `{"kind": "collision_resolution", "text": …, "appointment_id": …, "other_appointment_id": …, "command": {"type": …,
 * "input": {…}}}`. `appointment_id` sporný čas dostane, `other_appointment_id` o něj přijde; `text` je věta karty
 * složená z kroků a důvod od modelu. `command` je přesně schválené řešení: jeden odložený příkaz termínu, nebo
 * řetěz dvou ({@see StepwiseCommand}).
 *
 * `accept` provede `command`, `decline` nic. Vlastní slova řemeslníka („dej to Dvořákovi“) nic neprovedou: otázka
 * z myšlení ho probudí (#1178) a myšlení navrhne upravené řešení. Kód hlídá jen, že kroky jdou na termíny karty,
 * takže návrh nezmění termín jiného zákazníka mimo schválení.
 */
final readonly class CollisionResolutionContent extends QuestionContentModule
{
    public const string NAME = 'collision_resolution';

    private const string ACCEPT = 'accept';

    private const string DECLINE = 'decline';

    public function __construct(private DeferredCommands $commands) {}

    public function name(): string
    {
        return self::NAME;
    }

    protected function shape(): array
    {
        return PayloadSchema::object([
            'kind' => PayloadSchema::names(self::NAME),
            'text' => PayloadSchema::TEXT,
            'appointment_id' => PayloadSchema::ID,
            'other_appointment_id' => PayloadSchema::ID,
            'command' => self::call(['anyOf' => [self::stepInput(), PayloadSchema::object(['steps' => PayloadSchema::listOf(self::call(self::stepInput()))])]]),
        ]);
    }

    /**
     * Odložený příkaz `{type, input}` se vstupem `$input`.
     *
     * @param  array<string, mixed>  $input
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function call(array $input): array
    {
        return PayloadSchema::object(['type' => PayloadSchema::TEXT, 'input' => $input]);
    }

    /**
     * Vstup jednoho kroku: příkaz termínu karty (potvrzení, uvolnění, prohraná srážka s vítězem, jiný čas s částmi).
     * Jestli vstup sedí ke svému příkazu, ověří modul příkazu.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function stepInput(): array
    {
        $part = PayloadSchema::object(['starts_at' => PayloadSchema::DATE_TIME, 'ends_at' => PayloadSchema::DATE_TIME]);

        return PayloadSchema::object(
            ['appointment_id' => PayloadSchema::ID, 'version' => PayloadSchema::COUNT],
            ['winner_appointment_id' => PayloadSchema::ID, 'parts' => PayloadSchema::listOf($part)],
        );
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::text($payload, 'text', $code);
        $ids = [PayloadFields::id($payload, 'appointment_id', $code), PayloadFields::id($payload, 'other_appointment_id', $code)];
        $call = self::commandOf($payload, $code);
        $command = $this->commands->find($call->name) ?? throw new Rejection($code, "Odložený příkaz {$call->name} neexistuje.");
        // Příkazy termínu patří k termínu karty, ne k místnosti, kde karta čeká.
        $command->validate($call->input, new SubjectRef(AppointmentSubject::NAME, (string) $ids[0]));

        $steps = $command instanceof StepwiseCommand ? $command->steps($call->input) : [$call];
        foreach ($steps as $step) {
            if (! in_array($step->input['appointment_id'] ?? null, $ids, true)) {
                throw new Rejection($code, 'Řešení srážky mění jen termíny, o kterých karta je.');
            }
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
     * z výsledku nástroje podržení (`ToolOutcome::$pendingQuestion`) a druhou kartu k termínu nepoloží (#1181).
     */
    public function raisedOutsideTurn(): bool
    {
        return true;
    }

    /** Návrh řešení srážky nahrazuje předání tahu: řemeslník dostane jedinou kartu (rozhodnutí k PR #401). */
    public function replacesHandoff(): bool
    {
        return true;
    }

    /** Bára se ptá a čeká: odpověď tlačítkem i vlastními slovy je odpověď na tuhle větu. */
    public function spokenQuestion(array $payload): ?string
    {
        $text = $payload['text'] ?? null;

        return is_string($text) ? $text : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws Rejection
     */
    private static function commandOf(array $payload, string $code): CommandCall
    {
        $command = PayloadFields::object($payload, 'command', $code);
        PayloadSchema::only($command, self::call([]), $code);

        return new CommandCall(PayloadFields::text($command, 'type', $code), PayloadFields::object($command, 'input', $code));
    }
}
