<?php

namespace App\Domain\Memories\Recall;

use App\Domain\Actions\InvocationAuthors;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\Recall\Subjects\RecallSubject;
use App\Domain\Memories\Recall\Subjects\RecallSubjects;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Vybavování paměti (návrh vybavování v #285): co si Bára před posluchačem vybaví. Čte jen přes
 * {@see HeldMemories}, takže platí hranice posluchače, a co už neplatí (`valid_until`), vynechá.
 * Co se vybaví u kterého subjektu, říkají moduly {@see RecallSubject}.
 *
 * U paměti společné firmě Bára ví i to, kdo jí to řekl (zakladatel 10. 11. 2026: „Ano, jménem“),
 * aby kolegovi mohla říct „to mi řekl Pavel“; když se to neví, nehádá, kdo z firmy to byl.
 * Paměť o řemeslníkovi slyší jen on sám a ví ji přímo od něj.
 *
 * TODO(#902): vybavení při dotyku člověka nebo zakázky (`about`).
 */
final readonly class Recollections
{
    /** Kolik nejnovějších věcí má Bára v hlavě pořád; zbytek najde hledáním. */
    public const int STANDING_LIMIT = 60;

    public function __construct(private RecallSubjects $subjects) {}

    /**
     * Co má Bára před posluchačem v hlavě pořád: nejvýš {@see STANDING_LIMIT} nejnovějších věcí
     * a počet zbylých. Čte ve firmě z `CompanyContext::run()` volajícího.
     */
    public function standing(MemoryAudience $audience, CarbonImmutable $at): Recollection
    {
        $parts = array_values(array_filter(array_map(
            fn (RecallSubject $subject): ?Builder => $subject->standing(HeldMemories::current($audience, $at), $audience),
            $this->subjects->all(),
        )));

        // Prázdná skupina podmínek by nezúžila nic: bez jediné části se nevybaví nic.
        if ($parts === []) {
            return new Recollection([], 0);
        }
        $standing = HeldMemories::current($audience, $at)->where(function (Builder $any) use ($parts): void {
            foreach ($parts as $part) {
                $any->orWhereIn('id', $part->select('id'));
            }
        });
        $total = $standing->count();
        $newest = $standing->orderByDesc('created_at')->orderByDesc('id')->limit(self::STANDING_LIMIT)->get();

        return new Recollection($this->recalled($newest), $total - $newest->count());
    }

    /**
     * @param  Collection<int, Memory>  $memories
     * @return list<Recalled>
     */
    private function recalled(Collection $memories): array
    {
        $authors = $this->authorNames($memories);

        return array_values($memories->map(fn (Memory $memory): Recalled => new Recalled(
            $memory->id,
            (string) $memory->text,
            $memory->origin->heardAs($memory->user_id === null, $authors[$memory->id] ?? null),
            $memory->created_at,
            $memory->valid_until,
        ))->all());
    }

    /**
     * Kdo Báře řekl paměti společné firmě: ID paměti => jméno člena, který ji zapsal sám nebo ji
     * Báře řekl. Paměť, o které se to neví, v seznamu chybí.
     *
     * TODO(#903): jméno dnes dostane každý posluchač; před zákazníkem se autor jmenovat nesmí.
     *
     * @param  Collection<int, Memory>  $memories
     * @return array<string, string>
     */
    private function authorNames(Collection $memories): array
    {
        $shared = $memories->filter(fn (Memory $memory): bool => $memory->user_id === null && $memory->invocation_id !== null);
        $authors = InvocationAuthors::users(array_values($shared->map(fn (Memory $memory): string => (string) $memory->invocation_id)->all()));
        $names = TradesmanProfile::accountNames(array_values(array_unique($authors)));

        $byMemory = [];
        foreach ($shared as $memory) {
            $name = $names[$authors[(string) $memory->invocation_id] ?? ''] ?? null;
            if ($name !== null) {
                $byMemory[$memory->id] = $name;
            }
        }

        return $byMemory;
    }
}
