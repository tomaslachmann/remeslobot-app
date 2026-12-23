<?php

namespace App\Domain\Rules\Kinds\CustomerReplies;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\ChangesNothing;
use App\Domain\Rules\Kinds\DefaultsInCode;
use App\Domain\Rules\Kinds\ParamsFromSentence;
use App\Domain\Rules\Kinds\ProvidesDefaults;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\Group\GroupScopeType;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use App\Domain\Rules\Scopes\Role\RoleScopeType;
use App\Domain\Rules\Scopes\ScopeType;

/**
 * Bářiny odpovědi zákazníkům (ADR 0044, druh vynucený kódem, #1446). Zakladatel 23. 12. 2026 k otázce, co má platit, když
 * řemeslník u odpovědí řekne „napřed mi to ukaž“: „Nová dohoda: odpovědi napřed na kartu (Doporučeno)“. Parametr
 * `show_first`: `true` = odpověď zákazníkovi jde nejdřív řemeslníkovi na kartu, `false` = odchází rovnou. Platí ta
 * konkrétnější, takže u jednoho zákazníka to může být jinak než ve firmě.
 *
 * Dohoda nic nepovoluje: co potřebuje souhlas i dnes (cena, sleva), jde na kartu dál, i s `false`. Zpráv, které Bára
 * zahajuje sama, šablon ani zpráv na pokyn řemeslníka se netýká. Vynucuje ji krok brány `replies_on_card` a u odpovědi,
 * která už čeká ve frontě, převzetí (`CustomerStop::unshown()`).
 *
 * Nová firma dostane `false` jako výchozí dohodu, kterou vidí a změní. Bez dohody (firma z doby před ní, ukončená dohoda)
 * odpovědi odcházejí rovnou jako dosud.
 */
final readonly class CustomerRepliesKind implements ChangesNothing, DefaultsInCode, ParamsFromSentence, ProvidesDefaults
{
    public const string NAME = 'customer_replies';

    private const string SHOW_FIRST = 'show_first';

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
        return [CompanyScopeType::NAME, RoleScopeType::NAME, GroupScopeType::NAME, PersonScopeType::NAME];
    }

    public function params(array $params): array
    {
        if (array_keys($params) !== [self::SHOW_FIRST] || ! is_bool($params[self::SHOW_FIRST])) {
            throw new Rejection('invalid_rule_params', 'Dohoda o odpovědích zákazníkům potřebuje jen `show_first` (ano/ne).');
        }

        return [self::SHOW_FIRST => $params[self::SHOW_FIRST]];
    }

    /** TODO(#746): změna textu pro model bez evalu. */
    public function paramsSchema(): array
    {
        return [
            self::SHOW_FIRST => ['type' => 'boolean', 'description' => 'customer_replies: true = odpověď zákazníkovi nejdřív ukážeš řemeslníkovi, false = odpovídáš rovnou.'],
        ];
    }

    public function sentence(array $params): string
    {
        return self::showsFirst($params)
            ? 'Odpovědi zákazníkům mi napřed ukaž.'
            : 'Zákazníkům odpovídej rovnou, jen co potřebuje můj souhlas, mi napřed ukaž.';
    }

    public function fallback(): ?string
    {
        return null;
    }

    public function withoutAgreement(): string
    {
        return $this->sentence([self::SHOW_FIRST => false]);
    }

    public function defaults(): array
    {
        return [['scope_type' => CompanyScopeType::NAME, 'params' => [self::SHOW_FIRST => false]]];
    }

    public function stacks(): bool
    {
        return false;
    }

    /** Popis druhu v katalogu `propose_rule`. TODO(#746): změna textu pro model bez evalu. */
    public function guide(): string
    {
        return 'Tvoje odpovědi na zprávy zákazníků: jestli je řemeslník chce nejdřív vidět („než mu odpovíš, ukaž mi to“, show_first true), '
            .'nebo je posíláš rovnou (show_first false). Zprávy, které zahajuješ sama, sem nepatří.';
    }

    /** Na rozsahu platí jedna: nová dohoda starou vždy nahradí. */
    public function relation(array $new, array $old): AgreementRelation
    {
        return AgreementRelation::Replaces;
    }

    /** Rozsah ověří příkaz ({@see self::scopeTypes()}). */
    public function unproposable(array $params, ScopeType $scope): ?string
    {
        return null;
    }

    /** „Odpovídej rovnou“ nic nezmění, když nikde na stejně konkrétním ani obecnějším rozsahu „napřed ukaž“ neplatí ani nečeká. */
    public function unchanged(array $params, int $specificity, array $agreements): ?string
    {
        return self::showsFirst($params) || AreaAgreements::anyChanged($agreements, null, $specificity, self::showsFirst(...))
            ? null
            : 'zákazníkům tam odpovídáš rovnou už teď';
    }

    /**
     * Chce řemeslník podle parametrů dohody odpověď nejdřív vidět?
     *
     * @param  array<array-key, mixed>  $params
     */
    public static function showsFirst(array $params): bool
    {
        return ($params[self::SHOW_FIRST] ?? null) === true;
    }
}
