<?php

namespace App\Domain\Proposals\Withdrawals\CardEdit;

use App\Domain\Proposals\Actions\ReplaceEditedCard;
use App\Domain\Proposals\CardLines\CardLineEditor;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Withdrawals\ReplacementReason;

/**
 * Karta nahrazená ruční úpravou řemeslníka na kartě (#2055; z #1490, zakladatel 13. 12. 2026: „Sloučit, záznam později
 * (Doporučeno)“): řemeslník přepsal položky ({@see CardLineEditor}), karta se stáhla a nad upravenými položkami vznikla
 * nová, která ji nahradila (`supersedes_id`), nebo nevznikla, protože vystavení něco brání. Fakt výsledku
 * `edited_on_card` řekne Báře, kdo kartu upravil (`by`), novou kartu (`new_card_id`), nebo `null` a co brání (`blockers`,
 * `code` a věta `reason` z náhledu karty); nástupce nese totéž `by` u předchůdce ({@see ReplacementReason}, #1717). Kód
 * větu za řemeslníka nepíše (ADR 0049 zásada 5).
 */
final readonly class CardEditWithdrawal implements ReplacementReason
{
    public const string NAME = 'card_edit';

    /** Kartu upravil řemeslník (uživatel firmy, za kterého ji parťák stáhl); Bára to zná z pokynu režimu. */
    public const string BY = 'tradesman';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Důvod stažení karty upravené řemeslníkem; `$blockers` brání nové kartě. Za koho, doplní akce z aktéra
     * ({@see ReplaceEditedCard}).
     *
     * @param  list<array{code: string, reason: string}>  $blockers
     * @return array{reason: string, facts: array<string, mixed>}
     */
    public static function of(array $blockers): array
    {
        return ['reason' => self::NAME, 'facts' => $blockers === [] ? [] : ['blockers' => $blockers]];
    }

    public function facts(Proposal $card, array $facts): array
    {
        return ['edited_on_card' => ['new_card_id' => $card->successorId(), ...$this->replacement($card), ...$facts]];
    }

    public function replacement(Proposal $predecessor): array
    {
        return array_filter(['by' => self::by($predecessor)]);
    }

    /**
     * Kdo kartu `$card` upravil, z uloženého stažení: uživatel firmy, za kterého ji parťák stáhl (`withdrawal.for`), je
     * řemeslník (role se nerozlišují, každý uživatel firmy je vlastník). Bez něj `by` chybí, ať fakt nelže.
     */
    private static function by(Proposal $card): ?string
    {
        return ($card->withdrawal['for'] ?? '') === '' ? null : self::BY;
    }
}
