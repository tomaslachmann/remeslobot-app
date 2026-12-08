<?php

namespace App\Domain\Proposals\Types\Question\Contents\InitiatedLimit;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\SendOverInitiatedLimit\SendOverInitiatedLimitCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\AnsweredBySentence;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Support\Time\LocalDate;
use InvalidArgumentException;

/**
 * Otázka po stropu (#665). Nová otázka odkazuje na konkrétní staženou zprávu a pokus a nese její
 * text (`withdrawal.text`, #685), aby řemeslník věděl, s čím souhlasí; karta založená před #685
 * ho nemá. `withdrawal.channel` je kanál stažené zprávy (#547), karta založená před ním ho nemá. Starší oznámení bez odkazu zůstává jen k přečtení a nemůže nic odeslat.
 * Řemeslník smí odpovědět i větou v rozhovoru a Bára ji zapíše jako ťuknutí ({@see AnsweredBySentence}, #1809).
 */
final readonly class InitiatedLimitContent extends QuestionContentModule implements AnsweredBySentence
{
    public const string NAME = 'initiated_limit';

    private const string SEND = 'send_anyway';

    private const string SKIP = 'do_not_send';

    public function name(): string
    {
        return self::NAME;
    }

    protected function shape(): array
    {
        return PayloadSchema::object([
            'kind' => PayloadSchema::names($this->name()),
            'local_date' => PayloadSchema::DATE,
            'limit' => PayloadSchema::COUNT,
        ], [
            'withdrawal' => self::withdrawalShape(),
        ]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::count($payload, 'limit', $code);
        if (array_key_exists('withdrawal', $payload)) {
            $withdrawal = PayloadFields::object($payload, 'withdrawal', $code);
            PayloadSchema::only($withdrawal, self::withdrawalShape(), $code);
            PayloadFields::id($withdrawal, 'message_id', $code);
            if (PayloadFields::count($withdrawal, 'attempt', $code) < 1) {
                throw new Rejection($code, 'Pokus o odeslání musí být kladný.');
            }
            if (array_key_exists('text', $withdrawal)) {
                PayloadFields::text($withdrawal, 'text', $code);
            }
            if (array_key_exists('channel', $withdrawal)) {
                PayloadFields::text($withdrawal, 'channel', $code);
            }
        }

        try {
            LocalDate::fromString(PayloadFields::text($payload, 'local_date', $code));
        } catch (InvalidArgumentException $e) {
            throw new Rejection($code, $e->getMessage());
        }
    }

    public function options(array $payload): array
    {
        return isset($payload['withdrawal']) ? [self::SEND, self::SKIP] : [];
    }

    public function command(array $payload, array $answer): ?CommandCall
    {
        $withdrawal = $payload['withdrawal'] ?? null;
        if (($answer['option'] ?? null) !== self::SEND || ! is_array($withdrawal)) {
            return null;
        }

        return new CommandCall(SendOverInitiatedLimitCommand::NAME, [
            'message_id' => $withdrawal['message_id'],
            'attempt' => $withdrawal['attempt'],
        ]);
    }

    /** @return array{type: string, properties: array<string, mixed>, required: list<string>, additionalProperties: false} */
    private static function withdrawalShape(): array
    {
        return PayloadSchema::object([
            'message_id' => PayloadSchema::ID,
            'attempt' => ['type' => 'integer', 'minimum' => 1],
        ], [
            'text' => PayloadSchema::TEXT,
            'channel' => PayloadSchema::TEXT,
        ]);
    }
}
