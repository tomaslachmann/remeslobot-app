<?php

namespace App\Domain\Memories\Recall;

use App\Domain\Memories\Authors\MemoryAuthors;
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
 * U paměti společné firmě Bára ví i to, kdo jí to řekl ({@see MemoryAuthors}; zakladatel 10. 11. 2026: „Ano, jménem“),
 * aby kolegovi mohla říct „to mi řekl Pavel“; když se to neví, nehádá, kdo z firmy to byl.
 * Paměť o řemeslníkovi slyší jen on sám a ví ji přímo od něj. Stejně tak to, co jí pro celou
 * firmu řekl ten, s kým právě mluví: o člověku naproti si kolegyně nepíše poznámku ve třetí osobě.
 * Před zákazníkem se nikdo z firmy nejmenuje a o něm samém není potřeba říkat, o kom to je.
 */
final readonly class Recollections
{
    /** Kolik nejnovějších věcí má Bára v hlavě pořád; zbytek najde hledáním. */
    public const int STANDING_LIMIT = 60;

    /** Kolik nejnovějších věcí se Báře vybaví naráz, když na někoho nebo něco přijde řeč. */
    public const int TOUCH_LIMIT = 10;

    public function __construct(private RecallSubjects $subjects) {}

    /**
     * Co má Bára před posluchačem v hlavě pořád: nejvýš {@see STANDING_LIMIT} nejnovějších věcí
     * a počet zbylých. Čte ve firmě z `CompanyContext::run()` volajícího.
     */
    public function standing(MemoryAudience $audience, CarbonImmutable $at): Recollection
    {
        return $this->newest($audience, $at, array_map(
            fn (RecallSubject $subject): ?Builder => $subject->standing(HeldMemories::current($audience, $at), $audience),
            $this->subjects->all(),
        ), self::STANDING_LIMIT);
    }

    /**
     * Co se Báře před posluchačem vybaví, když přijde řeč na `$touched` (zakladatel 10. 11. 2026:
     * „Podle situace“): nejvýš {@see TOUCH_LIMIT} nejnovějších věcí za všechny dohromady a počet
     * zbylých. Co si v rozhovoru už vybavila (`$except`, ID pamětí), se jí nevybaví podruhé.
     * Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * @param  list<Touched>  $touched
     * @param  list<string>  $except
     */
    public function about(MemoryAudience $audience, CarbonImmutable $at, array $touched, array $except = []): Recollection
    {
        return $this->newest($audience, $at, array_map(
            fn (Touched $one): ?Builder => $this->subjects->find($one->subject->value)?->touchedBy(HeldMemories::current($audience, $at), $one->id),
            $touched,
        ), self::TOUCH_LIMIT, $except);
    }

    /**
     * Z toho, co se Báře už jednou vybavilo (`$ids`), to, co před posluchačem pořád drží, od
     * nejnovějšího: nic nového nepřibude a co mezitím zapomněla, už neřekne.
     *
     * @param  list<string>  $ids
     * @return list<Recalled>
     */
    public function stillHeld(MemoryAudience $audience, CarbonImmutable $at, array $ids): array
    {
        return $ids === [] ? [] : $this->recalled(self::newestFirst(HeldMemories::current($audience, $at)->whereIn('id', $ids))->get(), $audience);
    }

    /**
     * Týká se některá ze vzpomínek `$ids` peněz? Ptá se na to, co už před posluchačem zaznělo, proto i na vzpomínku, kterou
     * Bára mezitím přestala držet (kostra příznak drží dál). Text nevrací. Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * @param  list<string>  $ids
     */
    public function anyAboutMoney(array $ids): bool
    {
        return $ids !== [] && Memory::query()->whereKey($ids)->where('about_money', true)->exists();
    }

    /**
     * Nejvýš `$limit` nejnovějších pamětí z částí, které vybraly moduly subjektů, a počet zbylých.
     *
     * @param  array<array-key, Builder<Memory>|null>  $parts
     * @param  list<string>  $except
     */
    private function newest(MemoryAudience $audience, CarbonImmutable $at, array $parts, int $limit, array $except = []): Recollection
    {
        $parts = array_filter($parts);

        // Prázdná skupina podmínek by nezúžila nic: bez jediné části se nevybaví nic.
        if ($parts === []) {
            return new Recollection([], 0);
        }
        $recalled = HeldMemories::current($audience, $at)->whereNotIn('id', $except)->where(function (Builder $any) use ($parts): void {
            foreach ($parts as $part) {
                $any->orWhereIn('id', $part->select('id'));
            }
        });
        $total = $recalled->count();
        $newest = self::newestFirst($recalled)->limit($limit)->get();

        return new Recollection($this->recalled($newest, $audience), $total - $newest->count());
    }

    /**
     * @param  Builder<Memory>  $memories
     * @return Builder<Memory>
     */
    private static function newestFirst(Builder $memories): Builder
    {
        return $memories->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * @param  Collection<int, Memory>  $memories
     * @return list<Recalled>
     */
    private function recalled(Collection $memories, MemoryAudience $audience): array
    {
        // O kom nebo o čem paměť je, říká modul jejího subjektu; jádro člověka ani zakázku nezná.
        $memories->loadMissing(array_merge(...array_map(fn (RecallSubject $subject): array => $subject->namedFrom(), $this->subjects->all())));
        // Jméno zaměstnance do rozhovoru se zákazníkem nepatří; že to ví od firmy, věta o původu řekne.
        $authors = $audience->namesAuthors() ? MemoryAuthors::heardBy($memories, $audience->memberId) : [];

        return array_values($memories->map(function (Memory $memory) use ($audience, $authors): Recalled {
            $author = $authors[$memory->id] ?? null;
            // Co pro celou firmu řekl sám posluchač, ví Bára přímo od něj, ne „od někoho“ ani jeho jménem.
            $fromListener = $author['you'] ?? false;

            return new Recalled(
                $memory->id,
                (string) $memory->text,
                $memory->origin->heardAs($memory->user_id === null && ! $fromListener, $author['name'] ?? null),
                $memory->created_at,
                $memory->valid_until,
                // O zákazníkovi samém Bára před ním nepíše, o kom to je: jméno ví a číslo (člověk bez jména) v jeho kontextu nemá být.
                $audience->isAboutListener($memory->person_id) ? null : $this->subjects->nameOf($memory),
                $this->subjects->subjectOf($memory),
            );
        })->all());
    }
}
