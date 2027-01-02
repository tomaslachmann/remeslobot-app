<?php

namespace App\Domain\Rules\Kinds\Activity;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Rules\Activities\Activities;
use App\Domain\Rules\Activities\OptionalActivities;
use App\Domain\Rules\Activities\OptionalActivity;
use App\Domain\Rules\Activities\SpokenActivity;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\DefaultsInCode;
use App\Domain\Rules\Kinds\EndsInOwnWords;
use App\Domain\Rules\Kinds\ParamsFromSentence;
use App\Domain\Rules\Kinds\ProvidesDefaults;
use App\Domain\Rules\Kinds\SpokenOnCard;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\ScopeType;

/**
 * Aktivita (ADR 0051, #2538, druh vynucený kódem): má se Bára volitelnou činností ({@see OptionalActivity}) sama od sebe
 * vůbec zabývat? Dohoda drží jen její iniciativu: úkon, o který si řemeslník řekne, provede i u vypnuté činnosti a dohoda
 * zůstává. O úkonu proto nerozhoduje jako ostatní dohody; ptá se na ni jen ten, kdo činnost spouští ({@see Activities}).
 *
 * Parametry: jméno činnosti a `enabled`. Jméno se ukládá jako `topic`, takže dohody o různých činnostech platí vedle sebe
 * a o téže jedna (`EXCLUDE` nad `rule_version_topic()`); z věty ho Bára posílá jako `activity`. Bez dohody je činnost vypnutá
 * a nová firma dostane za každou výchozí „zapnuto“, kterou vidí v Šuplíku.
 */
final readonly class ActivityKind implements DefaultsInCode, EndsInOwnWords, ParamsFromSentence, ProvidesDefaults, SpokenOnCard
{
    public const string NAME = 'activity';

    private const string ACTIVITY = 'activity';

    private const string ENABLED = 'enabled';

    public function __construct(private OptionalActivities $activities) {}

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
        $activity = self::activityOf($params);
        $enabled = $params[self::ENABLED] ?? null;
        if (count($params) !== 2 || ! is_bool($enabled) || $activity === null || $this->activities->find($activity) === null) {
            throw new Rejection('invalid_rule_params', 'Dohoda o činnosti potřebuje `activity` ('.implode(', ', $this->activities->names()).') a `enabled` (ano/ne).');
        }

        return ['topic' => $activity, self::ENABLED => $enabled];
    }

    /** TODO(#746): změna textu pro model bez evalu. */
    public function paramsSchema(): array
    {
        return [
            self::ACTIVITY => ['type' => 'string', 'enum' => $this->activities->names(), 'description' => 'activity: kterou věc máš, nebo nemáš dělat sama od sebe.'],
            self::ENABLED => ['type' => 'boolean', 'description' => 'activity: true = děláš ji sama od sebe; false = vůbec ne, dokud si o ni řemeslník neřekne.'],
        ];
    }

    public function sentence(array $params): string
    {
        return $this->activities->get((string) self::activityOf($params))->sentence(self::enables($params));
    }

    public function fallback(): ?string
    {
        return null;
    }

    /** Bez dohody je činnost vypnutá. */
    public function withoutAgreement(array $params): string
    {
        return $this->sentence([...$params, self::ENABLED => false]);
    }

    public function endText(array $params, TradesmanAddress $address): ?string
    {
        return self::enables($params) ? null : $this->activities->get((string) self::activityOf($params))->endedOff($address);
    }

    /** Vypnutou činnost řekne kanonická věta. */
    public function spoken(array $params, array $card, RulesInEffect $then, TradesmanAddress $address): ?string
    {
        $activity = $this->activities->get((string) self::activityOf($params));

        return self::enables($params) && $activity instanceof SpokenActivity ? $activity->does($address) : null;
    }

    public function stacks(): bool
    {
        return false;
    }

    /** Popis druhu v katalogu `propose_rule`. TODO(#746): změna textu pro model bez evalu. */
    public function guide(): string
    {
        return 'Jestli máš něco dělat pravidelně sama od sebe, nebo vůbec ne, jen pro celou firmu (scope company). Které věci (activity): '
            .implode(' ', array_map(fn (OptionalActivity $activity): string => "{$activity->name()} = „{$activity->sentence(true)}“", $this->activities->all()))
            .' „To nepotřebuju“ je enabled false. Jestli se máš před odesláním ptát, řídí autonomy; jestli o tom dávat vědět, notify.';
    }

    /** Rozsah ověří příkaz ({@see self::scopeTypes()}). */
    public function unproposable(array $params, ScopeType $scope): ?string
    {
        return null;
    }

    /** Dohoda o téže činnosti se nahrazuje, o jiné platí vedle. */
    public function relation(array $new, array $old): ?AgreementRelation
    {
        return self::activityOf($new) === self::activityOf($old) ? AgreementRelation::Replaces : null;
    }

    /**
     * Každá volitelná činnost je u nové firmy zapnutá (ADR 0051; zakladatel 27. 12. 2026: „Ano, dopsat a založit tikety (Recommended)“).
     * Oblast nese v uloženém tvaru, aby v ní `demo:seed` poznal dohodu, kterou firma už má ({@see AreaAgreements::topicOf()}).
     */
    public function defaults(): array
    {
        return array_map(
            fn (string $activity): array => ['scope_type' => CompanyScopeType::NAME, 'params' => ['topic' => $activity, self::ENABLED => true]],
            $this->activities->names(),
        );
    }

    /**
     * Zapíná dohoda činnost? Poškozený parametr (nemá nastat, {@see self::params()} ho ověří) ji nezapne.
     *
     * @param  array<mixed>  $params
     */
    public static function enables(array $params): bool
    {
        return ($params[self::ENABLED] ?? null) === true;
    }

    /**
     * Jméno činnosti dohody, i před ověřením (z věty chodí jako `activity`).
     *
     * @param  array<mixed>  $params
     */
    public static function activityOf(array $params): ?string
    {
        $activity = $params['topic'] ?? $params[self::ACTIVITY] ?? null;

        return is_string($activity) ? $activity : null;
    }
}
