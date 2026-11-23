<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Rules\Scopes\ScopeType;

/**
 * Vynucený druh, který Bára smí navrhnout z věty řemeslníka (`propose_rule`, #260 b3): parametry dohody pošle model,
 * kód je ověří ({@see RuleKind::params()}) a kanonickou větu z nich složí ({@see ComposesSentence}), takže karta říká
 * přesně to, podle čeho dohoda poběží. Vynucený druh bez tohoto rozhraní se z věty nenavrhuje: má svou cestu zápisu
 * (okno zpráv `SetInitiationWindow`) nebo ji ještě nemá (samostatnost, #58).
 */
interface ParamsFromSentence extends ComposesSentence
{
    /**
     * Vlastnosti parametrů pro model jako JSON schéma (jméno => schéma), s popisem v 2. osobě pro Báru.
     * TODO(#746): změna textu pro model bez evalu.
     *
     * @return array<string, array<string, mixed>>
     */
    public function paramsSchema(): array;

    /**
     * Proč dohodu s parametry `$params` na rozsahu `$scope` z věty zatím nenavrhneš (text pro Báru), nebo `null`.
     * TODO(#746): změna textu pro model bez evalu.
     *
     * @param  array<string, mixed>  $params
     */
    public function unproposable(array $params, ScopeType $scope): ?string;

    /**
     * Jak nová dohoda s parametry `$new` souvisí se starší dohodou téhož druhu na stejném rozsahu s parametry `$old`
     * ({@see AgreementRelation}); `null`, když platí vedle sebe a nová ji nahradit nesmí (review #1431 S1).
     * Vztah dvou dohod je vlastnost druhu, ne zápisu z věty; tady je jen proto, že ho dnes mají jen druhy z věty a PR
     * #1431 stál na stropu souborů. TODO(#58): oddělit do vlastního rozhraní (`RelatesAgreements`), až ho bude
     * potřebovat druh, který se z věty nenavrhuje (samostatnost s oblastí).
     *
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $old
     */
    public function relation(array $new, array $old): ?AgreementRelation;
}
