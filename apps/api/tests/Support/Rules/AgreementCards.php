<?php

namespace Tests\Support\Rules;

use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\ShowsAgreements;
use App\Domain\Rules\Preview\CrossingDecision;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/** Karta dohod (#2538) tak, jak ji telefon skládá: náhled po každé odpovědi a souhlas s otiskem toho, co ukázala. */
final class AgreementCards
{
    /**
     * @param  list<int>|null  $chosen
     * @param  list<CrossingDecision>  $decisions
     * @return array<string, mixed>
     */
    public static function view(Company $company, string $card, ?array $chosen = null, array $decisions = []): array
    {
        return CompanyContext::run($company->id, function () use ($card, $chosen, $decisions): array {
            $type = app(ProposalTypes::class)->get('approval');
            $view = $type instanceof ShowsAgreements ? $type->agreements(Proposal::query()->findOrFail($card), $chosen, $decisions) : null;

            return $view ?? throw new LogicException('Kartu dohod teď složit nejde.');
        });
    }

    /**
     * Souhlas, ve kterém řemeslník u střetů s dohodou `$with` (ID verze, nebo pořadí na kartě) řekne `$choice` a u ostatních `$others`.
     *
     * @param  list<int>|null  $chosen
     * @return array<string, mixed>
     */
    public static function approval(Company $company, string $card, ?string $with = null, string $choice = 'act', ?array $chosen = null, string $others = 'ask'): array
    {
        $decisions = [];
        while (true) {
            $view = self::view($company, $card, $chosen, $decisions);
            $open = array_find($view['crossings'], fn (array $crossing): bool => $crossing['decision'] === null);
            if ($open === null) {
                break;
            }
            $decisions[] = new CrossingDecision($open['between'], (in_array($with, $open['between'], true) ? $choice : $others) === 'act');
        }

        return [
            'decision' => 'approve',
            ...($chosen === null ? [] : ['parts' => $chosen]),
            ...($view['crossings'] === [] ? [] : ['crossings' => array_map(fn (array $crossing): array => ['between' => $crossing['between'], 'decision' => $crossing['decision']], $view['crossings'])]),
            'basis' => $view['basis'],
        ];
    }

    /**
     * Volby karty bez otisku.
     *
     * @param  array<string, mixed>  $shown
     * @return list<array<string, mixed>>
     */
    public static function options(array $shown): array
    {
        return array_map(fn (array $option): array => array_diff_key($option, ['basis' => true]), $shown['answer_options']);
    }
}
