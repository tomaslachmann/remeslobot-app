<?php

namespace App\Domain\Rules\Kinds\BriefingTime;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\ParamsFromSentence;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleSource;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\ScopeType;
use App\Support\Time\LocalTime;
use InvalidArgumentException;

/**
 * Čas ranní a večerní porady (ADR 0044, druh vynucený kódem; #260 část a): „Ozvi se v šest“. Dohoda je jediná
 * pravda o čase porad (orchestrátor 21. 11. 2026, varianta A), plánovač porad ji čte ({@see self::time()}). Platí pro
 * celou firmu a nese oba časy, `morning` i `evening`, v místním čase firmy (H:i), ranní před večerním. Bez dohody platí
 * 7:00 a 18:00. Kanonickou větu skládá kód z časů ({@see self::sentence()}).
 */
final readonly class BriefingTimeKind implements ParamsFromSentence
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

        $times = array_map(fn (string $period) => self::localTime($params[$period]), array_combine($periods, $periods));
        if ($times['morning']->secondsSinceMidnight() >= $times['evening']->secondsSinceMidnight()) {
            throw new Rejection('invalid_rule_params', 'Ranní porada musí být dřív než večerní.');
        }

        return array_map(fn (LocalTime $time) => (string) $time, $times);
    }

    public function fallback(): string
    {
        return $this->sentence(self::DEFAULT);
    }

    public function paramsSchema(): array
    {
        $time = fn (string $when) => ['type' => 'string', 'pattern' => '^\\d{2}:\\d{2}$', 'description' => "briefing_time: čas {$when} porady, místní H:i (06:00)."];

        return ['morning' => $time('ranní'), 'evening' => $time('večerní')];
    }

    /** „Poradu máme ráno v 6:00 a večer v 18:00.“ */
    public function sentence(array $params): string
    {
        $time = function (string $period) use ($params): string {
            $value = $params[$period] ?? null;
            $seconds = LocalTime::fromString(is_string($value) ? $value : '')->secondsSinceMidnight();

            return sprintf('%d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
        };

        return "Poradu máme ráno v {$time('morning')} a večer v {$time('evening')}.";
    }

    /** Čas porad je jeden pro celou firmu. */
    public function stacks(): bool
    {
        return false;
    }

    /** Popis druhu v katalogu `propose_rule` (#260 b3). TODO(#746): změna textu pro model bez evalu. */
    public function guide(): string
    {
        return sprintf('Kdy máte s řemeslníkem ranní a večerní poradu (morning a evening, místní čas H:i), jen pro celou firmu (scope company). '
            .'Bez dohody je ráno v %s a večer v %s; čas, který řemeslník nemění, pošli, jak platí.', self::DEFAULT['morning'], self::DEFAULT['evening']);
    }

    /** Čas porad je jeden: nová dohoda starou vždy nahradí. */
    public function relation(array $new, array $old): ?AgreementRelation
    {
        return AgreementRelation::Replaces;
    }

    /** Rozsah ověří příkaz ({@see self::scopeTypes()}). */
    public function unproposable(array $params, ScopeType $scope): ?string
    {
        return null;
    }

    /**
     * Čas porady `$period` z dohody, která platí ({@see RuleInEffect}); výchozí jen bez dohody. Uložená dohoda bez
     * platného času je poškozená a čtení selže ({@see RuleInEffect::invalidParams()}).
     */
    public static function time(RuleInEffect $rule, string $period): LocalTime
    {
        $default = self::DEFAULT[$period] ?? throw new InvalidArgumentException("Porada {$period} není.");
        if ($rule->source === RuleSource::Default) {
            return LocalTime::fromString($default);
        }
        $time = $rule->params[$period] ?? null;
        try {
            return LocalTime::fromString(is_string($time) ? $time : '');
        } catch (InvalidArgumentException) {
            throw $rule->invalidParams("čas porady {$period} není H:i");
        }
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
