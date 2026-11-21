<?php

namespace App\Domain\Rules\Kinds\BriefingTime;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Support\Time\LocalTime;
use InvalidArgumentException;

/**
 * Čas ranní a večerní porady (ADR 0044, druh vynucený kódem; #260 část a): „Ozvi se v šest“. Dohoda je jediná
 * pravda o čase porad (orchestrátor 21. 11. 2026, varianta A), plánovač porad ji čte ({@see self::time()}). Platí pro
 * celou firmu a nese oba časy, `morning` i `evening`, v místním čase firmy (H:i). Bez dohody platí 7:00 a 18:00.
 */
final readonly class BriefingTimeKind implements RuleKind
{
    public const string NAME = 'briefing_time';

    /** Porady dne a jejich čas bez dohody. */
    public const array DEFAULT = ['morning' => '07:00', 'evening' => '18:00'];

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
        $periods = array_keys(self::DEFAULT);
        if (array_diff($periods, array_keys($params)) !== [] || array_diff(array_keys($params), $periods) !== []) {
            throw new Rejection('invalid_rule_params', 'Čas porad potřebuje ranní i večerní čas (`morning`, `evening`).');
        }

        return array_combine($periods, array_map(fn (string $period) => (string) self::localTime($params[$period]), $periods));
    }

    public function fallback(): string
    {
        return 'Poradu máme ráno v 7:00 a večer v 18:00.';
    }

    /** Čas porad je jeden pro celou firmu. */
    public function stacks(): bool
    {
        return false;
    }

    /** TODO(#260): text zatím nikdo nečte, do modelu půjde s katalogem vynucených druhů v `propose_rule`. */
    public function guide(): string
    {
        return 'Kdy máte s řemeslníkem ranní a večerní poradu (morning a evening, místní čas H:i).';
    }

    /** Čas porady `$period` z dohody, která platí ({@see RuleInEffect}); bez dohody výchozí. */
    public static function time(RuleInEffect $rule, string $period): LocalTime
    {
        $default = self::DEFAULT[$period] ?? throw new InvalidArgumentException("Porada {$period} není.");
        $time = $rule->params[$period] ?? $default;

        return LocalTime::fromString(is_string($time) ? $time : $default);
    }

    /** @throws Rejection čas není H:i v rámci dne */
    private static function localTime(mixed $time): LocalTime
    {
        try {
            $local = LocalTime::fromString(is_string($time) ? $time : '');
        } catch (InvalidArgumentException) {
            throw new Rejection('invalid_rule_params', 'Čas porady zapiš jako H:i, třeba 06:00.');
        }
        if ($local->secondsSinceMidnight() === 24 * 3600) {
            throw new Rejection('invalid_rule_params', 'Porada musí být během dne, 24:00 je jeho konec.');
        }

        return $local;
    }
}
