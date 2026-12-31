<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Memories\Learned\LearnedAgreements;
use App\Domain\Users\AccessTokens;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Rules;
use Tests\Support\Scheduling\ActivityRuns;
use Tests\Support\Users\SignIns;

/*
 * Týdenní shrnutí „Tento týden jsem se naučila“ (#286, K5: zlepšování musí být vidět). Týden firmy
 * končí v pátek v 18:00 jejího pásma (Praha, v listopadu UTC+1). Shrnutí skládá kód bez modelu,
 * jen když něco přibylo, jednou za týden a člena, a jen z toho, co člen smí vidět. Zákazníkovi nic.
 * Vypnout jde dohodou (#2540); firma z registrace ho má zapnuté.
 */

/** Pátek 13. 11. 2026 v 18:30 v Praze: týden 6. 11. 18:00 – 13. 11. 18:00 právě skončil. */
const LEARNED_WEEK_DUE = '2026-11-13 17:30:00';

beforeEach(function () {
    $this->travelTo('2026-11-09 08:00:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
});

/** Plánovač v okamžiku `$at` (UTC); testovací firmu a `$others` předtím naplánuje, jako by zpracoval jejich události. */
function learnedWeekRun(mixed $test, string $at = LEARNED_WEEK_DUE, Company ...$others): void
{
    $test->travelTo($at);
    foreach ([$test->firm, ...$others] as $firm) {
        ActivityRuns::plan($firm);
    }
    $test->artisan('activities:run-due')->assertSuccessful();
}

/** Dnešek rozhovoru řemeslníka s tokenem `$token`, jak ho čte aplikace. */
function learnedWeekDay(mixed $test, ?string $token = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->getJson("/api/companies/{$test->company}/conversation/day")->assertOk();
}

/**
 * Shrnutí v dnešku rozhovoru: věty pamětí v pořadí bloku, jeden seznam na každé shrnutí.
 *
 * @return list<list<string>>
 */
function learnedWeekTexts(mixed $test, ?string $token = null): array
{
    $blocks = array_values(array_filter(array_column(learnedWeekDay($test, $token)->json('entries'), 'block'), fn (?array $block) => ($block['type'] ?? null) === 'learned_week'));

    return array_map(fn (array $block): array => array_column($block['slots']['memories'], 'text'), $blocks);
}

/** Člen firmy s vlastním přihlášením: [ID uživatele, token]. */
function learnedWeekColleague(mixed $test): array
{
    $token = SignIns::newUser($test);
    $colleague = new User;
    $colleague->id = (string) app(AccessTokens::class)->userId($token);
    Companies::addMember($test->firm, $colleague, 'member');

    return [$colleague->id, $token];
}

it('týden bez nové paměti nic nepřipíše, ani když Bára něco ví z dřívějška', function () {
    $this->travelTo('2026-11-05 10:00:00');
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.', kind: 'preference');

    learnedWeekRun($this);

    expect(learnedWeekDay($this)->json('entries'))->toBe([]);
});

it('shrnutí ukáže, co se Bára za týden naučila, od nejstaršího s adresou, o kom, původem a časem', function () {
    $customer = People::create($this->firm, 'Jana Horáková', '+420777000111');
    $this->travelTo('2026-11-06 16:59:00');
    Memories::remember($this->firm, 'Před koncem minulého týdne.');
    $this->travelTo('2026-11-09 08:00:00');
    $dog = Memories::id(Memories::remember($this->firm, 'Zvonit dvakrát, mají psa.', 'person', $customer, origin: 'from_customer'));
    $this->travelTo('2026-11-12 09:30:00');
    $knee = Memories::id(Memories::remember($this->firm, 'Kolínko je přechodová lišta.', 'tradesman', $this->user->id, 'vocabulary'));
    $this->travelTo('2026-11-13 17:00:00');
    Memories::remember($this->firm, 'Až po konci týdne.');

    learnedWeekRun($this);

    $day = learnedWeekDay($this);
    ApiContract::matches($day, 'GET', '/companies/{company}/conversation/day');
    expect($day->json('entries'))->toHaveCount(1)
        ->and($day->json('entries.0.kind'))->toBe('learned_week')
        ->and($day->json('entries.0.author'))->toBe('assistant')
        ->and($day->json('entries.0.block.slots.memories'))->toBe([
            ['address' => "memories/{$dog}", 'text' => 'Zvonit dvakrát, mají psa.', 'about' => 'Jana Horáková', 'origin' => 'from_customer', 'remembered_at' => '2026-11-09T09:00:00+01:00'],
            ['address' => "memories/{$knee}", 'text' => 'Kolínko je přechodová lišta.', 'about' => null, 'origin' => 'said', 'remembered_at' => '2026-11-12T10:30:00+01:00'],
        ]);
});

it('zapomenutá paměť ve shrnutí není, ani když ji Bára zapomene až po něm; bez zbytku se shrnutí neukáže', function () {
    $forgottenBefore = Memories::id(Memories::remember($this->firm, 'Klíče jsou pod rohožkou.'));
    $forgottenAfter = Memories::id(Memories::remember($this->firm, 'Zvonit dvakrát.'));
    $kept = Memories::id(Memories::remember($this->firm, 'Lepidlo bereme u Nováka.'));
    Memories::forget($this->firm, $forgottenBefore);

    learnedWeekRun($this);
    Memories::forget($this->firm, $forgottenAfter);

    expect(learnedWeekTexts($this))->toBe([['Lepidlo bereme u Nováka.']]);
    Memories::forget($this->firm, $kept);
    expect(learnedWeekDay($this)->json('entries.0.block'))->toBeNull()
        ->and(learnedWeekDay($this)->json('entries.0.text'))->toBeNull();
});

it('shrnutí vznikne za týden a člena jednou, i když plánovač běží znovu a Bára mezitím něco zapomněla', function () {
    $first = Memories::id(Memories::remember($this->firm, 'Klíče jsou pod rohožkou.'));
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.');

    learnedWeekRun($this);
    Memories::forget($this->firm, $first);
    learnedWeekRun($this, '2026-11-13 18:30:00');

    expect(learnedWeekTexts($this))->toBe([['Lepidlo bereme u Nováka.']])
        ->and(Conversations::events($this->company))->toHaveCount(1);
});

it('shrnutí přijde jen po konci týdne a dožene se jen pár hodin', function () {
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.');

    learnedWeekRun($this, '2026-11-13 16:59:00');
    learnedWeekRun($this, '2026-11-14 00:00:01');

    expect(learnedWeekTexts($this))->toBe([]);
});

it('týden přes změnu času končí v pátek v 18:00 místního času, ne o hodinu vedle', function () {
    // Týden 23. 10. 18:00 SELČ (16:00 UTC) – 30. 10. 18:00 SEČ (17:00 UTC); v neděli 25. 10. se mění čas.
    $this->travelTo('2026-10-23 15:59:00');
    // Firma i její výchozí dohody musí v říjnu už platit.
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    Memories::remember($this->firm, 'Před začátkem týdne.');
    $this->travelTo('2026-10-23 16:00:00');
    Memories::remember($this->firm, 'Na začátku týdne.');
    $this->travelTo('2026-10-30 16:59:00');
    Memories::remember($this->firm, 'Na konci týdne.');

    learnedWeekRun($this, '2026-10-30 16:30:00');
    expect(learnedWeekTexts($this))->toBe([]);

    learnedWeekRun($this, '2026-10-30 17:00:00');
    expect(learnedWeekTexts($this))->toBe([['Na začátku týdne.', 'Na konci týdne.']]);
});

it('člen, který členství ještě nepřijal, shrnutí nedostane', function () {
    $pending = Companies::user();
    app(Actions::class)->run(Actor::system($this->company), new AddMember($pending->id, 'member'));
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.');

    learnedWeekRun($this);

    expect(learnedWeekTexts($this))->toBe([['Lepidlo bereme u Nováka.']])
        ->and(array_column(array_column(Conversations::events($this->company), 'payload'), 'user_id'))->toBe([$this->user->id]);
});

it('člen dostane paměť firmy a svoje zvyky, zvyky kolegy ne; jiná firma nic', function () {
    [$colleague, $colleagueToken] = learnedWeekColleague($this);
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.');
    Memories::remember($this->firm, 'Majitel má mezi 12 a 13 klid.', 'tradesman', $this->user->id, 'preference');
    Memories::remember($this->firm, 'Pavel nebere hovory po páté.', 'tradesman', $colleague, 'preference');
    $foreign = Companies::create('Novák instalace');
    Rules::activity($foreign, true, 'learned_week');
    Memories::remember($foreign, 'Cizí firma: zvonit třikrát.');

    learnedWeekRun($this, LEARNED_WEEK_DUE, $foreign);

    expect(learnedWeekTexts($this))->toBe([['Lepidlo bereme u Nováka.', 'Majitel má mezi 12 a 13 klid.']])
        ->and(learnedWeekTexts($this, $colleagueToken))->toBe([['Lepidlo bereme u Nováka.', 'Pavel nebere hovory po páté.']])
        ->and(Conversations::events($foreign->id))->toBe([]);
});

it('člen dvou firem dostane shrnutí v každé z nich', function () {
    $second = Companies::create('Novák instalace');
    Rules::activity($second, true, 'learned_week');
    $both = Companies::memberOfBoth($this->firm, $second);
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.');
    Memories::remember($second, 'Klíče od skladu má Pavel.');

    learnedWeekRun($this, LEARNED_WEEK_DUE, $second);

    expect(array_column(array_column(Conversations::events($this->company), 'payload'), 'user_id'))->toEqualCanonicalizing([$this->user->id, $both->id])
        ->and(array_column(array_column(Conversations::events($second->id), 'payload'), 'user_id'))->toBe([$both->id]);
});

it('chyba u jednoho člena se nahlásí, ostatní shrnutí dostanou hned a on při dalším pokusu', function () {
    Exceptions::fake();
    [$colleague] = learnedWeekColleague($this);
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.');
    // Zápis do rozhovoru selže u toho člena, na kterého plánovač přijde první.
    $broken = null;
    ConversationEntry::creating(function (ConversationEntry $entry) use (&$broken): void {
        $broken ??= $entry->user_id;
        if ($entry->user_id === $broken) {
            throw new RuntimeException('Výpadek zápisu do rozhovoru.');
        }
    });

    learnedWeekRun($this);

    $members = [$this->user->id, $colleague];
    expect($members)->toContain($broken)
        ->and(array_column(array_column(Conversations::events($this->company), 'payload'), 'user_id'))->toBe(array_values(array_diff($members, [$broken])));
    Exceptions::assertReported(fn (RuntimeException $error) => $error->getMessage() === 'Výpadek zápisu do rozhovoru.');

    // Týden zůstal v plánu: za čtvrt hodiny dostane shrnutí i ten zbylý a nikdo ho nemá dvakrát.
    $broken = 'nikdo';
    learnedWeekRun($this, '2026-11-13 17:45:00');
    expect(array_column(array_column(Conversations::events($this->company), 'payload'), 'user_id'))->toEqualCanonicalizing($members);
});

it('chyba databáze při výběru pamětí jednoho člena nezablokuje transakci firmy a ostatní shrnutí dostanou', function () {
    Exceptions::fake();
    [$colleague] = learnedWeekColleague($this);
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.');
    // Výběr týdne (`created_at <`) selže v databázi u toho člena, na kterého plánovač přijde první.
    $broken = false;
    DB::beforeExecuting(function (string $query) use (&$broken): void {
        if (! $broken && str_contains($query, '"created_at" <')) {
            $broken = true;
            DB::select('select 1/0');
        }
    });

    learnedWeekRun($this);

    expect($broken)->toBeTrue()
        ->and(array_column(array_column(Conversations::events($this->company), 'payload'), 'user_id'))->toHaveCount(1)
        ->each->toBeIn([$this->user->id, $colleague]);
    Exceptions::assertReported(QueryException::class);
});

it('zákazníkovi nic neodejde: shrnutí je jen v rozhovoru řemeslníka', function () {
    $customer = People::create($this->firm, 'Jana Horáková', '+420777000111');
    Memories::remember($this->firm, 'Zvonit dvakrát, mají psa.', 'person', $customer);

    learnedWeekRun($this);

    expect(learnedWeekTexts($this))->toBe([['Zvonit dvakrát, mají psa.']])
        ->and(CompanyActions::count($this->firm, 'room_messages'))->toBe(0);
});

/**
 * Dohody ve shrnutích v dnešku rozhovoru: věty v pořadí bloku, jeden seznam na každé shrnutí.
 *
 * @return list<list<string>>
 */
function learnedWeekAgreements(mixed $test, ?string $token = null): array
{
    $blocks = array_values(array_filter(array_column(learnedWeekDay($test, $token)->json('entries'), 'block'), fn (?array $block) => ($block['type'] ?? null) === 'learned_week'));

    return array_map(fn (array $block): array => array_column($block['slots']['agreements'], 'sentence'), $blocks);
}

it('páteční přehled ukáže vedle pamětí dohody z návrhu Báry, každou s tím, pro koho platí a od kdy', function () {
    $this->travelTo('2026-11-10 09:00:00');
    $id = Rules::id(Rules::agree($this->firm, 'free', 'company', null, 'Nabídky urguj po pěti dnech.', origin: 'proposal'));
    $this->travelTo('2026-11-11 09:00:00');
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.');

    learnedWeekRun($this);

    $day = learnedWeekDay($this);
    ApiContract::matches($day, 'GET', '/companies/{company}/conversation/day');
    expect($day->json('entries'))->toHaveCount(1)
        ->and(learnedWeekTexts($this))->toBe([['Lepidlo bereme u Nováka.']])
        ->and($day->json('entries.0.block.slots.agreements'))->toBe([
            ['id' => $id, 'sentence' => 'Nabídky urguj po pěti dnech.', 'scope' => $day->json('entries.0.block.slots.agreements.0.scope'), 'agreed_at' => '2026-11-10T10:00:00+01:00'],
        ])
        ->and($day->json('entries.0.block.slots.agreements.0.scope'))->not->toBe('');
});

it('týden jen s dohodou z návrhu má přehled taky; dohoda z věty řemeslníka, z jiného týdne a nahrazená v něm nejsou', function () {
    $this->travelTo('2026-11-05 09:00:00');
    Rules::agree($this->firm, 'free', 'company', null, 'Minulý týden.', origin: 'proposal');
    $this->travelTo('2026-11-09 09:00:00');
    Rules::agree($this->firm, 'free', 'company', null, 'Řemeslník to řekl sám.');
    $replaced = Rules::id(Rules::agree($this->firm, 'free', 'company', null, 'Později nahrazená.', origin: 'proposal'));
    $this->travelTo('2026-11-10 09:00:00');
    Rules::agree($this->firm, 'free', 'company', null, 'Platí pořád.', origin: 'proposal', supersedes: $replaced);
    $this->travelTo('2026-11-11 09:00:00');
    Rules::agree($this->firm, 'free', 'company', null, 'Ve středu.', origin: 'proposal');
    $this->travelTo('2026-11-13 17:00:00');
    Rules::agree($this->firm, 'free', 'company', null, 'Přesně na konci týdne.', origin: 'proposal');

    learnedWeekRun($this);

    expect(learnedWeekTexts($this))->toBe([[]])
        ->and(learnedWeekAgreements($this))->toBe([['Platí pořád.', 'Ve středu.']]);
});

it('týden bez nové paměti i bez dohody z návrhu nic nepřipíše', function () {
    $this->travelTo('2026-11-09 09:00:00');
    Rules::agree($this->firm, 'free', 'company', null, 'Řemeslník to řekl sám.');

    learnedWeekRun($this);

    expect(learnedWeekDay($this)->json('entries'))->toBe([]);
});

it('dohodu z návrhu, kterou řemeslník do pátku nahradil, shrnutí neukáže ani zpětně', function () {
    $this->travelTo('2026-11-09 09:00:00');
    $old = Rules::id(Rules::agree($this->firm, 'free', 'company', null, 'Nabídky urguj po pěti dnech.', origin: 'proposal'));
    learnedWeekRun($this);
    $this->travelTo('2026-11-14 09:00:00');
    Rules::agree($this->firm, 'free', 'company', null, 'Nabídky neurguj.', supersedes: $old);

    expect(learnedWeekAgreements($this))->toBe([])
        ->and(learnedWeekDay($this)->json('entries.0.block'))->toBeNull();
});

it('dva členi dostanou tytéž dohody a dvě firmy každá jen své, i když má firma jen dohodu', function () {
    [$colleague, $colleagueToken] = learnedWeekColleague($this);
    $second = Companies::create('Novák instalace');
    Rules::activity($second, true, 'learned_week');
    $both = Companies::memberOfBoth($this->firm, $second);
    $this->travelTo('2026-11-10 09:00:00');
    Rules::agree($this->firm, 'free', 'company', null, 'První firma.', origin: 'proposal');
    Rules::agree($second, 'free', 'company', null, 'Druhá firma.', origin: 'proposal');

    learnedWeekRun($this, LEARNED_WEEK_DUE, $second);

    expect(learnedWeekAgreements($this))->toBe([['První firma.']])
        ->and(learnedWeekAgreements($this, $colleagueToken))->toBe([['První firma.']])
        ->and(array_column(array_column(Conversations::events($this->company), 'payload'), 'user_id'))->toEqualCanonicalizing([$this->user->id, $colleague, $both->id])
        ->and(array_column(array_column(Conversations::events($second->id), 'payload'), 'user_id'))->toBe([$both->id]);
});

it('záznam jen s paměťmi dohody nehledá: bez ID se kniha dohod nečte', function () {
    Rules::agree($this->firm, 'free', 'company', null, 'Nabídky urguj po pěti dnech.', origin: 'proposal');

    $queries = CompanyContext::run($this->company, function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $held = app(LearnedAgreements::class)->held([], Company::current()->timezone);
        DB::disableQueryLog();

        return [$held, array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => str_contains($sql, 'rule')))];
    });

    expect($queries)->toBe([[], []]);
});

it('31: „Týdenní shrnutí mi neposílej“ ho v pátek nepřipíše a z plánu zmizí, jiné firmě chodí dál; po zapnutí zase přijde', function () {
    $second = Companies::create('Novák instalace');
    Rules::activity($second, true, 'learned_week');
    Companies::memberOfBoth($this->firm, $second);
    $this->travel(1)->minutes();
    Rules::activity($this->firm, false, 'learned_week');
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.');
    Memories::remember($second, 'Klíče od skladu má Pavel.');

    learnedWeekRun($this, LEARNED_WEEK_DUE, $second);

    expect(Conversations::events($this->company))->toBe([])
        ->and(ActivityRuns::planned($this->firm))->not->toHaveKey('learned_week')
        ->and(Conversations::events($second->id))->toHaveCount(1);

    $this->travelTo('2026-11-16 09:00:00');
    Rules::activity($this->firm, true, 'learned_week');
    Memories::remember($this->firm, 'Zvonit dvakrát, mají psa.');
    learnedWeekRun($this, '2026-11-16 09:00:00');
    learnedWeekRun($this, '2026-11-20 17:30:00');

    expect(learnedWeekTexts($this))->toBe([['Zvonit dvakrát, mají psa.']]);
});

it('vypnuté mezi naplánováním a pátkem se nepřipíše, i když plán změnu ještě nezpracoval', function () {
    Memories::remember($this->firm, 'Lepidlo bereme u Nováka.');
    ActivityRuns::plan($this->firm);
    $this->travel(1)->minutes();
    Rules::activity($this->firm, false, 'learned_week');

    $this->travelTo(LEARNED_WEEK_DUE);
    $this->artisan('activities:run-due')->assertSuccessful();

    expect(learnedWeekTexts($this))->toBe([])
        ->and(ActivityRuns::planned($this->firm))->not->toHaveKey('learned_week');
});
