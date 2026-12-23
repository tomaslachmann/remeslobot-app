<?php

namespace App\Domain\Drawer\Records\Jobs;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\AppOnly;
use App\Domain\Jobs\Finances\JobMoney;
use LogicException;

/**
 * Peníze jedné stránky zakázek pro řádky výpisu (#1526): spočítají se naráz pro všechny, a to až když si první řádek
 * rozbalí aplikace. Čtení pro Báru ani čtení celé zakázky tak žádný dotaz na peníze nedělá.
 */
final class JobPageMoney
{
    /** @var array<string, JobMoney>|null */
    private ?array $money = null;

    /**
     * @param  Actor  $actor  vlastník firmy
     * @param  list<string>  $jobIds
     */
    public function __construct(private readonly Actor $actor, private readonly array $jobIds) {}

    /** Peníze zakázky `$jobId` ze stránky, jak je nese řádek ({@see JobMoney::toArray()}). */
    public function of(string $jobId): AppOnly
    {
        return AppOnly::later(fn (): array => $this->all()[$jobId]->toArray());
    }

    /** @return array<string, JobMoney> */
    private function all(): array
    {
        try {
            return $this->money ??= JobMoney::ofJobs($this->actor, $this->jobIds);
        } catch (Rejection $overflow) {
            // Rozbaluje se v obecném pohledu na řádek, kam odmítnutí nepatří; součet mimo `bigint` je chyba dat.
            throw new LogicException('Peníze zakázek se nevešly do součtu.', previous: $overflow);
        }
    }
}
