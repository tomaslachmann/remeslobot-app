<?php

namespace App\Domain\Rules\Kinds\InitiationWindow;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Rooms\Outbound\HeldMessages;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rules\Kinds\ComposesSentence;
use App\Domain\Rules\Kinds\DefaultsInCode;
use App\Domain\Rules\Kinds\FollowsAgreementChange;
use App\Domain\Rules\Kinds\LocksBeforeAgreement;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Support\Time\Timezone;
use App\Support\Time\WeekText;
use App\Support\Time\WorkingHours;
use InvalidArgumentException;

/**
 * Okno zahajovaných zpráv (ADR 0044, druh vynucený kódem; #260 část a2): kdy smí Bára zákazníkům sama začít psát,
 * mimo něj jsou tiché hodiny. Dohoda je jediná pravda o okně (orchestrátor 21. 11. 2026, varianta A); zapisuje ji
 * akce řemeslníka `SetInitiationWindow` a čte okno firmy `InitiationWindow` (bez dohody jeho výchozí Po–Pá 8–18).
 * Na každé cestě zápisu dohody platí totéž: větu skládá kód z týdne ({@see self::sentence()}) a zápis drží výhradní
 * zámek nastavení odchozích zpráv ({@see self::lockBeforeAgreement()}), pod jehož sdílenou podobou okno čtou zařazení
 * a převzetí zprávy. Pevnou zeď 22:00–06:00 dohoda neposune, drží ji tiché hodiny. Platí pro celou firmu; parametr
 * `week` je týden ve tvaru {@see WorkingHours} (ISO den => úseky [od, do]).
 */
final readonly class InitiationWindowKind implements ComposesSentence, DefaultsInCode, FollowsAgreementChange, LocksBeforeAgreement
{
    public const string NAME = 'initiation_window';

    public function name(): string
    {
        return self::NAME;
    }

    public function enforced(): bool
    {
        return true;
    }

    public function scopeTypes(): array
    {
        return [CompanyScopeType::NAME];
    }

    public function params(array $params): array
    {
        if (array_keys($params) !== ['week'] || ! is_array($params['week'])) {
            throw new Rejection('invalid_rule_params', 'Okno zpráv potřebuje jen týden (`week`).');
        }
        try {
            return ['week' => self::week($params['week'])];
        } catch (InvalidArgumentException $e) {
            throw new Rejection('invalid_rule_params', $e->getMessage());
        }
    }

    /** Bez dohody platí výchozí okno firmy, které drží odchozí zprávy (`InitiationWindow`), ne věta. */
    public function fallback(): ?string
    {
        return null;
    }

    /** Výchozí okno firmy ({@see InitiationWindow::default()}) větou dohody; pásmo tvar týdne neovlivní. */
    public function withoutAgreement(array $params): string
    {
        return $this->sentence(['week' => InitiationWindow::default(Timezone::fromName('UTC'))->toArray()]);
    }

    /** Okno je jedno pro celou firmu. */
    public function stacks(): bool
    {
        return false;
    }

    /**
     * Popis druhu pro katalog `propose_rule`, který ale okno zpráv nenabízí: okno nejde navrhnout z věty (není
     * `ParamsFromSentence`) a má vlastní cestu zápisu. Text proto nikdo nečte; rozhraní druhu ho vyžaduje.
     */
    public function guide(): string
    {
        return 'Kdy smíš zákazníkům sama začít psát (týden: den => úseky od–do); mimo okno jsou tiché hodiny.';
    }

    /**
     * Týden v uloženém tvaru: ověřený a seřazený podle dne i úseků ({@see WorkingHours::fromArray()}), aby stejné
     * okno dalo stejné parametry.
     *
     * @param  array<mixed>  $week
     * @return array<int, list<array{string, string}>>
     *
     * @throws InvalidArgumentException neplatný den nebo úsek
     */
    public static function week(array $week): array
    {
        // Pásmo tvar týdne neovlivní; okno se v pásmu firmy vyhodnotí až při čtení.
        return WorkingHours::fromArray(Timezone::fromName('UTC'), $week)->toArray();
    }

    /**
     * Výhradní zámek nastavení odchozích zpráv ({@see OutboundSettingsLock}): zpráva se nezdrží podle okna, které
     * souběžná dohoda právě mění, a dohoda vidí všechny zprávy zdržené podle starého okna.
     */
    public function lockBeforeAgreement(ActionContext $context): void
    {
        OutboundSettingsLock::exclusive($context);
    }

    /** Zprávy, které na dobu zpráv čekají, dostanou čas podle té nové, i dřívější (#2549, scénář Č16). */
    public function agreementChanged(ActionContext $context): void
    {
        HeldMessages::recalculate($context);
    }

    /**
     * Kanonická věta dohody z týdne (kód, ne model): „Zákazníkům sama piš jen po 08:00–18:00, …; so a ne výslovně ne;
     * jindy ne.“ Výslovně zakázaný den (`6 => []`) věta jmenuje, protože se chová jinak než nenastavený (víkendové
     * připomínky termínů, `WeekendWindow`).
     */
    public function sentence(array $params): string
    {
        /** @var array<int, list<array{string, string}>> $week parametry v uloženém tvaru ({@see self::params()}) */
        $week = $params['week'] ?? [];
        $open = [];
        $forbidden = [];
        foreach (WeekText::DAYS as $day => $name) {
            $ranges = $week[$day] ?? null;
            if ($ranges === []) {
                $forbidden[] = $name;
            } elseif ($ranges !== null) {
                $open[] = $name.' '.implode(' a ', array_map(WeekText::range(...), $ranges));
            }
        }
        if ($open === []) {
            return 'Zákazníkům sama nepiš nikdy.';
        }

        return 'Zákazníkům sama piš jen '.implode(', ', $open).($forbidden === [] ? '' : '; '.implode(' a ', $forbidden).' výslovně ne').'; jindy ne.';
    }
}
