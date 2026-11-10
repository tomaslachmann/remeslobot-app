<?php

use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\JobStatus;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Recalled;
use App\Domain\Memories\Recall\Recollection;
use App\Domain\Memories\Recall\Recollections;
use App\Domain\Memories\Recall\Subjects\RecallSubject;
use App\Domain\Memories\Recall\Subjects\RecallSubjects;
use App\Domain\Memories\Recall\Touched;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Co se Báře vybaví, až přijde řeč na člověka nebo zakázku (#932, návrh vybavování v #285;
 * zakladatel 10. 11. 2026: „Podle situace“): s člověkem i jeho otevřené zakázky, se zakázkou
 * i její zákazník. Nejvýš deset nejnovějších věcí a počet zbylých.
 */

/**
 * Co se Báře před posluchačem vybaví, když přijde řeč na `$touched`; bez `$at` teď.
 *
 * @param  list<Touched>  $touched
 * @param  list<string>  $except
 */
function touchedMemories(Company $company, MemoryAudience $audience, array $touched, array $except = [], ?CarbonImmutable $at = null): Recollection
{
    return CompanyContext::run($company->id, fn () => app(Recollections::class)->about($audience, $at ?? CarbonImmutable::now(), $touched, $except));
}

/**
 * Vybavené věty s tím, o kom nebo o čem jsou, jak jdou za sebou.
 *
 * @return list<array{string, string|null}>
 */
function touchedTexts(Recollection $recollection): array
{
    return array_map(fn (Recalled $recalled) => [$recalled->text, $recalled->about], $recollection->items);
}

function touchedPerson(string $id): Touched
{
    return new Touched(MemorySubject::Person, $id);
}

function touchedJob(string $id): Touched
{
    return new Touched(MemorySubject::Job, $id);
}

it('přijde řeč na člověka: vybaví se, co Bára ví o něm a o jeho otevřených zakázkách, o hotových a o jiných lidech ne', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    $svoboda = People::create($a, 'Petr Svoboda', '777123456');
    $bathroom = Jobs::create($a, $svoboda, 'Koupelna Svoboda');
    $done = Jobs::create($a, $svoboda, 'Chodba Svoboda');
    Jobs::run($a, new AdvanceJobStatus($done, JobStatus::Completed));
    Memories::remember($a, 'U Svobodů zvonit dvakrát.', 'person', $svoboda);
    Memories::remember($a, 'V chodbě je dlažba po babičce.', 'job', $done);
    Memories::remember($a, 'Klíče jsou pod rohožkou.', 'job', $bathroom);
    Memories::remember($a, 'Malý má zlého psa.', 'person', People::create($a, 'Jan Malý', '602111222'));
    Memories::remember($a, 'Lepidlo bereme u Nováka.');
    Memories::remember($a, 'Franta má mezi 12 a 13 klid.', 'tradesman', $franta);

    $about = touchedMemories($a, MemoryAudience::member($franta), [touchedPerson($svoboda)]);

    expect(touchedTexts($about))->toBe([['Klíče jsou pod rohožkou.', 'Koupelna Svoboda'], ['U Svobodů zvonit dvakrát.', 'Petr Svoboda']])
        ->and($about->omitted)->toBe(0);
});

it('přijde řeč na zakázku: vybaví se, co Bára ví o ní a o jejím zákazníkovi, o jeho dalších zakázkách ne', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    $svoboda = People::create($a, 'Petr Svoboda', '777123456');
    $bathroom = Jobs::create($a, $svoboda, 'Koupelna Svoboda');
    Memories::remember($a, 'U Svobodů zvonit dvakrát.', 'person', $svoboda);
    Memories::remember($a, 'V kuchyni se nesmí vrtat.', 'job', Jobs::create($a, $svoboda, 'Kuchyně Svoboda'));
    Memories::remember($a, 'Klíče jsou pod rohožkou.', 'job', $bathroom);

    expect(touchedTexts(touchedMemories($a, MemoryAudience::member($franta), [touchedJob($bathroom)])))
        ->toBe([['Klíče jsou pod rohožkou.', 'Koupelna Svoboda'], ['U Svobodů zvonit dvakrát.', 'Petr Svoboda']])
        // Před firmou bez člena stejně: paměť o lidech a zakázkách je společná firmě.
        ->and(touchedTexts(touchedMemories($a, MemoryAudience::firm(), [touchedJob($bathroom)])))->toHaveCount(2);
});

it('člověk bez jména se pozná podle čísla; řeč na víc lidí a zakázek naráz dá každou věc jednou', function () {
    $a = Companies::create('Hájek podlahy');
    $unnamed = People::create($a, null, '777123456');
    $bathroom = Jobs::create($a, $unnamed, 'Koupelna');
    Memories::remember($a, 'Volat až po páté.', 'person', $unnamed);
    Memories::remember($a, 'Klíče jsou pod rohožkou.', 'job', $bathroom);

    $about = touchedMemories($a, MemoryAudience::firm(), [touchedPerson($unnamed), touchedJob($bathroom)]);

    expect(touchedTexts($about))->toHaveCount(2)
        ->and($about->items[0]->about)->toBe('Koupelna')
        ->and($about->items[1]->about)->toContain('777');
});

it('vybaví se nejvýš deset nejnovějších věcí a Bára ví, kolik dalších k tomu má; co už jednou zaznělo, se nevybaví podruhé', function () {
    $a = Companies::create('Hájek podlahy');
    $svoboda = People::create($a, 'Petr Svoboda', '777123456');
    $ids = array_map(fn (int $n) => Memories::id(Memories::remember($a, "Svoboda {$n}.", 'person', $svoboda)), range(1, 13));

    $about = touchedMemories($a, MemoryAudience::firm(), [touchedPerson($svoboda)]);
    $rest = touchedMemories($a, MemoryAudience::firm(), [touchedPerson($svoboda)], array_map(fn (Recalled $recalled) => $recalled->id, $about->items));

    expect(Recollections::TOUCH_LIMIT)->toBe(10)
        ->and($about->items)->toHaveCount(10)
        ->and($about->omitted)->toBe(3)
        ->and($about->items[0]->text)->toBe('Svoboda 13.')
        ->and(array_column(touchedTexts($rest), 0))->toBe(['Svoboda 3.', 'Svoboda 2.', 'Svoboda 1.'])
        ->and($rest->omitted)->toBe(0)
        ->and(touchedMemories($a, MemoryAudience::firm(), [touchedPerson($svoboda)], $ids))->toEqual(new Recollection([], 0));
});

it('o kom nebo o čem paměti jsou, zjistí Bára naráz: víc pamětí o témž člověku a zakázce nestojí víc dotazů', function () {
    $a = Companies::create('Hájek podlahy');
    $svoboda = People::create($a, 'Petr Svoboda', '777123456');
    $bathroom = Jobs::create($a, $svoboda, 'Koupelna Svoboda');
    $remember = function (int $n) use ($a, $svoboda, $bathroom): void {
        Memories::remember($a, "Svoboda {$n}.", 'person', $svoboda);
        Memories::remember($a, "Koupelna {$n}.", 'job', $bathroom);
    };
    $queries = function () use ($a, $svoboda): array {
        $count = 0;
        $counting = true;
        DB::listen(function () use (&$count, &$counting): void {
            $count += $counting ? 1 : 0;
        });
        $about = touchedMemories($a, MemoryAudience::firm(), [touchedPerson($svoboda)]);
        $counting = false;

        return [$count, count($about->items)];
    };

    $remember(1);
    [$few, $two] = $queries();
    array_map($remember, range(2, 5));
    [$many, $ten] = $queries();

    expect([$two, $ten])->toBe([2, 10])
        ->and($many)->toBe($few);
});

it('zapomenuté, nahrazené opravou ani prošlé se nevybaví', function () {
    $a = Companies::create('Hájek podlahy');
    $svoboda = People::create($a, 'Petr Svoboda', '777123456');
    $friday = CarbonImmutable::now()->addDays(3)->startOfSecond();
    Memories::forget($a, Memories::id(Memories::remember($a, 'Kód od branky je 4521.', 'person', $svoboda)));
    $old = Memories::id(Memories::remember($a, 'Klíče jsou pod rohožkou.', 'person', $svoboda));
    Memories::remember($a, 'Klíče jsou u sousedky.', 'person', $svoboda, supersedes: $old);
    CompanyActions::run($a, new RememberMemory('person', $svoboda, 'fact', 'Do pátku je na horách.', 'said', validUntil: $friday->toIso8601String()));
    $texts = fn (CarbonImmutable $at): array => array_column(touchedTexts(touchedMemories($a, MemoryAudience::firm(), [touchedPerson($svoboda)], at: $at)), 0);

    expect($texts($friday->subSecond()))->toBe(['Do pátku je na horách.', 'Klíče jsou u sousedky.'])
        ->and($texts($friday))->toBe(['Klíče jsou u sousedky.']);
});

it('hranice posluchače platí i při dotyku: zákazník slyší jen potvrzená fakta o sobě, nikdo nic, a zlý modul hranici nerozšíří', function () {
    $a = Companies::create('Hájek podlahy');
    $franta = Proposals::tradesman($a);
    $pavel = Proposals::tradesman($a);
    $svoboda = People::create($a, 'Petr Svoboda', '777123456');
    Memories::remember($a, 'U Svobodů zvonit dvakrát.', 'person', $svoboda);
    Memories::remember($a, 'Svoboda asi má psa.', 'person', $svoboda, origin: 'observed');
    Memories::remember($a, 'Pavel nebere hovory po páté.', 'tradesman', $pavel);
    $everything = new class implements RecallSubject
    {
        public function name(): string
        {
            return MemorySubject::Person->value;
        }

        public function standing(Builder $held, MemoryAudience $audience): null
        {
            return null;
        }

        public function touchedBy(Builder $held, string $id): Builder
        {
            return Memory::query();
        }

        public function named(Memory $memory): ?string
        {
            return 'podle modulu';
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
    $heard = fn (MemoryAudience $audience): array => array_column(touchedTexts(CompanyContext::run($a->id, fn () => (new Recollections(new RecallSubjects([$everything])))
        ->about($audience, CarbonImmutable::now(), [touchedPerson($svoboda)]))), 0);

    expect(array_column(touchedTexts(touchedMemories($a, MemoryAudience::customer($svoboda), [touchedPerson($svoboda)])), 0))->toBe(['U Svobodů zvonit dvakrát.'])
        ->and(touchedMemories($a, MemoryAudience::none(), [touchedPerson($svoboda)]))->toEqual(new Recollection([], 0))
        ->and($heard(MemoryAudience::member($franta)))->toBe(['Svoboda asi má psa.', 'U Svobodů zvonit dvakrát.'])
        ->and($heard(MemoryAudience::customer($svoboda)))->toBe(['U Svobodů zvonit dvakrát.'])
        ->and($heard(MemoryAudience::none()))->toBe([])
        // O kom paměť je, říká modul jejího subjektu, ne jádro vybavování.
        ->and(array_column(touchedTexts(CompanyContext::run($a->id, fn () => (new Recollections(new RecallSubjects([$everything])))
            ->about(MemoryAudience::firm(), CarbonImmutable::now(), [touchedPerson($svoboda)]))), 1))->toBe(['podle modulu', 'podle modulu']);
});

it('řeč na řemeslníka, na nic, na někoho, kdo ve firmě není, nebo na subjekt bez modulu nevybaví nic', function () {
    [$a, $b] = Companies::two();
    $franta = Proposals::tradesman($a);
    $foreign = People::create($b, 'Petr Svoboda', '777123456');
    Memories::remember($b, 'U Svobodů zvonit dvakrát.', 'person', $foreign);
    Memories::remember($a, 'Franta má mezi 12 a 13 klid.', 'tradesman', $franta);
    Memories::remember($a, 'Lepidlo bereme u Nováka.');
    $nothing = new Recollection([], 0);

    expect(touchedMemories($a, MemoryAudience::member($franta), [new Touched(MemorySubject::Tradesman, $franta)]))->toEqual($nothing)
        ->and(touchedMemories($a, MemoryAudience::member($franta), []))->toEqual($nothing)
        ->and(touchedMemories($a, MemoryAudience::member($franta), [touchedPerson($foreign), touchedJob((string) Str::uuid7())]))->toEqual($nothing)
        ->and(CompanyContext::run($a->id, fn () => (new Recollections(new RecallSubjects([])))->about(MemoryAudience::member($franta), CarbonImmutable::now(), [touchedPerson($foreign)])))->toEqual($nothing)
        ->and(fn () => new Touched(MemorySubject::Person, 'svoboda'))->toThrow(InvalidArgumentException::class);
});

it('co se už jednou vybavilo, Bára zopakuje jen to, co pořád drží: nic nového, zapomenuté ne', function () {
    $a = Companies::create('Hájek podlahy');
    $svoboda = People::create($a, 'Petr Svoboda', '777123456');
    $bell = Memories::id(Memories::remember($a, 'U Svobodů zvonit dvakrát.', 'person', $svoboda));
    $code = Memories::id(Memories::remember($a, 'Kód od branky je 4521.', 'person', $svoboda));
    $keys = Memories::id(Memories::remember($a, 'Klíče jsou pod rohožkou.', 'person', $svoboda));
    Memories::remember($a, 'Svoboda platí hotově.', 'person', $svoboda);
    Memories::forget($a, $code);
    $again = fn (MemoryAudience $audience, array $ids): array => array_map(
        fn (Recalled $recalled) => [$recalled->text, $recalled->about],
        CompanyContext::run($a->id, fn () => app(Recollections::class)->stillHeld($audience, CarbonImmutable::now(), $ids)),
    );

    expect($again(MemoryAudience::firm(), [$bell, $code, $keys]))->toBe([['Klíče jsou pod rohožkou.', 'Petr Svoboda'], ['U Svobodů zvonit dvakrát.', 'Petr Svoboda']])
        ->and($again(MemoryAudience::firm(), []))->toBe([])
        ->and($again(MemoryAudience::none(), [$bell]))->toBe([]);
});
