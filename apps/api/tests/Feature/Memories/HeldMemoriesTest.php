<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Company\Company;
use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\MemoryAudience;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Posluchač paměti a jediná hranice čtení (#900, návrh vybavování v #285): co si Bára smí
 * vybavit, záleží na tom, před kým mluví. Zvyky řemeslníka slyší jen on sám (zakladatel
 * 10. 11. 2026: „Ano, jen on sám“), zákazník jen fakta o sobě, která řemeslník řekl nebo potvrdil
 * („Až po potvrzení“), a co Bára zapomněla, neslyší nikdo.
 */

/**
 * Co Bára drží a smí si vybavit před posluchačem ve firmě, jako seřazené texty.
 *
 * @return list<string>
 */
function heardBy(Company $company, MemoryAudience $audience): array
{
    return CompanyContext::run($company->id, fn () => HeldMemories::for($audience)->pluck('text')->sort()->values()->all());
}

/** Tah v režimu nad subjektem (místnost, rozhovor člena), jak ho dostane modul režimu. */
function turnHeardIn(Company $company, AssistantMode $mode, string $subjectId): AssistantTurn
{
    return new AssistantTurn((string) Str::uuid7(), $company->id, $mode, 'room', $subjectId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
}

/** Posluchač, kterého pro tah říká modul režimu z registru aplikace. */
function audienceOfMode(Company $company, AssistantMode $mode, string $subjectId): MemoryAudience
{
    return app(TurnModes::class)->of($mode)->memoryAudience(turnHeardIn($company, $mode, $subjectId));
}

it('člen slyší paměť firmy a své zvyky; kolega ani firma bez člena jeho zvyky ne', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    $pavel = Proposals::tradesman($a);
    $svoboda = People::create($a, 'Petr Svoboda', '777123456');
    Memories::remember($a, 'Franta má mezi 12 a 13 klid.', 'tradesman', $franta, 'preference');
    Memories::remember($a, 'Kolínko je přechodová lišta.', 'tradesman', $franta, 'vocabulary');
    Memories::remember($a, 'Pavel nebere hovory po páté.', 'tradesman', $pavel, 'preference');
    Memories::remember($a, 'U Svobodů zvonit dvakrát.', 'person', $svoboda);
    Memories::remember($a, 'Lepidlo bereme u Nováka.', kind: 'preference');
    $firm = ['Lepidlo bereme u Nováka.', 'U Svobodů zvonit dvakrát.'];

    expect(heardBy($a, MemoryAudience::member($franta)))->toBe(['Franta má mezi 12 a 13 klid.', 'Kolínko je přechodová lišta.', ...$firm])
        ->and(heardBy($a, MemoryAudience::member($pavel)))->toBe(['Lepidlo bereme u Nováka.', 'Pavel nebere hovory po páté.', 'U Svobodů zvonit dvakrát.'])
        ->and(heardBy($a, MemoryAudience::firm()))->toBe($firm)
        // Člen, o kterém Bára nic neví, cizí zvyky nedostane.
        ->and(heardBy($a, MemoryAudience::member((string) Str::uuid7())))->toBe($firm);
});

it('zákazník slyší jen fakta o sobě a svých zakázkách, která řemeslník řekl nebo potvrdil', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    $svoboda = People::create($a, 'Petr Svoboda', '777123456');
    $maly = People::create($a, 'Jan Malý', '602111222');
    $bathroom = Jobs::create($a, $svoboda, 'Koupelna Svoboda');
    $kitchen = Jobs::create($a, $maly, 'Kuchyň Malý');

    Memories::remember($a, 'Svoboda: zvonit dvakrát.', 'person', $svoboda);
    Memories::remember($a, 'Svoboda: klíče jsou pod rohožkou.', 'job', $bathroom, origin: 'from_customer');
    // O něm, ale ne fakt, nebo fakt, který řemeslník neřekl ani nepotvrdil.
    Memories::remember($a, 'Svoboda: ráno nevolat.', 'person', $svoboda, 'preference');
    Memories::remember($a, 'Svoboda: asi má psa.', 'person', $svoboda, origin: 'observed');
    Memories::remember($a, 'Svoboda: koupelna je v patře.', 'job', $bathroom, origin: 'onboarding');
    // O někom jiném, o řemeslníkovi a bez vazby.
    Memories::remember($a, 'Malý: zvonek nefunguje.', 'person', $maly);
    Memories::remember($a, 'Malý: klíče u sousedky.', 'job', $kitchen);
    Memories::remember($a, 'Franta má mezi 12 a 13 klid.', 'tradesman', $franta);
    Memories::remember($a, 'Lepidlo bereme u Nováka.');

    expect(heardBy($a, MemoryAudience::customer($svoboda)))->toBe(['Svoboda: klíče jsou pod rohožkou.', 'Svoboda: zvonit dvakrát.'])
        ->and(heardBy($a, MemoryAudience::customer($maly)))->toBe(['Malý: klíče u sousedky.', 'Malý: zvonek nefunguje.'])
        // Zákazník, o kterém se neví, kdo je (skryté číslo), a nikdo neslyší nic.
        ->and(heardBy($a, MemoryAudience::customer(null)))->toBe([])
        ->and(heardBy($a, MemoryAudience::none()))->toBe([]);
});

it('co Bára zapomněla nebo nahradila opravou, neslyší žádný posluchač', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    $svoboda = People::create($a, 'Petr Svoboda', '777123456');
    Memories::forget($a, Memories::id(Memories::remember($a, 'Svoboda má kód od branky 4521.', 'person', $svoboda)));
    $old = Memories::id(Memories::remember($a, 'Klíče jsou pod rohožkou.', 'person', $svoboda));
    Memories::remember($a, 'Klíče jsou u sousedky.', 'person', $svoboda, supersedes: $old);
    Memories::forget($a, Memories::id(Memories::remember($a, 'Franta má v pátek volno.', 'tradesman', $franta)));

    foreach ([MemoryAudience::member($franta), MemoryAudience::firm(), MemoryAudience::customer($svoboda)] as $audience) {
        expect(heardBy($a, $audience))->toBe(['Klíče jsou u sousedky.']);
    }
});

it('posluchač z firmy A paměť firmy B neslyší, ani když je členem obou nebo zná ID jejího zákazníka', function () {
    [$a, $b] = Companies::two();
    $member = Companies::memberOfBoth($a, $b)->id;
    $customerOfB = People::create($b, 'Jan Malý', '602111222');
    Memories::remember($b, 'V dílně B má klid po obědě.', 'tradesman', $member);
    Memories::remember($b, 'Malý: zvonek nefunguje.', 'person', $customerOfB);
    Memories::remember($a, 'Lepidlo bereme u Nováka.');

    expect(heardBy($a, MemoryAudience::member($member)))->toBe(['Lepidlo bereme u Nováka.'])
        ->and(heardBy($a, MemoryAudience::firm()))->toBe(['Lepidlo bereme u Nováka.'])
        ->and(heardBy($a, MemoryAudience::customer($customerOfB)))->toBe([])
        ->and(heardBy($b, MemoryAudience::member($member)))->toBe(['Malý: zvonek nefunguje.', 'V dílně B má klid po obědě.']);
});

it('posluchače říká režim tahu: řemeslník a hledání ze Šuplíku člen, zákazník zákazník místnosti, Hlídač firma a diktát nikdo', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    $pavel = Proposals::tradesman($a);
    $message = Rooms::sms($a, '777123456');
    $svoboda = (string) $message->senderPersonId;
    $hidden = Rooms::hiddenCall($a, 'hovor-1');
    Memories::remember($a, 'Franta má mezi 12 a 13 klid.', 'tradesman', $franta, 'preference');
    Memories::remember($a, 'Pavel nebere hovory po páté.', 'tradesman', $pavel, 'preference');
    Memories::remember($a, 'Svoboda: zvonit dvakrát.', 'person', $svoboda);
    Memories::remember($a, 'Svoboda: ráno nevolat.', 'person', $svoboda, 'preference');
    Memories::remember($a, 'Lepidlo bereme u Nováka.');
    $firm = ['Lepidlo bereme u Nováka.', 'Svoboda: ráno nevolat.', 'Svoboda: zvonit dvakrát.'];

    expect(heardBy($a, audienceOfMode($a, AssistantMode::Tradesman, $franta)))->toBe(['Franta má mezi 12 a 13 klid.', ...$firm])
        // Hledání ze Šuplíku je věc toho, kdo se ptá: Pavel dostane své zvyky, Frantovy ne.
        ->and(heardBy($a, audienceOfMode($a, AssistantMode::DrawerSearch, $pavel)))->toBe(['Lepidlo bereme u Nováka.', 'Pavel nebere hovory po páté.', 'Svoboda: ráno nevolat.', 'Svoboda: zvonit dvakrát.'])
        ->and(heardBy($a, audienceOfMode($a, AssistantMode::Customer, (string) $message->roomId)))->toBe(['Svoboda: zvonit dvakrát.'])
        // Místnost bez člověka (skryté číslo): Bára neví, s kým mluví, a nevybaví si nic.
        ->and(heardBy($a, audienceOfMode($a, AssistantMode::Customer, (string) $hidden->roomId)))->toBe([])
        ->and(heardBy($a, audienceOfMode($a, AssistantMode::Watcher, (string) Str::uuid7())))->toBe($firm)
        ->and(heardBy($a, audienceOfMode($a, AssistantMode::Dictation, (string) Str::uuid7())))->toBe([]);
});
