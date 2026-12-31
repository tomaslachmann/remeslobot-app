<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Company\Company;
use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Recalled;
use App\Domain\Memories\Recall\Recollections;
use App\Domain\Memories\Recall\Touched;
use App\Domain\Users\AccessTokens;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Scheduling\ActivityRuns;
use Tests\Support\Users\SignIns;

/*
 * Paměť o penězích (#975; zakladatel 10. 11. 2026: „Peníze v paměti jen majiteli (Recommended)“).
 * Že se paměť týká peněz, řekne model při zápisu; kód ji pak dá jen vlastníkovi firmy, stejně
 * jako finance jinde (#846). Člen bez role vlastníka ji nedostane nikde: ve vybavování, v Šuplíku,
 * k zapomenutí ani v týdenním shrnutí. Zákazník, Hlídač a diktát nikdy. Paměť bez příznaku se
 * chová jako dřív.
 */

const MONEY_DEBT = 'Novák dluží 12 400 Kč.';

const MONEY_DEPOSIT = 'Záloha na koupelnu Novák je 20 000 Kč.';

const MONEY_PRICE = 'Lepidlo nás stojí 380 Kč za pytel.';

const PLAIN_BELL = 'U Nováků zvonit dvakrát.';

const PLAIN_GLUE = 'Lepidlo bereme u Dvořáka.';

/**
 * Firma s vlastníkem, členem bez role vlastníka a zákazníkem Novákem se zakázkou, a paměti
 * o Novákovi, o zakázce i bez vazby: s penězi i bez nich.
 *
 * @return array{firm: Company, owner: string, member: string, novak: string, job: string}
 */
function moneyFirm(): array
{
    $firm = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($firm);
    $member = Companies::user();
    Companies::addMember($firm, $member, 'member');
    $novak = People::create($firm, 'Jan Novák', '777123456');
    $job = Jobs::create($firm, $novak, 'Koupelna Novák');

    Memories::remember($firm, MONEY_DEBT, 'person', $novak, aboutMoney: true);
    Memories::remember($firm, MONEY_DEPOSIT, 'job', $job, origin: 'from_customer', aboutMoney: true);
    Memories::remember($firm, MONEY_PRICE, aboutMoney: true);
    Memories::remember($firm, PLAIN_BELL, 'person', $novak);
    Memories::remember($firm, PLAIN_GLUE, kind: 'preference');

    return ['firm' => $firm, 'owner' => $owner, 'member' => $member->id, 'novak' => $novak, 'job' => $job];
}

/** @return list<string> */
function moneyHeard(Company $firm, MemoryAudience $audience): array
{
    return CompanyContext::run($firm->id, fn () => HeldMemories::for($audience)->pluck('text')->sort()->values()->all());
}

/**
 * @param  list<Recalled>  $recalled
 * @return list<string>
 */
function moneyRecalled(array $recalled): array
{
    return array_map(fn (Recalled $one) => $one->text, $recalled);
}

/** Posluchač, kterého pro tah říká modul režimu z registru aplikace. */
function moneyAudienceOf(Company $firm, AssistantMode $mode, string $subjectId): MemoryAudience
{
    $turn = new AssistantTurn((string) Str::uuid7(), $firm->id, $mode, 'room', $subjectId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    return app(TurnModes::class)->of($mode)->memoryAudience($turn);
}

/** Člen firmy přihlášeného vlastníka testu, bez role vlastníka a s vlastním přihlášením: [ID, token]. */
function moneyColleague(mixed $test): array
{
    $token = SignIns::newUser($test);
    $colleague = new User;
    $colleague->id = (string) app(AccessTokens::class)->userId($token);
    Companies::addMember($test->firm, $colleague, 'member');

    return [$colleague->id, $token];
}

/** @return list<string> */
function moneyDrawerTexts(mixed $test, string $token): array
{
    return array_column($test->withToken($token)->getJson("/api/companies/{$test->firm->id}/drawer/records?kind=memories")->assertOk()->json('items'), 'title');
}

it('paměť o penězích slyší jen vlastník; člen, firma bez člena, zákazník ani nikdo ne', function () {
    ['firm' => $firm, 'owner' => $owner, 'member' => $member, 'novak' => $novak] = moneyFirm();

    expect(moneyHeard($firm, MemoryAudience::member($owner)))->toEqualCanonicalizing([MONEY_DEBT, MONEY_DEPOSIT, MONEY_PRICE, PLAIN_BELL, PLAIN_GLUE])
        ->and(moneyHeard($firm, MemoryAudience::member($member)))->toBe([PLAIN_GLUE, PLAIN_BELL])
        ->and(moneyHeard($firm, MemoryAudience::firm()))->toBe([PLAIN_GLUE, PLAIN_BELL])
        // Záloha je fakt o jeho zakázce a potvrzený: bez příznaku by ji zákazník slyšel.
        ->and(moneyHeard($firm, MemoryAudience::customer($novak)))->toBe([PLAIN_BELL])
        ->and(moneyHeard($firm, MemoryAudience::member((string) Str::uuid7())))->toBe([PLAIN_GLUE, PLAIN_BELL])
        ->and(moneyHeard($firm, MemoryAudience::none()))->toBe([]);
});

it('paměť bez příznaku slyší každý jako dřív: člen stejně jako vlastník, zákazník fakta o sobě', function () {
    $firm = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($firm);
    $member = Companies::user();
    Companies::addMember($firm, $member, 'member');
    $novak = People::create($firm, 'Jan Novák', '777123456');
    Memories::remember($firm, PLAIN_BELL, 'person', $novak);
    Memories::remember($firm, PLAIN_GLUE, kind: 'preference');

    expect(moneyHeard($firm, MemoryAudience::member($member->id)))->toBe([PLAIN_GLUE, PLAIN_BELL])
        ->and(moneyHeard($firm, MemoryAudience::member($owner)))->toBe([PLAIN_GLUE, PLAIN_BELL])
        ->and(moneyHeard($firm, MemoryAudience::firm()))->toBe([PLAIN_GLUE, PLAIN_BELL])
        ->and(moneyHeard($firm, MemoryAudience::customer($novak)))->toBe([PLAIN_BELL])
        ->and(Memories::stored($firm, Memories::id(Memories::remember($firm, 'Bez příznaku.')))['about_money'])->toBeFalse();
});

it('ve vybavování má Bára paměť o penězích jen před vlastníkem, stálou i při dotyku', function () {
    ['firm' => $firm, 'owner' => $owner, 'member' => $member, 'novak' => $novak, 'job' => $job] = moneyFirm();
    $recall = app(Recollections::class);
    $now = CarbonImmutable::now();
    $touched = [new Touched(MemorySubject::Person, $novak), new Touched(MemorySubject::Job, $job)];
    [$ownerStanding, $memberStanding, $ownerTouched, $memberTouched] = CompanyContext::run($firm->id, fn () => [
        $recall->standing(MemoryAudience::member($owner), $now), $recall->standing(MemoryAudience::member($member), $now),
        $recall->about(MemoryAudience::member($owner), $now, $touched), $recall->about(MemoryAudience::member($member), $now, $touched),
    ]);
    $ids = array_map(fn (Recalled $recalled) => $recalled->id, [...$ownerStanding->items, ...$ownerTouched->items]);

    expect(moneyRecalled($ownerStanding->items))->toBe([PLAIN_GLUE, MONEY_PRICE])
        ->and(moneyRecalled($memberStanding->items))->toBe([PLAIN_GLUE])
        // Ani jako počet toho, co se nevešlo: o penězích člen neví vůbec.
        ->and($memberStanding->omitted)->toBe(0)
        ->and(moneyRecalled($ownerTouched->items))->toBe([PLAIN_BELL, MONEY_DEPOSIT, MONEY_DEBT])
        ->and(moneyRecalled($memberTouched->items))->toBe([PLAIN_BELL])
        // Co se vybavilo vlastníkovi, se členovi nevybaví ani podle ID.
        ->and(moneyRecalled(CompanyContext::run($firm->id, fn () => $recall->stillHeld(MemoryAudience::member($member), $now, $ids))))->toBe([PLAIN_GLUE, PLAIN_BELL]);
});

it('posluchač z režimu tahu: peníze jen v rozhovoru a hledání vlastníka, ne u člena, zákazníka, Hlídače ani diktátu', function () {
    ['firm' => $firm, 'owner' => $owner, 'member' => $member] = moneyFirm();
    $room = Rooms::sms($firm, '777123456');
    $plain = [PLAIN_GLUE, PLAIN_BELL];

    expect(moneyHeard($firm, moneyAudienceOf($firm, AssistantMode::Tradesman, $owner)))->toContain(MONEY_DEBT, MONEY_DEPOSIT, MONEY_PRICE)
        ->and(moneyHeard($firm, moneyAudienceOf($firm, AssistantMode::DrawerSearch, $owner)))->toContain(MONEY_DEBT, MONEY_DEPOSIT, MONEY_PRICE)
        ->and(moneyHeard($firm, moneyAudienceOf($firm, AssistantMode::Tradesman, $member)))->toBe($plain)
        ->and(moneyHeard($firm, moneyAudienceOf($firm, AssistantMode::DrawerSearch, $member)))->toBe($plain)
        ->and(moneyHeard($firm, moneyAudienceOf($firm, AssistantMode::Customer, (string) $room->roomId)))->toBe([PLAIN_BELL])
        ->and(moneyHeard($firm, moneyAudienceOf($firm, AssistantMode::Watcher, (string) Str::uuid7())))->toBe($plain)
        ->and(moneyHeard($firm, moneyAudienceOf($firm, AssistantMode::Dictation, (string) Str::uuid7())))->toBe([]);
});

it('platí role ve firmě, kde se paměť čte: vlastník jiné firmy, který je tu jen členem, peníze neslyší', function () {
    ['firm' => $firm, 'owner' => $owner] = moneyFirm();
    $other = Companies::create('Novák instalace');
    $ownerOfOther = Companies::user();
    Companies::addMember($other, $ownerOfOther);
    Companies::addMember($firm, $ownerOfOther, 'member');
    Memories::remember($other, 'Ve firmě B dluží Malý 5 000 Kč.', aboutMoney: true);

    expect(moneyHeard($firm, MemoryAudience::member($ownerOfOther->id)))->toBe([PLAIN_GLUE, PLAIN_BELL])
        ->and(moneyHeard($other, MemoryAudience::member($ownerOfOther->id)))->toBe(['Ve firmě B dluží Malý 5 000 Kč.'])
        ->and(moneyHeard($other, MemoryAudience::member($owner)))->toBe([]);
});

it('oprava paměti o penězích zůstane pamětí o penězích; oprava označená jako peníze jí také je', function () {
    ['firm' => $firm, 'owner' => $owner, 'member' => $member, 'novak' => $novak] = moneyFirm();
    $debt = CompanyContext::run($firm->id, fn () => HeldMemories::for(MemoryAudience::member($owner))->where('text', MONEY_DEBT)->value('id'));
    $bell = CompanyContext::run($firm->id, fn () => HeldMemories::for(MemoryAudience::member($owner))->where('text', PLAIN_BELL)->value('id'));

    $fixed = Memories::id(Memories::remember($firm, 'Novák dluží 14 000 Kč.', 'person', $novak, supersedes: $debt));
    $priced = Memories::id(Memories::remember($firm, 'U Nováků zvonit dvakrát, platí hotově.', 'person', $novak, supersedes: $bell, aboutMoney: true));

    expect(Memories::stored($firm, $fixed)['about_money'])->toBeTrue()
        ->and(Memories::stored($firm, $priced)['about_money'])->toBeTrue()
        ->and(moneyHeard($firm, MemoryAudience::member($member)))->toBe([PLAIN_GLUE])
        ->and(moneyHeard($firm, MemoryAudience::member($owner)))->toContain('Novák dluží 14 000 Kč.', 'U Nováků zvonit dvakrát, platí hotově.');
});

describe('aplikace', function () {
    beforeEach(function () {
        $this->travelTo('2026-11-09 08:00:00');
        ['token' => $this->token, 'company' => $company] = CompanyDetailsApi::owner($this);
        $this->firm = Companies::find($company);
        $this->money = Memories::id(Memories::remember($this->firm, MONEY_DEBT, aboutMoney: true));
        Memories::remember($this->firm, PLAIN_GLUE, kind: 'preference');
    });

    it('Šuplík ukáže paměť o penězích vlastníkovi, kolegovi ne', function () {
        [, $colleague] = moneyColleague($this);

        expect(moneyDrawerTexts($this, $this->token))->toEqualCanonicalizing([MONEY_DEBT, PLAIN_GLUE])
            ->and(moneyDrawerTexts($this, $colleague))->toBe([PLAIN_GLUE]);
    });

    it('vrátit paměť o penězích může jen vlastník; kolegovi neexistuje', function () {
        [, $colleague] = moneyColleague($this);
        $forget = fn (string $token) => $this->withToken($token)->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/companies/{$this->firm->id}/memories/{$this->money}/forget");

        $forget($colleague)->assertNotFound();
        expect(Memories::stored($this->firm, $this->money)['text'])->toBe(MONEY_DEBT);

        $forget($this->token)->assertNoContent();
        expect(Memories::stored($this->firm, $this->money)['text'])->toBeNull();
    });

    it('v týdenním shrnutí je paměť o penězích jen u vlastníka', function () {
        [, $colleague] = moneyColleague($this);
        $this->travelTo('2026-11-13 17:30:00');
        ActivityRuns::plan($this->firm);
        $this->artisan('activities:run-due')->assertSuccessful();
        $learned = fn (string $token): array => array_map(
            fn (array $block): array => array_column($block['slots']['memories'], 'text'),
            array_values(array_filter(array_column($this->withToken($token)->getJson("/api/companies/{$this->firm->id}/conversation/day")->assertOk()->json('entries'), 'block'))),
        );

        expect($learned($this->token))->toBe([[MONEY_DEBT, PLAIN_GLUE]])
            ->and($learned($colleague))->toBe([[PLAIN_GLUE]]);
    });
});
