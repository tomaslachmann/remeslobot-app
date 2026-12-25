<?php

namespace App\Domain\Assistant\Tools\CardInResult;

use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;

/**
 * Text karty ve výsledku nástroje pro model (#1685, review #1680 S1): Bára dostane připravené znění karty a zopakuje
 * údaje z karty, ne slovo řemeslníka. Text se čte z uložené karty (`payload.text`), takže je to tentýž řetězec, jaký
 * vidí řemeslník; žádná druhá skladba částky. Cizí karta se do výsledku nedostane: nová i obnovená karta je ta
 * z `proposalId` výsledku, čekající kartu předává volající, jen když ji kód našel jako tutéž.
 *
 * Výsledek s textem karty se v paměti nástrojů přehraje jen vstupem ({@see ToolOutcome::inputOnly()}, rozhodnutí
 * orchestrátora k review #1695 L1): karta nese stav z chvíle založení (třeba „Zbude zaplatit“), který v dalším tahu
 * nemusí platit, stejně jako součty z `get_total` (#1663). Bára ví, že nástroj volala a s čím; stav si přečte znovu.
 */
final readonly class CardInResult
{
    /**
     * Znění karty jako fakt, ne pokyn citovat kartu; popisek říká, že je to otázka pro řemeslníka, ne text zprávy zákazníkovi
     * (review #2153 L4) (rozhodnutí zakladatele 9. 12. 2026: Bára nemluví o mechanice karet).
     * Že údaje ze znění říká přesně, stojí jednou v pokynu režimu. TODO(#746): změna textu pro model bez evalu.
     */
    public const string ON_CARD = 'Řemeslníka se ptáš: „%s“';

    /**
     * Znění zprávy zákazníkovi ze šablony: skládá ho systém a model ho jinak nevidí (`remind_invoice`, #53), takže by na „a na
     * kolik to je?“ neuměl odpovědět. Text, který napsal model sám, výsledek neopakuje. TODO(#746): text pro model bez evalu.
     */
    public const string TEMPLATE_MESSAGE = 'Zákazníkovi by přišlo: „%s“';

    /** Výsledek s textem karty, kterou založilo toto volání (i obnovený tah); chyba a výsledek bez karty beze změny. */
    public static function raised(ToolOutcome $outcome, string $companyId): ToolOutcome
    {
        if ($outcome->isError || $outcome->proposalId === null) {
            return $outcome;
        }

        return self::waiting($outcome, self::cardOf($outcome, $companyId));
    }

    /** Karta, o které výsledek mluví (založená tímto voláním, nebo čekající tatáž); `null` u chyby a výsledku bez karty. */
    public static function cardOf(ToolOutcome $outcome, string $companyId): ?Proposal
    {
        $cardId = $outcome->proposalId ?? $outcome->cards->waitingId;

        return $outcome->isError || $cardId === null ? null : CompanyContext::run($companyId, fn (): ?Proposal => Proposal::query()->find($cardId));
    }

    /**
     * Výsledek s textem karty `$card`, kterou kód našel jako tutéž čekající; karta bez textu beze změny. Chyba text karty
     * záměrně nenese: karta nevznikla nebo neplatí (`DECIDED_MEANWHILE`, selhání založení) a její text by Báru mátl.
     */
    public static function waiting(ToolOutcome $outcome, ?Proposal $card): ToolOutcome
    {
        $text = data_get($card?->payload, 'text');

        if ($outcome->isError || ! is_string($text) || $text === '') {
            return $outcome;
        }
        $reply = data_get($card?->payload, 'command.input.reply');
        $message = is_array($reply) && isset($reply['template']) && is_string($reply['text'] ?? null) ? ' '.sprintf(self::TEMPLATE_MESSAGE, $reply['text']) : '';

        return $outcome->saying($outcome->text.' '.sprintf(self::ON_CARD, $text).$message)->inputOnly();
    }
}
