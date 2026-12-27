<?php

namespace App\Domain\Assistant\Tools\MonthPack;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\PrepareAccountantPack\PrepareAccountantPackTool;
use App\Domain\Assistant\Tools\SendAccountantPack\SendAccountantPackTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\Messages\PackClaim;
use App\Domain\Exports\Messages\PackGaps;
use App\Domain\Exports\Messages\UnsentMonths;
use App\Domain\Proposals\Commands\SendAccountantPack\SendAccountantPackCommand;
use App\Domain\Proposals\Proposal;
use App\Support\Time\LocalDate;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Balík pro účetní za měsíc v nástrojích Báry: společné příprava ({@see PrepareAccountantPackTool}, #1624) a poslání
 * ({@see SendAccountantPackTool}, #1626). Měsíc z volání, spuštění balíku a fakta o tom, co v něm není úplné.
 */
final readonly class MonthPack
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string INVALID_MONTH = 'takový měsíc v kalendáři není. Pošli měsíc jako YYYY-MM.';

    /** Popis vstupu `month`. TODO(#746): text pro model bez evalu. */
    public const string MONTH = 'Měsíc, za který podklady jsou, YYYY-MM.';

    /** Fakt k výsledku: co v balíku chybí. TODO(#746): změna textu pro model bez evalu. */
    private const string GAPS = 'Co v podkladech není úplné: %s.';

    /** Klíč spuštění balíku odvozený z klíče volání: obnovený tah druhý nespustí. */
    private const string PACK_KEY = ':pack';

    public function __construct(private CommandCards $cards, private Actions $actions) {}

    /** První den měsíce ze vstupu `month`; `null`, když takový měsíc není. */
    public static function month(ToolCall $call): ?LocalDate
    {
        $month = $call->input['month'] ?? null;
        try {
            return is_string($month) ? LocalDate::fromString("{$month}-01") : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Co o hotovém balíku musí řemeslník vědět: co v něm chybí ({@see PackGaps}; zakladatel 22. 12. 2026: „Zabalit, co je,
     * a říct to (Doporučeno)“), že za týž měsíc už účetní balík dostala ({@see SharePack::sentBefore()}),
     * a s `$withoutCard` i to, co by jinak řekla karta poslání: že vznikl před koncem měsíce a které starší měsíce účetní
     * ještě neodešly ({@see UnsentMonths}). Volá se ve firmě tahu.
     *
     * @return list<string>
     */
    public static function facts(CompanyExport $pack, bool $withoutCard): array
    {
        $gaps = PackGaps::of($pack);
        $unsent = $withoutCard ? UnsentMonths::before($pack) : null;

        return [
            ...($withoutCard && PackClaim::of($pack)->beforeMonthEnd ? [PackClaim::BEFORE_MONTH_END] : []),
            ...(SharePack::sentBefore($pack) ? [PackClaim::SENT_BEFORE] : []),
            ...($unsent === null ? [] : [$unsent]),
            ...($gaps === [] ? [] : [sprintf(self::GAPS, implode('; ', $gaps))]),
        ];
    }

    /**
     * Karty, které čekají na souhlas s posláním balíku `$pack`, i měsíční nabídka nad balíkem samotným (#2442). Volá se ve
     * firmě tahu.
     *
     * @return Collection<int, Proposal>
     */
    public static function waiting(ToolRun $run, CompanyExport $pack): Collection
    {
        return CommandCards::pending(app(TurnSubjects::class)->proposalSubjectOf($run->turn), SendAccountantPackCommand::NAME, ['export_id' => [$pack->id]], shared: true);
    }

    /**
     * ID čekajících karet nad balíkem `$pack` ({@see self::waiting()}): nový balík je nahradí ({@see self::start()}). Volá se ve firmě tahu.
     *
     * @return list<string>
     */
    public static function waitingCards(ToolRun $run, ?CompanyExport $pack): array
    {
        return $pack === null ? [] : array_values(self::waiting($run, $pack)->map(fn (Proposal $card): string => $card->id)->all());
    }

    /**
     * Spustí balík měsíce, nebo najde ten, který se už připravuje; měsíc bez dokladů i nákladů a budoucí měsíc balík nemá.
     * Čekající karty `$replaced` nad starším balíkem stáhne, ať po nich neodejdou podklady, které už neplatí; když to nejde,
     * nový nespustí a vrátí proč.
     *
     * @param  list<string>  $replaced
     */
    public function start(ToolRun $run, LocalDate $month, array $replaced): Result|ToolOutcome
    {
        foreach ($replaced as $card) {
            $withdrawn = $this->cards->withdrawn($run, $card, '');
            if ($withdrawn?->isError === true) {
                return $withdrawn;
            }
        }

        return $this->actions->run($run->actor(), new StartExport(ExportKinds::ACCOUNTANT, $month), $run->idempotencyKey.self::PACK_KEY);
    }
}
