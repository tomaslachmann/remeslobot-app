<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;
use App\Domain\Steps\Steps;

/**
 * Znění karty pro model, jak ho Bára napsala (#1158, review #1177 S1-2): jediné místo pro výtah výsledku karty
 * i čekající karty ve složce. Druh, jehož odpověď je řeč ({@see SpokenAnswerType}), dá jen své znění; obsah bez
 * znění (poznámka ze slov zákazníka, `customer_note`) nedá nic, ať slova zákazníka bez obalu a zdroje
 * nevypadají jako Bářina otázka (ADR 0041, ADR 0044). Ostatní druhy (oznámení) dají text karty, který
 * napsala Bára. Druh, který registr už nezná, nedá nic. Kód text nečte, jen vybírá pole.
 *
 * Odpověď řemeslníka ({@see self::answer()}) je jedno místo pro výtah v historii rozhovoru i pro vyřízené karty
 * ve složce (#1178); kdo ji smí slyšet jako čí slova, rozhoduje volající.
 */
final readonly class ProposalWording
{
    public function __construct(private ProposalTypes $types, private Steps $steps) {}

    /**
     * Co řemeslník volbou na kartě rozhodl a co se tím stalo, jako fakt pro Báru ({@see ExplainsChoice}, #1522): jedno
     * místo pro složku i pro výsledek karty v rozhovoru. Co se stalo, říká výsledek příkazu odpovědi z deníku. `null`
     * u karty, která volbu nevykládá, a u jeho vlastních slov. Čte ve firmě karty z kontextu volajícího.
     */
    public function choice(Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type);

        $answer = $proposal->answer ?? [];
        // Výsledek příkazu se dohledá jen u volby, kterou karta vykládá: ostatní karty v historii deník nečtou.
        if (! $type instanceof ExplainsChoice || $type->choiceMeaning($proposal->payload, $answer, null) === null) {
            return null;
        }

        return $type->choiceMeaning($proposal->payload, $answer, $this->steps->commandData($proposal->company_id, $proposal->id));
    }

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

    /**
     * Znění karty jen tehdy, když ho složil kód z dat ({@see WordedFromData}); jinak `null`. Opora částky v kontrole
     * odpovědi (#1717, review #2125 S1): co Bára napsala do karty sama, oporou není.
     */
    public function fromData(Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof WordedFromData && $type->isWordedFromData($proposal) ? $this->of($proposal) : null;
    }

    /**
     * Fakta, ze kterých kód znění karty složil (položky, množství, ceny za jednotku, základ, DPH, celkem; #1717 B1'),
     * ve tvaru k vyslovení; karta, jejíž znění z dat není nebo fakta nemá, nic. Platí stejně jako znění: model i kontrola
     * odpovědi je dostanou u karty tam, kde dostanou její znění.
     *
     * @return array<string, mixed>
     */
    public function facts(Proposal $proposal): array
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof WordedFromData ? $type->factsFromData($proposal) ?? [] : [];
    }

    /**
     * Co odpověď řekla, slovy modulu druhu ({@see SpokenAnswerType::spokenAnswer()}); druh, jehož odpověď řeč
     * není, nic. Kdo kartu vyřídil, neřeší: výtah v rozhovoru vynechá odpověď kolegy (#777), složka firmy ne.
     */
    public function answer(Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof SpokenAnswerType ? $type->spokenAnswer($proposal) : null;
    }
}
