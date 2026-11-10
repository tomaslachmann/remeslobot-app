<?php

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\People\Actions\CreatePerson;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;

/*
 * Řádek záznamu podle adresy (#895), nad skutečnými druhy přes registr: na tom stojí odpověď na
 * hledání v šuplíku (#845). Pro řádek platí stejná pravidla čtení jako pro celý záznam.
 */

uses(CleanDatabase::class);

/** Řádek podle adresy ve firmě scény; nečte-li někdo jiný, pak Bára za řemeslníka scény. */
function recordRowAt(Appointments $scene, string $address, ?Actor $actor = null): ?RecordRow
{
    return CompanyContext::run($scene->company->id, fn () => app(RecordKinds::class)->row($address, $actor ?? $scene->assistantFor()));
}

/**
 * Scéna, kde řemeslník byl u zákazníka v daný den v 8:00, a ID té návštěvy; dnes je 10. 11. 2026,
 * když test neřekne jinak.
 *
 * @return array{Appointments, string}
 */
function recordRowVisited(string $day, ?Appointments $scene = null, string $today = '2026-11-10'): array
{
    test()->travelTo(Appointments::at($day.' 08:00')->subDays(7));
    $scene ??= Appointments::scene();
    $visit = $scene->agreed(Appointments::slot("{$day} 08:00"));
    test()->travelTo(Appointments::at("{$today} 10:00"));

    return [$scene, $visit];
}

it('návštěva má titulek zakázky, zákazníka s adresou v podtitulku a den v pásmu firmy; řádek podle adresy je řádek z výpisu', function () {
    [$scene, $visit] = recordRowVisited('2026-09-14');

    $row = recordRowAt($scene, "visits/{$visit}");
    $listed = CompanyContext::run($scene->company->id, fn () => app(RecordKinds::class)->list(app(RecordKinds::class)->query('visits'), $scene->assistantFor()))->items[0];

    expect($row?->title)->not->toBe('')
        ->and($row?->date?->setTimezone('Europe/Prague')->format('Y-m-d H:i'))->toBe('2026-09-14 08:00')
        ->and($row?->toArray())->toBe($listed->toArray());
});

it('datum návštěvy po místní půlnoci na Nový rok je v pásmu firmy', function () {
    test()->travelTo(Appointments::at('2026-12-20 10:00'));
    $scene = Appointments::scene();
    // Pátek 1. 1. 2027 v 0:30 v Praze je v UTC ještě 31. 12. 2026.
    $visit = $scene->agreed(Appointments::slot('2027-01-01 00:30'));
    test()->travelTo(Appointments::at('2027-06-01 10:00'));

    expect(recordRowAt($scene, "visits/{$visit}")?->date?->format('Y-m-d H:i'))->toBe('2027-01-01 00:30');
});

it('člověk má titulek ze jména nebo čísla, člověk bez jména i kontaktu popisek', function () {
    $scene = Appointments::scene();
    $named = People::create($scene->company, 'Jana Horáková', '+420731000444');
    $nobody = CompanyActions::string(People::run($scene->company, new CreatePerson)->data['person_id'] ?? null, 'Akce nevrátila ID člověka.');

    expect(recordRowAt($scene, "people/{$named}")?->title)->toBe('Jana Horáková')
        // Zákazník scény přišel z SMS a jméno nemá: ukazuje se číslem.
        ->and(recordRowAt($scene, "people/{$scene->customerId}")?->title)->toContain('777')
        ->and(recordRowAt($scene, "people/{$nobody}")?->title)->toBe('Člověk bez jména a kontaktu');
});

it('zakázka má titulek z názvu, paměť z textu', function () {
    $scene = Appointments::scene();
    $job = Jobs::create($scene->company, $scene->customerId, 'Kotel Dejvice');
    $memory = Memories::id(Memories::remember($scene->company, 'Zvonit dvakrát.', 'person', $scene->customerId));

    expect(recordRowAt($scene, "jobs/{$job}")?->title)->toBe('Kotel Dejvice')
        ->and(recordRowAt($scene, "memories/{$memory}")?->title)->toBe('Zvonit dvakrát.');
});

it('adresa záznamu cizí firmy řádek nevrátí, ani když je řemeslník členem obou firem', function () {
    [$a] = recordRowVisited('2026-09-14');
    // Firma B se stejným řemeslníkem: od firmy A ji dělí jen hranice firmy.
    $other = Appointments::scene(Companies::create('Novák instalace'), '777999888');
    Companies::addMember($other->company, (new User)->forceFill(['id' => $a->workerId]));
    [$b, $visit] = recordRowVisited('2026-09-15', new Appointments($other->company, $a->workerId, $other->customerId, $other->jobId));
    $memory = Memories::id(Memories::remember($b->company, 'Kotel má na půdě.', 'person', $b->customerId));

    foreach (["people/{$b->customerId}", "jobs/{$b->jobId}", "visits/{$visit}", "memories/{$memory}"] as $address) {
        expect(recordRowAt($a, $address))->toBeNull($address)
            ->and(recordRowAt($b, $address)?->address->toString())->toBe($address);
    }
});

it('řádek drží pravidla čtení: kolegova návštěva, paměť o kolegovi ani zapomenutá paměť řádek nemají', function () {
    [$scene, $mine] = recordRowVisited('2026-09-14');
    test()->travelTo(Appointments::at('2026-09-01 10:00'));
    $colleague = Companies::user();
    Companies::addMember($scene->company, $colleague);
    $theirs = (new Appointments($scene->company, $colleague->id, $scene->customerId, $scene->jobId))->agreed(Appointments::slot('2026-09-16 08:00'));
    test()->travelTo(Appointments::at('2026-11-10 10:00'));
    $asColleague = Actor::assistantFor($scene->company->id, $colleague->id);
    $aboutMe = Memories::id(Memories::remember($scene->company, 'Mezi 12 a 13 má klid.', 'tradesman', $scene->workerId, 'preference', actor: $scene->tradesman()));
    $forgotten = Memories::id(Memories::remember($scene->company, 'Zvonit dvakrát.', 'person', $scene->customerId));
    Memories::forget($scene->company, $forgotten);

    expect(recordRowAt($scene, "visits/{$mine}")?->date?->format('Y-m-d'))->toBe('2026-09-14')
        ->and(recordRowAt($scene, "visits/{$theirs}"))->toBeNull()
        ->and(recordRowAt($scene, "visits/{$theirs}", $asColleague)?->date?->format('Y-m-d'))->toBe('2026-09-16')
        ->and(recordRowAt($scene, "visits/{$mine}", $scene->system()))->toBeNull()
        ->and(recordRowAt($scene, "memories/{$aboutMe}")?->title)->toBe('Mezi 12 a 13 má klid.')
        ->and(recordRowAt($scene, "memories/{$aboutMe}", $asColleague))->toBeNull()
        ->and(recordRowAt($scene, "memories/{$forgotten}"))->toBeNull();
});
