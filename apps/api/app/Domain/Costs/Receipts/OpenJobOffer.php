<?php

namespace App\Domain\Costs\Receipts;

use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\People\Person;

/**
 * Otevřené zakázky firmy, ze kterých se vybírá zakázka účtenky (#504, #1676), ve firmě z `CompanyContext::run()`.
 * Jediný zdroj nabídky pro oba směry: čtečku fotky ({@see self::placed()}, název a místo) i Báru ({@see self::named()},
 * název a jméno zákazníka, aby šla zakázka poznat i podle něj). Čtečka jméno zákazníka nedostává (minimalizace údajů,
 * review #1416 L4); přiřazuje model, kód jména nepáruje (ADR 0041).
 */
final readonly class OpenJobOffer
{
    /** Nejvýš tolik zakázek jde do nabídky. */
    private const int LIMIT = 30;

    public function __construct(private JobLookup $jobs) {}

    /**
     * Nabídka Báře s jedním dotazem na zákazníky; `customer_name` je `null`, když zákazník jméno nemá (jako v dossieru).
     *
     * @return list<array{id: string, title: string, customer_name: ?string}>
     */
    public function named(): array
    {
        $open = $this->jobs->open(self::LIMIT);
        if ($open === []) {
            return [];
        }
        $names = Person::query()->whereIn('id', array_unique(array_map(fn (Job $job) => $job->customer_person_id, $open)))->pluck('display_name', 'id');

        return array_map(function (Job $job) use ($names): array {
            $name = $names[$job->customer_person_id] ?? null;

            return ['id' => $job->id, 'title' => $job->title, 'customer_name' => is_string($name) ? $name : null];
        }, $open);
    }

    /** @return list<array{id: string, title: string, place: ?string}> */
    public function placed(): array
    {
        return array_map(fn (Job $job): array => ['id' => $job->id, 'title' => $job->title, 'place' => $job->job_site_address], $this->jobs->open(self::LIMIT));
    }
}
