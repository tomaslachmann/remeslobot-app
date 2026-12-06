<?php

namespace App\Domain\Conversation\Changes;

use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Seen\ConversationRead;
use App\Domain\Conversation\Things\Things;
use App\Domain\Proposals\Proposals;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;

/**
 * Změny v rozhovoru uživatele z kontextu ({@see ChangesSince}): věci po Minule, bez Minule věci
 * dneška od začátku dne. Na řemeslníka čekají všechny otevřené návrhy firmy, i ty starší než
 * Minule; zakladatel na otázku, které návrhy má řemeslník vidět v „čeká na tebe“, odpověděl
 * „Všechny návrhy firmy (Doporučeno)“ (4. 11. 2026 v #220). Čekají jen návrhy, na kterých něco visí
 * ({@see Proposals::open()}): oznámení, která jen informují, se nepočítají (#1822). Oznámení, které vzniklo v rozhovoru,
 * je dál věcí rozhovoru (záznam s odkazem na návrh), takže ve změnách po Minule zůstává; ztrácí jen řádek „čeká“.
 */
final readonly class ChangesSinceSeen
{
    /** Kolik posledních věcí nese seznam změn (#461, review: na krátkou lidskou větu stačí). */
    public const int LISTED = 15;

    /** Kolik posledních čekajících návrhů nese seznam změn (moje rozhodnutí, #461). */
    public const int LISTED_WAITING = 10;

    public function __construct(private Things $things, private Proposals $proposals) {}

    /** `$today` je dnešek firmy. */
    public function find(LocalDate $today): ChangesSince
    {
        $userId = UserContext::active();
        $conversation = ConversationEntry::query()->where('user_id', $userId);
        $waitingByType = $this->waitingByType();
        $waiting = array_sum($waitingByType);
        $waitingProposals = array_values(array_reverse($this->proposals->open()->orderByDesc('created_at')->orderByDesc('id')->limit(self::LISTED_WAITING)->get()->all()));
        $read = ConversationRead::query()->where('user_id', $userId)->first();

        if ($read === null) {
            $range = (clone $conversation)->where('local_date', (string) $today);
            $started = $waiting > 0 || $this->things->only(clone $conversation)->exists();

            return new ChangesSince(null, null, $this->things->count($range), $waiting, $started, $this->listed($range), $waitingProposals, waitingByType: $waitingByType);
        }
        $range = (clone $conversation)->where('seq', '>', $read->seen_seq);

        return new ChangesSince(
            Company::current()->timezone->localDate($read->seen_at),
            $read->seen_seq,
            $this->things->count($range),
            $waiting,
            entries: $this->listed($range),
            waitingProposals: $waitingProposals,
            seenAt: $read->seen_at,
            waitingByType: $waitingByType,
        );
    }

    /**
     * Kolik otevřených návrhů čeká podle druhu.
     *
     * @return array<string, int>
     */
    private function waitingByType(): array
    {
        $counts = [];
        foreach ($this->proposals->open()->toBase()->selectRaw('type, count(*) as total')->groupBy('type')->orderBy('type')->get() as $row) {
            /** @var object{type: string, total: int} $row */
            $counts[$row->type] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * Poslední věci rozsahu, od nejstarší.
     *
     * @param  Builder<ConversationEntry>  $range
     * @return list<ConversationEntry>
     */
    private function listed(Builder $range): array
    {
        return array_values(array_reverse($this->things->only(clone $range)->orderByDesc('seq')->limit(self::LISTED)->get()->all()));
    }
}
