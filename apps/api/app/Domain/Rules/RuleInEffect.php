<?php

namespace App\Domain\Rules;

use App\Domain\Rules\Scopes\NamesBriefly;
use App\Domain\Rules\Scopes\ScopeTypes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * Dohoda, která pro cíl platí ({@see RulesInEffect}): kanonická věta, parametry druhu, odkud je
 * (dohoda a verze, původ verze a odkaz na její zdroj, třeba šablonu oboru) a od kdy platí její verze.
 * U výchozí věty bez dohody ({@see RuleSource::Default}) dohoda, verze, rozsah, původ ani začátek
 * platnosti nejsou.
 */
final readonly class RuleInEffect
{
    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $settles
     */
    private function __construct(
        public string $kind,
        public string $sentence,
        public RuleSource $source,
        public array $params = [],
        public ?string $versionId = null,
        public ?string $scopeType = null,
        public ?string $scopeId = null,
        public ?CarbonImmutable $validFrom = null,
        public ?string $ruleId = null,
        public ?RuleOrigin $origin = null,
        public ?string $originRef = null,
        /** Podepsalo ji zařízení řemeslníka (povolení peněz, #1617)? */
        public bool $signed = false,
        /** ID verzí, se kterými se tahle dohoda kříží a u kterých řemeslník řekl „jednej sama“ ({@see self::settledWith()}). */
        public array $settles = [],
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $settles
     */
    public static function agreement(string $kind, string $sentence, array $params, string $versionId, string $scopeType, string $scopeId, CarbonImmutable $validFrom, string $ruleId, RuleOrigin $origin, ?string $originRef, bool $signed = false, array $settles = []): self
    {
        return new self($kind, $sentence, RuleSource::Agreement, $params, $versionId, $scopeType, $scopeId, $validFrom, $ruleId, $origin, $originRef, $signed, $settles);
    }

    /** Táž dohoda, jako by u střetu s `$other` řemeslník řekl „jednej sama“. */
    public function settling(self $other): self
    {
        return clone ($this, ['settles' => [...$this->settles, (string) $other->versionId]]);
    }

    /**
     * Řekl řemeslník u střetu těchhle dvou dohod „jednej sama“ (#2470)? Platí jen pro tuhle dvojici verzí: s jinou dohodou,
     * i když se kříží stejně, ani s novou verzí kterékoli z nich nic neřekl.
     */
    public function settledWith(self $other): bool
    {
        return in_array($other->versionId, $this->settles, true) || in_array($this->versionId, $other->settles, true);
    }

    /**
     * Řekl řemeslník obě dohody najednou, na jedné kartě (#2538)? Pozná se podle společného původu zápisu, ne podle času:
     * stejný čas mají i dohody, které spolu neřekl. Sloučení lidí dává společný odkaz dohodám, které jen přesunulo.
     */
    public function saidWith(self $other): bool
    {
        return $this->originRef !== null && $this->originRef === $other->originRef
            && $this->origin !== RuleOrigin::PersonMerge && $other->origin !== RuleOrigin::PersonMerge;
    }

    /** Řekl dohodu řemeslník? Výchozí dohody firmy a výchozí věta bez dohody ne. */
    public function isSpoken(): bool
    {
        return $this->origin !== null && $this->origin !== RuleOrigin::Default;
    }

    /** Je to dohoda druhu `$kind` s rozsahem `$scopeType`? (Pro počty ve výčtu {@see RulesInEffect::everything()}.) */
    public function isOf(string $kind, string $scopeType): bool
    {
        return $this->kind === $kind && $this->scopeType === $scopeType;
    }

    /** Popisek rozsahu dohody pro člověka (celá firma, jméno člověka…); výchozí věta bez dohody rozsah nemá. */
    public function scopeLabel(ScopeTypes $scopes): ?string
    {
        return $this->scopeType === null || $this->scopeId === null ? null : $scopes->get($this->scopeType)->label($this->scopeId);
    }

    /**
     * Uložená dohoda má parametry, které modul druhu nepřečte (poškozená data, ne vstup): zaloguje to a vrátí výjimku
     * k vyhození. Čtenář tiše nespadne na výchozí hodnotu, ať se nechová jinak, než řemeslník potvrdil.
     */
    public function invalidParams(string $detail): UnexpectedValueException
    {
        Log::error('Uložená dohoda má neplatné parametry.', ['kind' => $this->kind, 'rule_version_id' => $this->versionId, 'detail' => $detail]);

        return new UnexpectedValueException("Dohoda {$this->kind} ({$this->versionId}) má neplatné parametry: {$detail}");
    }

    /**
     * Pro koho jen dohoda platí (krátký popisek rozsahu, u člověka jen jméno, {@see NamesBriefly}), když neplatí pro celou
     * firmu ({@see coversEveryone()}); jinak `null`.
     */
    public function onlyFor(ScopeTypes $scopes, RuleTarget $company): ?string
    {
        if ($this->coversEveryone($company)) {
            return null;
        }
        $type = $scopes->get((string) $this->scopeType);

        return $type instanceof NamesBriefly ? $type->briefLabel((string) $this->scopeId) : $type->label((string) $this->scopeId);
    }

    /**
     * Platí pro celou firmu: patří do ní i cíl bez entity `$company` ({@see RuleTargets::company()}). Výchozí věta bez
     * dohody rozsah nemá a platí pro všechny.
     */
    public function coversEveryone(RuleTarget $company): bool
    {
        return $this->scopeType === null || $this->scopeId === null || $company->covers($this->scopeType, $this->scopeId);
    }

    public static function fallback(string $kind, string $sentence): self
    {
        return new self($kind, $sentence, RuleSource::Default);
    }
}
