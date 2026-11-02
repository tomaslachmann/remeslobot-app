<?php

namespace App\Domain\Proposals\Types\Handoff;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\PayloadFields;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\Settlement;
use App\Support\Registry\Named;

/**
 * Předání z tahu: co tah parťáka sám nezvládl, dostane řemeslník (rozhodnutí zakladatele
 * 2. 11. 2026: „co přesně se má stát, co kdo chtěl“). Obsah jsou jen odkazy a kód, žádná věta
 * z kódu; text pro řemeslníka z nich složí aplikace:
 *
 * - `reason`: kód důvodu zálohy (modul tahu, třeba `retries_exhausted`);
 * - `after_input_id`, `last_input_id`: rozsah vstupů subjektu, na které tah odpovídal (kdo co chtěl);
 * - `pending_tools`: volání nástrojů s rozhodnutím brány a bez výsledku (co se mělo stát);
 * - `customer_notified`: dostal zákazník šablonu předání.
 *
 * Tah je v `proposals.turn_id`. Řemeslník odpoví vlastními slovy (`{"text": …}`), odpověď
 * dostane parťák v dalším tahu; bez odpovědi se jednou připomene.
 */
final readonly class HandoffType implements ProposalType
{
    public const string NAME = 'handoff';

    private const string INVALID = 'invalid_payload';

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $payload, SubjectRef $subject): void
    {
        PayloadFields::only($payload, ['reason', 'after_input_id', 'last_input_id', 'pending_tools', 'customer_notified'], [], self::INVALID);
        $reason = PayloadFields::text($payload, 'reason', self::INVALID);
        PayloadFields::id($payload, 'after_input_id', self::INVALID, nullable: true);
        PayloadFields::id($payload, 'last_input_id', self::INVALID);
        PayloadFields::flag($payload, 'customer_notified', self::INVALID);
        $tools = $payload['pending_tools'];

        if (preg_match('/'.Named::PATTERN.'/', $reason) !== 1 || ! is_array($tools) || ! array_is_list($tools)) {
            throw new Rejection(self::INVALID, 'Kód důvodu je jméno modulu a čekající nástroje seznam.');
        }
        foreach ($tools as $tool) {
            /** @var array<string, mixed> $tool */
            $tool = is_array($tool) ? $tool : [];
            PayloadFields::only($tool, ['reply_seq', 'tool_index', 'tool_name'], [], self::INVALID);
            PayloadFields::count($tool, 'reply_seq', self::INVALID);
            PayloadFields::count($tool, 'tool_index', self::INVALID);
            PayloadFields::text($tool, 'tool_name', self::INVALID);
        }
    }

    public function signable(): bool
    {
        return false;
    }

    public function requiresSignature(array $payload): bool
    {
        return false;
    }

    public function followUp(): string
    {
        return 'remind_once';
    }

    public function answer(Proposal $proposal, array $answer): Answer
    {
        PayloadFields::only($answer, ['text'], [], 'invalid_answer');

        return new Answer(['text' => PayloadFields::text($answer, 'text', 'invalid_answer')]);
    }

    public function settle(Proposal $proposal): Settlement
    {
        return new Settlement(SettlementOutcome::Answered);
    }
}
