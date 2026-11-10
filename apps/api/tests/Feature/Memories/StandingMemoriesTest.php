<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemoryOrigin;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Recalled;
use App\Domain\Memories\Recall\Recollection;
use App\Domain\Memories\Recall\Recollections;
use App\Domain\Memories\Recall\Subjects\None\UnboundRecall;
use App\Domain\Memories\Recall\Subjects\RecallSubject;
use App\Domain\Memories\Recall\Subjects\RecallSubjects;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Co má Bára v hlavě pořád (#901, návrh vybavování v #285; zakladatel 10. 11. 2026: „Podle
 * situace“): slovník a zvyky řemeslníka, se kterým mluví, a to, jak se ve firmě pracuje. Věci
 * o konkrétním zákazníkovi nebo zakázce se jí vybaví, až na ně přijde řeč (#902). U paměti
 * společné firmě ví, kdo jí to řekl („Ano, jménem“). Před zákazníkem má jen fakta o něm a jeho
 * zakázkách, kolegu nejmenuje (#903).
 */

/** Co má Bára před posluchačem v hlavě pořád; bez `$at` teď. */
function standingMemories(Company $company, MemoryAudience $audience, ?CarbonImmutable $at = null): Recollection
{
    return CompanyContext::run($company->id, fn () => app(Recollections::class)->standing($audience, $at ?? CarbonImmutable::now()));
}

/**
 * Co má Bára v hlavě pořád s jinými subjekty vybavování, než má aplikace.
 *
 * @param  list<RecallSubject>  $subjects
 */
function standingWith(Company $company, array $subjects, MemoryAudience $audience, ?CarbonImmutable $at = null): Recollection
{
    return CompanyContext::run($company->id, fn () => (new Recollections(new RecallSubjects($subjects)))->standing($audience, $at ?? CarbonImmutable::now()));
}

/**
 * Vybavené věty, jak jdou za sebou.
 *
 * @return list<string>
 */
function standingTexts(Recollection $recollection): array
{
    return array_map(fn (Recalled $recalled) => $recalled->text, $recollection->items);
}

it('řemeslník: Bára má v hlavě jeho zvyky a paměť bez vazby, od nejnovější; zvyky kolegy, lidi ani zakázky ne', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    $pavel = Proposals::tradesman($a);
    $svoboda = People::create($a, 'Petr Svoboda', '777123456');
    Memories::remember($a, 'Kolínko je přechodová lišta.', 'tradesman', $franta, 'vocabulary');
    Memories::remember($a, 'Pavel nebere hovory po páté.', 'tradesman', $pavel, 'preference');
    Memories::remember($a, 'U Svobodů zvonit dvakrát.', 'person', $svoboda);
    Memories::remember($a, 'Klíče jsou pod rohožkou.', 'job', Jobs::create($a, $svoboda));
    Memories::remember($a, 'Lepidlo bereme u Nováka.', kind: 'preference');
    Memories::remember($a, 'Franta má mezi 12 a 13 klid.', 'tradesman', $franta, 'preference');

    $forFranta = standingMemories($a, MemoryAudience::member($franta));

    expect(standingTexts($forFranta))->toBe(['Franta má mezi 12 a 13 klid.', 'Lepidlo bereme u Nováka.', 'Kolínko je přechodová lišta.'])
        ->and($forFranta->omitted)->toBe(0)
        ->and(standingTexts(standingMemories($a, MemoryAudience::member($pavel))))->toBe(['Lepidlo bereme u Nováka.', 'Pavel nebere hovory po páté.']);
});

it('před firmou bez člena jen paměť bez vazby; před neznámým zákazníkem ani před nikým Bára v hlavě nic nedrží', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    $svoboda = People::create($a, 'Petr Svoboda', '777123456');
    Memories::remember($a, 'Franta má mezi 12 a 13 klid.', 'tradesman', $franta);
    Memories::remember($a, 'U Svobodů zvonit dvakrát.', 'person', $svoboda);
    Memories::remember($a, 'Lepidlo bereme u Nováka.');

    expect(standingTexts(standingMemories($a, MemoryAudience::firm())))->toBe(['Lepidlo bereme u Nováka.'])
        // Skryté číslo: bez člověka nic, ani co Bára o někom ví.
        ->and(standingMemories($a, MemoryAudience::customer(null)))->toEqual(new Recollection([], 0))
        ->and(standingMemories($a, MemoryAudience::none()))->toEqual(new Recollection([], 0));
});

it('před zákazníkem má Bára v hlavě fakta o něm a jeho zakázkách, kolegu nejmenuje a o něm samém neříká, o kom to je', function () {
    $a = Companies::create('Hájek podlahy');
    $janasAccount = Companies::user();
    Companies::addMember($a, $janasAccount);
    $jana = Actor::tradesman($a->id, $janasAccount->id);
    // Člověk bez jména: Bára by ho jinak pojmenovala jeho číslem, a číslo v kontextu zákazníka není.
    $nameless = People::create($a, null, '777123456');
    $bathroom = Jobs::create($a, $nameless, 'Koupelna v patře');
    Memories::remember($a, 'Zvonit dvakrát.', 'person', $nameless, actor: $jana);
    Memories::remember($a, 'Klíče jsou pod rohožkou.', 'job', $bathroom, actor: $jana);
    Memories::remember($a, 'Platí hotově.', 'person', $nameless, origin: 'from_customer');
    Memories::remember($a, 'Asi má psa.', 'person', $nameless, origin: 'observed');
    Memories::remember($a, 'Ráno nevolat.', 'person', $nameless, 'preference');
    Memories::remember($a, 'Lepidlo bereme u Nováka.', actor: $jana);

    $standing = standingMemories($a, MemoryAudience::customer($nameless));
    $byText = array_column(array_map(fn (Recalled $recalled) => [$recalled->text, [$recalled->from, $recalled->about]], $standing->items), 1, 0);

    expect($byText)->toEqualCanonicalizing([
        'Zvonit dvakrát.' => ['řekl ti to někdo z firmy, ne ten, s kým teď mluvíš', null],
        'Klíče jsou pod rohožkou.' => ['řekl ti to někdo z firmy, ne ten, s kým teď mluvíš', 'Koupelna v patře'],
        'Platí hotově.' => ['řekl to zákazník, řemeslník potvrdil', null],
    ])
        ->and($standing->omitted)->toBe(0)
        // Člen firmy tu samou paměť v hlavě pořád nemá: vybaví se mu, až na zákazníka přijde řeč.
        ->and(standingTexts(standingMemories($a, MemoryAudience::member($janasAccount->id))))->toBe(['Lepidlo bereme u Nováka.']);
});

it('co Bára zapomněla, nahradila opravou nebo co už neplatí, v hlavě nemá; paměť s platností nese, dokdy platí', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    $now = CarbonImmutable::now();
    $friday = $now->addDays(3)->startOfSecond();
    Memories::forget($a, Memories::id(Memories::remember($a, 'Franta má kód od dílny 4521.', 'tradesman', $franta)));
    $old = Memories::id(Memories::remember($a, 'Lepidlo bereme u Nováka.'));
    Memories::remember($a, 'Lepidlo bereme u Dvořáka.', supersedes: $old);
    CompanyActions::run($a, new RememberMemory('tradesman', $franta, 'fact', 'Do pátku je Franta na horách.', 'said', validUntil: $friday->toIso8601String()));

    $before = standingMemories($a, MemoryAudience::member($franta), $now);

    expect(standingTexts($before))->toBe(['Do pátku je Franta na horách.', 'Lepidlo bereme u Dvořáka.'])
        ->and($before->items[0]->until?->equalTo($friday))->toBeTrue()
        ->and($before->items[1]->until)->toBeNull()
        ->and($before->items[0]->since->diffInSeconds($now, true))->toBeLessThan(60)
        ->and($before->items[1]->since->diffInSeconds($now, true))->toBeLessThan(60)
        // Platí jen před svým koncem: přesně v něm už ne.
        ->and(standingTexts(standingMemories($a, MemoryAudience::member($franta), $friday->subSecond())))->toHaveCount(2)
        ->and(standingTexts(standingMemories($a, MemoryAudience::member($franta), $friday)))->toBe(['Lepidlo bereme u Dvořáka.']);
});

it('platnost se měří okamžikem, ne hodinami na zdi: čas v pásmu firmy ani v jiném pásmu konec neposune', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    $friday = CarbonImmutable::now()->addDays(3)->startOfSecond();
    CompanyActions::run($a, new RememberMemory('tradesman', $franta, 'fact', 'Do pátku je Franta na horách.', 'said', validUntil: $friday->toIso8601String()));
    $heldAt = fn (CarbonImmutable $at): int => count(standingMemories($a, MemoryAudience::member($franta), $at)->items);

    // Půl hodiny před koncem ukazují hodiny v Praze i v Tokiu víc než konec v UTC; půl hodiny po něm v New Yorku míň.
    expect($heldAt($friday->subMinutes(30)->setTimezone('Europe/Prague')))->toBe(1)
        ->and($heldAt($friday->subMinutes(30)->setTimezone('Asia/Tokyo')))->toBe(1)
        ->and($heldAt($friday->addMinutes(30)->setTimezone('America/New_York')))->toBe(0)
        ->and($heldAt($friday->setTimezone('Europe/Prague')))->toBe(0);
});

it('nejnovější je, co vzniklo naposled; stejně staré věci mají pořadí vždy stejné', function () {
    $a = Companies::create('Hájek podlahy');
    $now = CarbonImmutable::now()->startOfSecond();
    CarbonImmutable::setTestNow($now);
    $sameMoment = array_map(fn (int $n) => Memories::id(Memories::remember($a, "Postup {$n}.")), [1, 2, 3]);
    // Zapsáno později, ale s dřívějším časem vzniku: pořadí zápisu ani ID o stáří nerozhoduje.
    CarbonImmutable::setTestNow($now->subDay());
    Memories::remember($a, 'Loni jsme brali lepidlo u Dvořáka.');
    CarbonImmutable::setTestNow();
    rsort($sameMoment);

    $standing = standingMemories($a, MemoryAudience::firm());

    expect(array_map(fn (Recalled $recalled) => $recalled->id, $standing->items))->toHaveCount(4)
        ->and(array_slice(array_map(fn (Recalled $recalled) => $recalled->id, $standing->items), 0, 3))->toBe($sameMoment)
        ->and(standingTexts($standing)[3])->toBe('Loni jsme brali lepidlo u Dvořáka.');
});

it('v hlavě je nejvýš 60 nejnovějších věcí a Bára ví, kolik dalších najde hledáním', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    foreach (range(1, 31) as $n) {
        Memories::remember($a, "Zvyk {$n}.", 'tradesman', $franta, 'preference');
        Memories::remember($a, "Postup {$n}.", kind: 'preference');
    }

    $standing = standingMemories($a, MemoryAudience::member($franta));

    expect($standing->items)->toHaveCount(Recollections::STANDING_LIMIT)
        ->and(Recollections::STANDING_LIMIT)->toBe(60)
        ->and($standing->omitted)->toBe(2)
        ->and(array_slice(standingTexts($standing), 0, 2))->toBe(['Postup 31.', 'Zvyk 31.'])
        // Nevešly se ty nejstarší.
        ->and(standingTexts($standing))->not->toContain('Zvyk 1.')->not->toContain('Postup 1.')->toContain('Zvyk 2.');
});

it('u paměti společné firmě Bára ví, od koho ji má, i když ji zapsala za něj; když se to neví, nehádá, a své zvyky ví přímo od řemeslníka', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    $janasAccount = Companies::user();
    Companies::addMember($a, $janasAccount);
    $jana = $janasAccount->id;
    Memories::remember($a, 'Lepidlo bereme u Nováka.', actor: Actor::tradesman($a->id, $jana));
    // Paměť zapsala Bára v rozhovoru s Janou: ví to od ní.
    Memories::remember($a, 'Faktury posíláme v pátek.', actor: Actor::assistantFor($a->id, $jana));
    Memories::remember($a, 'V zimě se venku nelepí.', origin: 'observed', actor: Actor::assistantFor($a->id, $jana));
    Memories::remember($a, 'Děláme hlavně koupelny.', origin: 'onboarding', actor: Actor::system($a->id));
    // Kdo to řekl, se neví (zapsal to někdo, kdo členem firmy není, a systém): Bára si nedomýšlí, že ten, s kým mluví.
    Memories::remember($a, 'Dodávka parkuje ve dvoře.');
    Memories::remember($a, 'Sklad je v Brně.', actor: Actor::system($a->id));
    Memories::remember($a, 'Franta má mezi 12 a 13 klid.', 'tradesman', $franta, actor: Actor::assistantFor($a->id, $franta));
    // Co pro celou firmu řekl ten, s kým Bára mluví, ví přímo od něj: sám ji zapsal, nebo ji zapsala za něj.
    Memories::remember($a, 'Dveře lakujeme dvakrát.', actor: Actor::tradesman($a->id, $franta));
    Memories::remember($a, 'Spáry děláme šedé.', actor: Actor::assistantFor($a->id, $franta));

    $from = array_column(array_map(fn (Recalled $recalled) => [$recalled->text, $recalled->from], standingMemories($a, MemoryAudience::member($franta))->items), 1, 0);

    expect($from)->toBe([
        'Spáry děláme šedé.' => 'řekl ti to přímo ten, s kým teď mluvíš',
        'Dveře lakujeme dvakrát.' => 'řekl ti to přímo ten, s kým teď mluvíš',
        'Franta má mezi 12 a 13 klid.' => 'řekl ti to přímo ten, s kým teď mluvíš',
        'Sklad je v Brně.' => 'řekl ti to někdo z firmy, ne ten, s kým teď mluvíš',
        'Dodávka parkuje ve dvoře.' => 'řekl ti to někdo z firmy, ne ten, s kým teď mluvíš',
        'Děláme hlavně koupelny.' => 'ze seznámení',
        'V zimě se venku nelepí.' => 'tvůj vlastní postřeh, nikdo ti to neřekl, neověřeno, řekni to jako domněnku',
        // Jméno v 1. pádě za dvojtečkou: věta nehádá rod ani pád.
        'Faktury posíláme v pátek.' => "neřekl ti to ten, s kým teď mluvíš, ale někdo jiný z firmy: {$janasAccount->name}",
        'Lepidlo bereme u Nováka.' => "neřekl ti to ten, s kým teď mluvíš, ale někdo jiný z firmy: {$janasAccount->name}",
    ])
        // Jana slyší své věty přímo od sebe; firma bez člena je slyší jejím jménem.
        ->and(array_column(array_map(fn (Recalled $recalled) => [$recalled->text, $recalled->from], standingMemories($a, MemoryAudience::member($jana))->items), 1, 0))->toMatchArray([
            'Faktury posíláme v pátek.' => 'řekl ti to přímo ten, s kým teď mluvíš',
            'Lepidlo bereme u Nováka.' => 'řekl ti to přímo ten, s kým teď mluvíš',
            'Dodávka parkuje ve dvoře.' => 'řekl ti to někdo z firmy, ne ten, s kým teď mluvíš',
        ])
        ->and(array_column(array_map(fn (Recalled $recalled) => [$recalled->text, $recalled->from], standingMemories($a, MemoryAudience::firm())->items), 1, 0))->toMatchArray([
            'Lepidlo bereme u Nováka.' => "neřekl ti to ten, s kým teď mluvíš, ale někdo jiný z firmy: {$janasAccount->name}",
        ]);
});

it('poznámka od zákazníka nese, že ji řemeslník potvrdil; co řemeslník řekl o sobě, ví Bára přímo od něj, i kdyby znala jméno', function () {
    expect(MemoryOrigin::FromCustomer->heardAs(true, null))->toBe('řekl to zákazník, řemeslník potvrdil')
        ->and(MemoryOrigin::FromCustomer->heardAs(true, 'Jana Hájková'))->toBe('řekl to zákazník, řemeslník potvrdil')
        ->and(MemoryOrigin::Said->heardAs(false, 'Jana Hájková'))->toBe('řekl ti to přímo ten, s kým teď mluvíš');
});

it('aplikace vybavuje paměť všech subjektů, moduly pod jménem subjektu paměti', function () {
    expect(app(RecallSubjects::class)->names())->toEqualCanonicalizing(array_column(MemorySubject::cases(), 'value'));
});

it('modul, který u subjektu v hlavě nic nedrží, ostatním nepřekáží; když nedrží nic žádný, nevybaví se nic', function () {
    $a = Companies::create('Hájek podlahy');
    Memories::remember($a, 'Lepidlo bereme u Nováka.');
    $nothing = new class implements RecallSubject
    {
        public function name(): string
        {
            return 'job';
        }

        public function standing(Builder $held, MemoryAudience $audience): ?Builder
        {
            return null;
        }

        public function touchedBy(Builder $held, string $id): null
        {
            return null;
        }

        public function named(Memory $memory): ?string
        {
            return null;
        }

        public function subjectId(Memory $memory): ?string
        {
            return null;
        }

        public function namedFrom(): array
        {
            return [];
        }
    };

    expect(standingTexts(standingWith($a, [$nothing, new UnboundRecall], MemoryAudience::firm())))->toBe(['Lepidlo bereme u Nováka.'])
        ->and(standingWith($a, [$nothing], MemoryAudience::firm()))->toEqual(new Recollection([], 0));
});

it('nový subjekt je jen modul: zaregistrovaný modul člověka se členovi vybaví vedle ostatních', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    Memories::remember($a, 'U Svobodů zvonit dvakrát.', 'person', People::create($a, 'Petr Svoboda', '777123456'));
    Memories::remember($a, 'Lepidlo bereme u Nováka.');
    $person = new class implements RecallSubject
    {
        public function name(): string
        {
            return 'person';
        }

        public function standing(Builder $held, MemoryAudience $audience): Builder
        {
            return $held->where('subject_type', 'person');
        }

        public function touchedBy(Builder $held, string $id): null
        {
            return null;
        }

        public function named(Memory $memory): ?string
        {
            return null;
        }

        public function subjectId(Memory $memory): ?string
        {
            return null;
        }

        public function namedFrom(): array
        {
            return [];
        }
    };

    $standing = standingWith($a, [new UnboundRecall, $person], MemoryAudience::member($franta));

    expect(standingTexts($standing))->toBe(['Lepidlo bereme u Nováka.', 'U Svobodů zvonit dvakrát.']);
});

it('modul, který hranici posluchače obejde a vrátí všechnu paměť, nikomu nevybaví víc, než smí slyšet', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    $pavel = Proposals::tradesman($a);
    $svoboda = People::create($a, 'Petr Svoboda', '777123456');
    Memories::remember($a, 'Franta má mezi 12 a 13 klid.', 'tradesman', $franta);
    Memories::remember($a, 'Pavel nebere hovory po páté.', 'tradesman', $pavel);
    Memories::remember($a, 'Svoboda: zvonit dvakrát.', 'person', $svoboda);
    Memories::remember($a, 'Svoboda: asi má psa.', 'person', $svoboda, origin: 'observed');
    Memories::remember($a, 'Malý: zvonek nefunguje.', 'person', People::create($a, 'Jan Malý', '602111222'));
    Memories::remember($a, 'Lepidlo bereme u Nováka.');
    Memories::forget($a, Memories::id(Memories::remember($a, 'Kód od dílny je 4521.')));
    $friday = CarbonImmutable::now()->addDays(3)->startOfSecond();
    CompanyActions::run($a, new RememberMemory('none', null, 'fact', 'Do pátku je dílna zavřená.', 'said', validUntil: $friday->toIso8601String()));
    $everything = new class implements RecallSubject
    {
        public function name(): string
        {
            return 'everything';
        }

        public function standing(Builder $held, MemoryAudience $audience): Builder
        {
            return Memory::query();
        }

        public function touchedBy(Builder $held, string $id): null
        {
            return null;
        }

        public function named(Memory $memory): ?string
        {
            return null;
        }

        public function subjectId(Memory $memory): ?string
        {
            return null;
        }

        public function namedFrom(): array
        {
            return [];
        }
    };
    $heard = fn (MemoryAudience $audience, ?CarbonImmutable $at = null): array => standingTexts(standingWith($a, [$everything], $audience, $at));

    expect($heard(MemoryAudience::member($franta)))->not->toContain('Pavel nebere hovory po páté.')->not->toContain('Kód od dílny je 4521.')->toContain('Franta má mezi 12 a 13 klid.')
        ->and($heard(MemoryAudience::firm()))->toBe(['Do pátku je dílna zavřená.', 'Lepidlo bereme u Nováka.', 'Malý: zvonek nefunguje.', 'Svoboda: asi má psa.', 'Svoboda: zvonit dvakrát.'])
        // Ani co už neplatí.
        ->and($heard(MemoryAudience::firm(), $friday))->toBe(['Lepidlo bereme u Nováka.', 'Malý: zvonek nefunguje.', 'Svoboda: asi má psa.', 'Svoboda: zvonit dvakrát.'])
        // Zákazník nedostane nic z firmy, o řemeslnících ani o jiných lidech: nejvýš potvrzená fakta o sobě.
        ->and($heard(MemoryAudience::customer($svoboda)))->toBe(['Svoboda: zvonit dvakrát.'])
        ->and($heard(MemoryAudience::customer(null)))->toBe([])
        ->and($heard(MemoryAudience::none()))->toBe([]);
});

it('paměť firmy B Bára v rozhovoru ve firmě A v hlavě nemá, ani u člena obou firem', function () {
    [$a, $b] = Companies::two();
    $member = Companies::memberOfBoth($a, $b)->id;
    Memories::remember($b, 'V dílně B má klid po obědě.', 'tradesman', $member);
    Memories::remember($b, 'Ve firmě B bereme lepidlo u Dvořáka.');
    Memories::remember($a, 'Lepidlo bereme u Nováka.');

    expect(standingTexts(standingMemories($a, MemoryAudience::member($member))))->toBe(['Lepidlo bereme u Nováka.'])
        ->and(standingTexts(standingMemories($b, MemoryAudience::member($member))))->toBe(['Ve firmě B bereme lepidlo u Dvořáka.', 'V dílně B má klid po obědě.']);
});

it('bez jediného subjektu vybavování se nevybaví nic, ne všechno', function () {
    $a = Companies::create('Hájek podlahy');
    Memories::remember($a, 'Lepidlo bereme u Nováka.');

    expect(standingWith($a, [], MemoryAudience::firm()))->toEqual(new Recollection([], 0));
});
