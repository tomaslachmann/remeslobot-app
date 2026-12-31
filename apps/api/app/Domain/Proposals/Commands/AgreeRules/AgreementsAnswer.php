<?php

namespace App\Domain\Proposals\Commands\AgreeRules;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\ProposesAgreements;
use App\Domain\Rules\Preview\CrossingDecision;

/** Co řemeslník na kartě dohod vybral a jak rozhodl střety ({@see ProposesAgreements}). */
final readonly class AgreementsAnswer
{
    private const string CODE = 'invalid_answer';

    /**
     * @param  list<int>|null  $chosen
     * @param  list<CrossingDecision>  $decisions
     */
    private function __construct(public ?array $chosen, public array $decisions, public ?string $basis) {}

    /**
     * @param  array<string, mixed>  $answer
     *
     * @throws Rejection `invalid_answer`
     */
    public static function of(array $answer): self
    {
        return new self(
            array_key_exists(ProposesAgreements::PARTS, $answer) ? self::chosen($answer[ProposesAgreements::PARTS]) : null,
            array_key_exists(ProposesAgreements::CROSSINGS, $answer) ? self::decisions($answer[ProposesAgreements::CROSSINGS]) : [],
            array_key_exists(ProposesAgreements::BASIS, $answer) ? PayloadFields::text($answer, ProposesAgreements::BASIS, self::CODE) : null,
        );
    }

    /**
     * Která pole odpovědi patří dohodám, tak, jak přišla, ať podpis zařízení sedí na uloženou odpověď.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    public static function fields(array $answer): array
    {
        return array_intersect_key($answer, [ProposesAgreements::PARTS => true, ProposesAgreements::CROSSINGS => true, ProposesAgreements::BASIS => true]);
    }

    /**
     * @return non-empty-list<int>
     *
     * @throws Rejection
     */
    private static function chosen(mixed $given): array
    {
        $chosen = array_values(array_filter(is_array($given) ? $given : [], is_int(...)));

        return $chosen !== [] && $chosen === $given && array_unique($chosen) === $chosen ? $chosen : throw self::refused();
    }

    /**
     * @return list<CrossingDecision>
     *
     * @throws Rejection
     */
    private static function decisions(mixed $given): array
    {
        $decisions = [];
        foreach (is_array($given) && array_is_list($given) ? $given : throw self::refused() as $crossing) {
            if (! is_array($crossing)) {
                throw self::refused();
            }
            /** @var array<string, mixed> $crossing */
            PayloadFields::only($crossing, [ProposesAgreements::BETWEEN, ProposesAgreements::DECISION], [], self::CODE);
            $between = PayloadFields::texts($crossing, ProposesAgreements::BETWEEN, self::CODE);
            $decision = new CrossingDecision(
                count($between) === 2 ? [$between[0], $between[1]] : throw self::refused(),
                PayloadFields::oneOf($crossing, ProposesAgreements::DECISION, [ProposesAgreements::ACT, ProposesAgreements::ASK], self::CODE) === ProposesAgreements::ACT,
            );
            if (array_any($decisions, fn (CrossingDecision $other): bool => $other->isAbout($decision->between))) {
                throw self::refused();
            }
            $decisions[] = $decision;
        }

        return $decisions;
    }

    private static function refused(): Rejection
    {
        return new Rejection(self::CODE, 'Takovou odpověď návrh nenabízí.');
    }
}
