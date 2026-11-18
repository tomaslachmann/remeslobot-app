<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;

/**
 * Znění karty pro model, jak ho Bára napsala (#1158, review #1177 S1-2): jediné místo pro výtah výsledku karty
 * i čekající karty ve složce. Druh, jehož odpověď je řeč ({@see SpokenAnswerType}), dá jen své znění; obsah bez
 * znění (poznámka ze slov zákazníka, `customer_note`) nedá nic, ať slova zákazníka bez obalu a zdroje
 * nevypadají jako Bářina otázka (ADR 0041, ADR 0044). Ostatní druhy (oznámení) dají text karty, který
 * napsala Bára. Druh, který registr už nezná, nedá nic. Kód text nečte, jen vybírá pole.
 */
final readonly class ProposalWording
{
    public function __construct(private ProposalTypes $types) {}

    public function of(Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type);
        if ($type === null) {
            return null;
        }
        if ($type instanceof SpokenAnswerType) {
            return $type->spokenQuestion($proposal);
        }
        $text = $proposal->payload['text'] ?? null;

        return is_string($text) ? $text : null;
    }
}
