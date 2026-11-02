<?php

use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\JobLookup;
use App\Domain\Jobs\JobStatus;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Firmy;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Čtení zakázek pro tah (#29): otevřené zakázky člověka, od nejstarší. Místnost se
 * k zakázce neváže sloupcem; tah ji dohledá podle člověka a kapitoly u zprávy.
 */

it('vrátí jen otevřené zakázky člověka, od nejstarší', function () {
    [$a] = Firmy::dve();
    $person = People::create($a, 'Jan Novák', '777123456');
    $other = People::create($a, 'Petr Svoboda', '602111222');

    $open = Jobs::create($a, $person, 'Otevřená');
    $closed = Jobs::create($a, $person, 'Dokončená');
    Jobs::run($a, new AdvanceJobStatus($closed, JobStatus::Completed));
    Jobs::create($a, $other, 'Cizí člověk');

    $jobs = CompanyContext::run($a->id, fn () => app(JobLookup::class)->forPerson($person));

    expect(array_map(fn ($job) => $job->id, $jobs))->toBe([$open])
        ->and($jobs[0]->status)->toBe(JobStatus::Enquiry);
});

it('neplatné ID člověka nic nevydá', function () {
    [$a] = Firmy::dve();

    expect(CompanyContext::run($a->id, fn () => app(JobLookup::class)->forPerson('neni-uuid')))->toBe([]);
});
