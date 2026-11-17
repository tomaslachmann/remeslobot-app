<?php

namespace App\Domain\Push;

use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Push\Categories\PushCategories;
use Carbon\CarbonImmutable;

/**
 * Z čekajících návrhů složí jedno oznámení: telefon při víc věcech naráz zabzučí jednou se shrnutím
 * (vize 5.4 „Seskupení“). Zajímají ho zákazníci návrhů vzniklých od `$since`; za každého se počítají
 * všechny jeho čekající návrhy, takže oznámení, které na telefonu nahradí dřívější (stejný `collapseKey`),
 * říká celý stav. Nástupce nahrazené otázky je stejného zákazníka a předchůdce už nečeká, takže ho
 * oznámení nahradí a nepřibude další. Text je jako v aplikaci, včetně jména zákazníka (rozhodnutí
 * zakladatele 17. 11. 2026, „Jméno i podrobnosti“).
 *
 * - Jeden zákazník, jedna věc: jeho jméno, věta a akce kategorie, `collapseKey` zákazníka.
 * - Jeden zákazník, víc věcí: jeho jméno, počet a věty.
 * - Víc zákazníků: jedno oznámení s počtem a jmény.
 *
 * Návrh z rozhovoru uživatele s Bárou se mu nepushuje: právě je v aplikaci (rozhodnutí orchestrátora
 * 17. 11. 2026).
 */
final readonly class PushDigest
{
    private const int LINES = 3;

    private const string UNKNOWN_CUSTOMER = 'Neznámý zákazník';

    public function __construct(private PushCategories $categories, private ProposalSubjects $subjects) {}

    /**
     * @param  list<OpenProposal>  $waiting  čekající návrhy viditelné příjemci, od nejstaršího
     */
    public function build(array $waiting, CarbonImmutable $since, string $companyId): ?PushMessage
    {
        $own = $this->subjects->ownedBySubjectUser();
        $relevant = array_values(array_filter($waiting, fn (OpenProposal $open) => ! in_array($open->proposal->subject_type, $own, true)));
        $fresh = array_unique(array_map(self::customerKey(...), array_filter($relevant, fn (OpenProposal $open) => $open->proposal->created_at !== null && $open->proposal->created_at >= $since)));
        if ($fresh === []) {
            return null;
        }
        $groups = [];
        foreach ($relevant as $open) {
            if (in_array(self::customerKey($open), $fresh, true)) {
                $groups[self::customerKey($open)][] = $open;
            }
        }

        return count($groups) === 1 ? $this->ofCustomer(array_values($groups)[0], array_key_first($groups)) : $this->ofCustomers(array_values($groups), $companyId);
    }

    /** @param  non-empty-list<OpenProposal>  $items */
    private function ofCustomer(array $items, string $key): PushMessage
    {
        $first = $items[0];
        $data = array_filter(['customer_id' => $first->customer?->id, 'room_id' => $first->roomId]);
        if (count($items) === 1) {
            $category = $this->categories->get($first->proposal->type);

            return new PushMessage(self::name($first), $category->text($first), $key, $first->proposal->type, $category->actions($first), [
                ...$data,
                'proposal_id' => $first->proposal->id,
                'requires_signature' => $first->proposal->requires_signature ? '1' : '0',
            ]);
        }
        $lines = array_map(fn (OpenProposal $open) => $this->categories->get($open->proposal->type)->text($open), array_slice($items, 0, self::LINES));

        return new PushMessage(self::name($first), implode("\n", [self::count(count($items)), ...$lines]), $key, 'proposals', [], $data);
    }

    /** @param  list<list<OpenProposal>>  $groups */
    private function ofCustomers(array $groups, string $companyId): PushMessage
    {
        $total = array_sum(array_map(count(...), $groups));
        $names = array_map(fn (array $items) => self::name($items[0]).' ('.count($items).')', $groups);

        return new PushMessage(self::count($total), implode(', ', $names), 'digest:'.$companyId, 'proposals');
    }

    private static function customerKey(OpenProposal $open): string
    {
        return $open->customer !== null ? 'customer:'.$open->customer->id : ($open->roomId !== null ? 'room:'.$open->roomId : 'none');
    }

    private static function name(OpenProposal $open): string
    {
        return $open->customer->display_name ?? $open->customer->short_name ?? self::UNKNOWN_CUSTOMER;
    }

    /** „Čeká na tebe: 3 věci“; dvojtečka, aby sloveso nemuselo souhlasit s číslovkou. */
    private static function count(int $count): string
    {
        return 'Čeká na tebe: '.$count.' '.($count === 1 ? 'věc' : ($count <= 4 ? 'věci' : 'věcí'));
    }
}
