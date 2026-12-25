<?php

namespace App\Domain\Assistant\Tools\Remember;

use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanSaid;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Tools\ToolRun;
use App\Support\Tenancy\CompanyContext;

/**
 * Řekl řemeslník částku, kterou si Bára zapisuje jako řečenou (`said`)? (#2378; zakladatel 25. 12. 2026: „Ne jako fakt
 * (Doporučeno)“.) Bez toho by si částku, kterou sama odvodila, zapsala jako jeho slovo a o tah později by jí ji paměť doložila.
 *
 * Posoudí to tatáž kontrola částek jako u odpovědi řemeslníkovi ({@see ConversationAnswerCheck}), jen s jedinou oporou:
 * jeho slovy z okna rozhovoru, které dostal tah ({@see TradesmanSaid::words()}, i dřívější zprávy a „Ano.“ s otázkou, na kterou
 * odpovídal). Výsledky nástrojů, karty ani paměť tu oporou nejsou: neřekl je on. Text kód nečte (ADR 0041).
 *
 * Vždy jde o peníze: když první kontrola něco najde a její opakování ne, částka se jako řečená nezapíše (#2381).
 */
final readonly class SaidAmount
{
    public function __construct(private ClaimCheck $check, private TradesmanSaid $said) {}

    /** Selhání volání je výjimka jako u každé kontroly: nic se nezapíše a obslouží to opakování jobu. */
    public function supported(ToolRun $run, string $text): bool
    {
        $companyId = $run->turn->companyId;

        return $this->check->findings($companyId, ConversationAnswerCheck::NAME, [
            'text' => $text,
            'today' => CompanyContext::run($companyId, fn (): string => TurnClock::now()->format('Y-m-d')),
            'results' => [],
            'tradesman_said' => $this->said->words($run),
            'tradesman_earlier' => [],
            'standing_memory' => '',
        ], money: true) === [];
    }
}
