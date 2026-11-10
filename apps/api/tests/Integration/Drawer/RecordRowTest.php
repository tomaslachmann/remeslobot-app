<?php

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\People\Names\NameCase;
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
 * Řádek záznamu podle adresy a co záznam dosazuje do věty Báry (#895), nad skutečnými druhy přes
 * registr: na tom stojí odpověď na hledání v šuplíku (#845). Člověk dosadí jméno v pádě, který
 * Bára uvede, návštěva datum, zakázka název; paměť do věty nedosazuje nic a jde jen pod ni (#845).
 * Pro řádek platí stejná pravidla čtení jako pro celý záznam.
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

it('návštěva dosadí datum: letošní bez roku, z jiného roku s rokem, a pád na něm nic nemění', function (string $day, string $today, string $spoken) {
    [$scene, $visit] = recordRowVisited($day, today: $today);

    $row = recordRowAt($scene, "visits/{$visit}");
    $listed = CompanyContext::run($scene->company->id, fn () => app(RecordKinds::class)->list(app(RecordKinds::class)->query('visits'), $scene->assistantFor()))->items[0];

    expect($row?->mention->in())->toBe($spoken)
        ->and($row?->mention->in(NameCase::Genitive))->toBe($spoken)
        ->and($row?->toArray())->toBe($listed->toArray())
        ->and($listed->mention->in())->toBe($spoken);
})->with([
    'letos' => ['2026-09-14', '2026-11-10', '14. 9.'],
    'loni' => ['2026-12-14', '2027-01-12', '14. 12. 2026'],
]);

it('rok návštěvy je z pásma firmy: návštěva po místní půlnoci na Nový rok je letošní', function () {
    test()->travelTo(Appointments::at('2026-12-20 10:00'));
    $scene = Appointments::scene();
    // Pátek 1. 1. 2027 v 0:30 v Praze je v UTC ještě 31. 12. 2026.
    $visit = $scene->agreed(Appointments::slot('2027-01-01 00:30'));
    test()->travelTo(Appointments::at('2027-06-01 10:00'));

    expect(recordRowAt($scene, "visits/{$visit}")?->mention->in())->toBe('1. 1.');
});

it('člověk dosadí krátké jméno v pádě, který Bára uvede; bez tvarů to, čím se ukazuje', function () {
    $scene = Appointments::scene();
    $named = People::create($scene->company, 'Jana Horáková', '+420731000444');
    People::run($scene->company, new RecordPersonNameForms($named, ['short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou']));
    $plain = People::create($scene->company, 'Petr Malý', '+420731000555');

    $withForms = recordRowAt($scene, "people/{$named}");
    $withoutForms = recordRowAt($scene, "people/{$plain}");
    // Zákazník scény přišel z SMS a jméno nemá: ukazuje se číslem.
    $unnamed = recordRowAt($scene, "people/{$scene->customerId}");

    expect($withForms?->title)->toBe('Jana Horáková')
        ->and($withForms?->mention->in())->toBe('Horáková')
        ->and($withForms?->mention->in(NameCase::Genitive))->toBe('Horákové')
        ->and($withForms?->mention->in(NameCase::Dative))->toBe('Horákové')
        ->and($withForms?->mention->in(NameCase::Accusative))->toBe('Horákovou')
        ->and($withForms?->mention->in(NameCase::Instrumental))->toBe('Horákovou')
        ->and($withoutForms?->mention->in())->toBe('Petr Malý')
        ->and($withoutForms?->mention->in(NameCase::Genitive))->toBe('Petr Malý')
        ->and($unnamed?->mention->in(NameCase::Dative))->toBe($unnamed?->title)
        ->and($unnamed?->title)->toContain('777');
});

it('člověk bez jména i kontaktu se do věty dosadí slovy, ne popiskem řádku', function () {
    $scene = Appointments::scene();
    $nobody = CompanyActions::string(People::run($scene->company, new CreatePerson)->data['person_id'] ?? null, 'Akce nevrátila ID člověka.');

    $row = recordRowAt($scene, "people/{$nobody}");

    expect($row?->title)->toBe('Člověk bez jména a kontaktu')
        ->and($row?->mention->in())->toBe('člověk bez jména')
        ->and($row?->mention->in(NameCase::Genitive))->toBe('člověka bez jména')
        ->and($row?->mention->in(NameCase::Dative))->toBe('člověku bez jména')
        ->and($row?->mention->in(NameCase::Accusative))->toBe('člověka bez jména')
        ->and($row?->mention->in(NameCase::Instrumental))->toBe('člověkem bez jména');
});

it('zakázka dosadí název; paměť do věty nedosazuje nic, je celá v řádku pod ní', function () {
    $scene = Appointments::scene();
    $job = Jobs::create($scene->company, $scene->customerId, 'Kotel Dejvice');
    $memory = Memories::id(Memories::remember($scene->company, 'Zvonit dvakrát.', 'person', $scene->customerId));

    expect(recordRowAt($scene, "jobs/{$job}")?->mention->in(NameCase::Genitive))->toBe('Kotel Dejvice')
        ->and(recordRowAt($scene, "jobs/{$job}")?->title)->toBe('Kotel Dejvice')
        ->and(recordRowAt($scene, "memories/{$memory}")?->mention->in())->toBeNull()
        ->and(recordRowAt($scene, "memories/{$memory}")?->mention->in(NameCase::Genitive))->toBeNull()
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

    expect(recordRowAt($scene, "visits/{$mine}")?->mention->in())->toBe('14. 9.')
        ->and(recordRowAt($scene, "visits/{$theirs}"))->toBeNull()
        ->and(recordRowAt($scene, "visits/{$theirs}", $asColleague)?->mention->in())->toBe('16. 9.')
        ->and(recordRowAt($scene, "visits/{$mine}", $scene->system()))->toBeNull()
        ->and(recordRowAt($scene, "memories/{$aboutMe}")?->title)->toBe('Mezi 12 a 13 má klid.')
        ->and(recordRowAt($scene, "memories/{$aboutMe}", $asColleague))->toBeNull()
        ->and(recordRowAt($scene, "memories/{$forgotten}"))->toBeNull();
});
