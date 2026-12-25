<?php

namespace App\Domain\Proposals\Types\Approval;

use App\Domain\Proposals\Types\CommandCall;

/**
 * Obsah karty schválení ({@see ApprovalType}): co řemeslník uvidí a jaký odložený příkaz se po souhlasu provede. Jedno
 * místo tvaru pro kartu z tahu (`ToolRun::approval()`) i pro kartu, kterou nahradí úprava položek z karty (#1490);
 * čte ho {@see ApprovalType}.
 */
final class ApprovalPayload
{
    /** @return array{text: string, command: array{type: string, input: array<string, mixed>, asked_despite_agreement?: true}} */
    public static function of(string $text, CommandCall $command): array
    {
        $asked = $command->askedDespiteAgreement ? [CommandCall::ASKED_DESPITE_AGREEMENT => true] : [];

        return ['text' => $text, 'command' => ['type' => $command->name, 'input' => $command->input, ...$asked]];
    }
}
