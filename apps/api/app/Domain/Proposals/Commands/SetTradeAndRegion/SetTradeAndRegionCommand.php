<?php

namespace App\Domain\Proposals\Commands\SetTradeAndRegion;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\SetTradeAndRegion;
use App\Domain\Company\Company;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Proposals\Commands\AdoptRuleTemplates\RuleTemplatesOffer;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Zapsat obor a region?“ (#307, UC-5): obor a region firmy, jak je řemeslník řekl Báře, zapíše až jeho souhlas
 * ({@see SetTradeAndRegion}). Návrh zakládá nástroj `propose_trade_and_region`. Vstup nese celé výsledné znění obou údajů
 * a verzi firmy, kterou Bára viděla; novější zápis jinde proto zastaralou kartu nepřepíše, skončí konfliktem. Text
 * údajů je volný (kód mu nerozumí, ADR 0041), kód hlídá jen tvar a délku. Podpis zařízení příkaz nechce (zakladatel
 * 25. 11. 2026: žádná operace seznámení nechce podpis). Věta souhlasu pobídne Báru k výchozím dohodám oboru (#305).
 */
final readonly class SetTradeAndRegionCommand implements ComposesText, LabelsKind, ReportsOutcome
{
    public const string NAME = 'set_trade_and_region';

    private const array FIELDS = ['expected_version', 'trade', 'region'];

    /** Jak se údaj jmenuje na kartě. */
    private const array LABELS = ['trade' => 'obor', 'region' => 'region'];

    public function __construct(private Actions $actions, private RuleTemplatesOffer $offer) {}

    /** @return array<string, mixed> */
    public static function input(int $version, ?string $trade, ?string $region): array
    {
        return ['expected_version' => $version, 'trade' => TradesmanProfile::clean($trade), 'region' => TradesmanProfile::clean($region)];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'obor a region firmy';
    }

    /** „Zapsat obor a region? Obor: nic → podlahy; region: Praha → Praha a okolí.“ Co se nemění, na kartě není. */
    public function text(array $input): ?string
    {
        try {
            $changes = self::changes(Company::current(), $input);
        } catch (Rejection) {
            return null;
        }

        return 'Zapsat obor a region? '.implode('; ', $changes).'.';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        // Karta bez účinku by řemeslníka jen zdržela.
        if (self::changes(Company::current(), $input) === []) {
            throw new Rejection('unchanged', 'Obor a region jsou u firmy zapsané přesně takhle, není co měnit.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        try {
            [$trade, $region] = self::values($command->input);
            $version = PayloadFields::count($command->input, 'expected_version', 'invalid_payload');
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }

        return $this->actions->run($actor, new SetTradeAndRegion($trade, $region, $version), $command->idempotencyKey);
    }

    /** Zapsaný obor firmy s nepřijatými výchozími dohodami pobídne Báru, ať je nabídne ({@see RuleTemplatesOffer}, #305). */
    public function outcomeNote(Result $result): ?string
    {
        return $result->ok() ? $this->offer->note() : null;
    }

    /**
     * Měněné údaje jako řádky karty, staré → nové.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     *
     * @throws Rejection
     */
    private static function changes(Company $company, array $input): array
    {
        $new = self::values($input);
        $old = [TradesmanProfile::clean($company->trade), TradesmanProfile::clean($company->region)];
        $lines = [];
        foreach (array_keys(self::LABELS) as $index => $field) {
            if ($new[$index] !== $old[$index]) {
                $lines[] = ucfirst(self::LABELS[$field]).': '.($old[$index] ?? 'nic').' → '.($new[$index] ?? 'nic');
            }
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: string|null, 1: string|null}
     *
     * @throws Rejection vstup nemá platný tvar
     */
    private static function values(array $input): array
    {
        PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');
        $values = [];
        foreach (['trade', 'region'] as $field) {
            $value = $input[$field] ?? null;
            if ($value !== null && ! is_string($value)) {
                throw new Rejection('invalid_payload', "Pole {$field} musí být text, nebo null.");
            }
            $clean = TradesmanProfile::clean($value);
            if (mb_strlen($clean ?? '') > TradesmanProfile::MAX_LENGTH) {
                throw new Rejection('profile_value_too_long', 'Obor i region můžou mít nejvýš '.TradesmanProfile::MAX_LENGTH.' znaků.');
            }
            $values[] = $clean;
        }

        return $values;
    }
}
