<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Company;

use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Company\Company;
use App\Domain\Steps\Steps;
use Carbon\CarbonImmutable;

/**
 * Co Bára dnes pro firmu udělala, navrhla a zahodila (#76, večerní uzávěrka a prázdný stav): kroky deníku celé
 * firmy za dnešek v jejím pásmu, sečtené podle druhu kroku a toho, čeho se týkal (příkaz, nebo nástroj). Kroky
 * složky firmy (`what_you_did`) jsou jen z tahů nad firmou; tohle je celý den napříč lidmi a zakázkami, ať uzávěrka
 * neříká počet od oka. Jen počty: o koho šlo, je v deníku. Jen složka firmy (`company_wide`).
 */
final readonly class DoneToday implements OpenItemSource
{
    public const string NAME = 'done_today';

    public function __construct(private Steps $steps) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        if (! isset($focus['company_wide'])) {
            return [];
        }
        $rows = $this->steps->on(Company::current()->timezone->localDate($now))
            ->reorder()
            ->selectRaw("kind, coalesce(deferred_command, result->>'tool') as what, count(*) as steps")
            ->groupByRaw('1, 2')
            ->orderByRaw('3 desc, 1, 2')
            ->limit($limit)
            ->toBase()
            ->get();

        return array_values($rows->map(function (object $row): array {
            $fields = (array) $row;

            return [
                'kind' => (string) $fields['kind'],
                ...(is_string($fields['what'] ?? null) ? ['what' => $fields['what']] : []),
                'count' => (int) $fields['steps'],
            ];
        })->all());
    }
}
