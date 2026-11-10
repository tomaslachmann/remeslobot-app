<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\MemoryBrief;
use App\Domain\Assistant\Context\MemoryRecall;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Memories\Recall\Recalled;
use App\Domain\Memories\Recall\Recollection;
use App\Support\Tenancy\CompanyContext;

/**
 * Co se Báře vybaví, když tah přijde na člověka nebo zakázku (#902, návrh vybavování v #285;
 * zakladatel 10. 11. 2026: „Podle situace“). Nástroj jen řekne, čeho se výsledek týká
 * ({@see ToolOutcome::touching()}); paměť k tomu přikládá jádro tahu tady, na jediném místě,
 * stejně pro každý nástroj i režim. Před kým co smí zaznít, hlídá paměť podle posluchače režimu.
 *
 * Výsledek o víc než {@see MAX_SUBJECTS} lidech a zakázkách je seznam, ne řeč o někom: u něj se
 * nevybaví nic. Na každého přijde řeč v tahu jednou a žádná věc se nevybaví dvakrát.
 *
 * Krok tahu nese jen odkazy (ADR 0040): adresy, na které přišla řeč, ID vybavených pamětí a počet
 * těch, které se nevešly. Obnovený tah nevybírá znovu: zopakuje totéž podle ID z kroku, a co Bára
 * mezitím zapomněla, už neřekne. Text paměti je tak jen ve výsledku nástroje, tedy v záznamu
 * dalšího volání modelu, a s ním vyprší (retence `model_calls`).
 *
 * TODO(#297): co se vybaví s dotčeným záznamem (zákazník zakázky, otevřené zakázky člověka), míjí
 * `excluded()` svých druhů stejně jako paměť v Šuplíku; až některý druh začne něco vyřazovat
 * (omezení zpracování, role z #596), musí to platit i tady.
 *
 * @phpstan-type Recall array{about: list<string>, memories: list<string>, omitted: int}
 */
final readonly class TouchedMemories
{
    /** Nejvýš o tolika lidech a zakázkách smí výsledek být, aby se k němu paměť vybavila. */
    public const int MAX_SUBJECTS = 3;

    public function __construct(
        private MemoryRecall $memory,
        private AssistantPersonas $personas,
    ) {}

    /**
     * Co se Báře vybaví u výsledku `$outcome`: odkazy pro krok tahu a blok pro model; `null`,
     * když se výsledek netýká nikoho nového nebo je o příliš mnoha lidech a zakázkách.
     *
     * @param  list<Recall>  $earlier  co se v tahu vybavilo dřív
     * @return array{Recall, string|null}|null
     */
    public function recall(AssistantTurn $turn, ToolOutcome $outcome, array $earlier): ?array
    {
        $subjects = $this->memory->subjects(...$outcome->touched);
        $seen = array_merge([], ...array_column($earlier, 'about'));
        $new = array_values(array_filter($subjects, fn (RecordAddress $subject): bool => ! in_array($subject->toString(), $seen, true)));

        if ($new === [] || count($subjects) > self::MAX_SUBJECTS) {
            return null;
        }

        $except = array_merge($this->memory->alreadyRead(...$outcome->touched), ...array_column($earlier, 'memories'));

        return CompanyContext::run($turn->companyId, function () use ($turn, $new, $except): array {
            $recollection = $this->memory->about($turn, $new, $except);

            return [[
                'about' => array_map(fn (RecordAddress $subject): string => $subject->toString(), $new),
                'memories' => array_map(fn (Recalled $recalled): string => $recalled->id, $recollection->items),
                'omitted' => $recollection->omitted,
            ], $this->brief($turn, $recollection)];
        });
    }

    /**
     * Blok pro model k výsledku, který už krok má: totéž, co se vybavilo napoprvé, bez toho, co
     * Bára mezitím zapomněla.
     *
     * @param  Recall|null  $recalled
     */
    public function again(AssistantTurn $turn, ?array $recalled): ?string
    {
        if ($recalled === null || $recalled['memories'] === []) {
            return null;
        }

        return CompanyContext::run($turn->companyId, fn (): ?string => $this->brief($turn, new Recollection($this->memory->stillHeld($turn, $recalled['memories']), $recalled['omitted'])));
    }

    private function brief(AssistantTurn $turn, Recollection $recollection): ?string
    {
        return MemoryBrief::of($recollection, $this->personas->of($turn->companyId), Company::current()->timezone);
    }
}
