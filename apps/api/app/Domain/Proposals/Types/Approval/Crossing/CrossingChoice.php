<?php

namespace App\Domain\Proposals\Types\Approval\Crossing;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\SettlesCrossing;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rules\RuleInEffect;
use App\Support\Tenancy\CompanyContext;

/**
 * Volba „Jednej sama“ / „Ptej se dál“ u schválení ({@see ApprovalType}) dohody, která se kříží s jinou (#2470). Nabízí
 * a přijímá ji jen příkaz, který umí {@see SettlesCrossing}; střet se počítá pokaždé znovu podle dnešních dohod.
 */
final readonly class CrossingChoice
{
    /** Druhá část karty za větou nové dohody (schválil zakladatel 29. 12. 2026). */
    private const string BECAUSE = 'Tohle se kříží s naší dohodou „%s“ Mám v tom jednat %s, nebo se ptát dál?';

    /** Dohody se od zobrazení karty změnily (schválil zakladatel 30. 12. 2026: „S výzvou (Recommended)“). */
    private const string CHANGED = 'Naše dohody se mezitím změnily, tak jsem tuhle %s. Podívej se na ni prosím znovu.';

    public function __construct(private AssistantPersonas $personas) {}

    /** @param  array{DeferredCommand, CommandCall}|null  $stored */
    public function of(?array $stored): ?RuleInEffect
    {
        return $stored !== null && $stored[0] instanceof SettlesCrossing ? $stored[0]->crossing($stored[1]->input) : null;
    }

    public function because(RuleInEffect $crossing): string
    {
        return sprintf(self::BECAUSE, $crossing->sentence, $this->pick('sama', 'sám'));
    }

    /**
     * Pole, kterými se souhlas rozšíří. „Ptej se dál“ je první: starší aplikace, která volbu nezná, bere první souhlas jako
     * „Schválit“, a co řemeslník nečetl, tím neřekl. Hlavní tlačítko si dnešní aplikace vybere podle hodnoty volby.
     *
     * @return list<array<string, string>>
     */
    public function choices(RuleInEffect $crossing): array
    {
        return array_map(
            fn (string $choice): array => [SettlesCrossing::ANSWER => $choice, SettlesCrossing::WITH => (string) $crossing->versionId],
            [SettlesCrossing::ASK, SettlesCrossing::ACT],
        );
    }

    /**
     * Pole volby z odpovědi tak, jak přišla, ať podpis zařízení sedí na uloženou odpověď. Souhlas s dohodou, která se teď
     * kříží, musí odpovídat na tenhle střet; když střet mezitím zmizel, volba nevadí a nic nedělá.
     *
     * @param  array<string, mixed>  $answer
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     * @return array<string, string>
     *
     * @throws Rejection `invalid_answer`, `rule_crossing_changed`
     */
    public function answer(array $answer, bool $approved, ?array $stored): array
    {
        $given = array_intersect_key($answer, [SettlesCrossing::ANSWER => true, SettlesCrossing::WITH => true]);
        if ($given !== []) {
            if (! $approved || $stored === null || ! $stored[0] instanceof SettlesCrossing) {
                throw new Rejection('invalid_answer', 'Takovou odpověď návrh nenabízí.');
            }
            $given = [
                SettlesCrossing::ANSWER => PayloadFields::oneOf($given, SettlesCrossing::ANSWER, [SettlesCrossing::ACT, SettlesCrossing::ASK], 'invalid_answer'),
                SettlesCrossing::WITH => (string) PayloadFields::id($given, SettlesCrossing::WITH, 'invalid_answer'),
            ];
        }
        $crossing = $approved ? $this->of($stored) : null;
        if ($crossing !== null && ($given[SettlesCrossing::WITH] ?? null) !== $crossing->versionId) {
            throw $this->changed('neuložila', 'neuložil');
        }

        return $given;
    }

    /** Karta nic neprovedla, protože se dohody od jejího zobrazení změnily; tvary slovesa říkají, co neudělala. */
    public function changed(string $feminine, string $masculine): Rejection
    {
        return new Rejection('rule_crossing_changed', sprintf(self::CHANGED, $this->pick($feminine, $masculine)));
    }

    private function pick(string $feminine, string $masculine): string
    {
        return $this->personas->of(CompanyContext::active())->gender->pick($feminine, $masculine);
    }
}
