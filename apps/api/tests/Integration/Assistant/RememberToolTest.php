<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\ForgetMemory\ForgetMemoryTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Recalled;
use App\Domain\Memories\Recall\Recollections;
use App\Domain\Memories\Recall\Touched;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;

/*
 * Nástroj `remember` (#872, návrh §4.1): Bára si v rozhovoru s řemeslníkem zapamatuje drobnost
 * k člověku, k zakázce, k řemeslníkovi, nebo bez vazby, s původem `said`. Kam věta patří a jestli
 * se týká zákazníka nebo peněz, říká model poli volání; kód jen směruje a text nečte. Model je
 * fake: že volí správný subjekt, měří eval a ověření se skutečným modelem.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

afterEach(fn () => Turns::repairInserts());

const KEYS = 'Klíče jsou pod rohožkou.';

/** Tah, ve kterém model zavolá `remember`; vrátí výsledek pro model. */
function rememberCall(Appointments $scene, array $input, array $without = []): array
{
    $input = array_diff_key($input + ['kind' => 'fact', 'text' => KEYS, 'affects_customer_or_money' => false, 'about_money' => false], array_flip($without));
    $model = TradesmanTurns::ask($scene, 'U Svobody jsou klíče pod rohožkou.', [Reply::withToolCall(RememberTool::NAME, $input, id: 'call_remember'), Reply::withText('Dobře.')]);
    $result = array_last($model->prompts()[1]->messages)->content[0];

    return ['text' => $result->content, 'error' => $result->isError];
}

/** Odvozený fake: v jednom tahu `remember` s `$first`, pak s tím, co `$then` vybere z jeho výsledku v promptu; vrátí výsledky. */
function rememberFromResult(Appointments $scene, array $first, Closure $then): array
{
    $base = ['kind' => 'fact', 'text' => KEYS, 'affects_customer_or_money' => false, 'about_money' => false];
    $next = fn (Prompt $prompt) => Reply::withToolCall(RememberTool::NAME, $then(ReplyTurns::lastResult($prompt)) + $base, id: 'call_again');

    return ReplyTurns::results(TradesmanTurns::ask($scene, 'U Svobody jsou klíče pod rohožkou.', [Reply::withToolCall(RememberTool::NAME, $first + $base, id: 'call_remember'), $next, Reply::withText('Dobře.')]));
}

const REMEMBER_REFUSED = 'test chyby: id z přípravy testu nebo jiné firmy, které Bára před řemeslníkem nemá; nástroj ho má odmítnout';

/** @return list<array<string, mixed>> paměti firmy, jak jsou v databázi, od nejstarší */
function storedMemories(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('memories')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all());
}

/** Volání `remember` přímo na nástroji, mimo bránu tahu. */
function rememberDirectly(Appointments $scene, array $input): ToolOutcome
{
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $call = new ToolCall('call_remember', RememberTool::NAME, json_encode($input, JSON_THROW_ON_ERROR));

    return app(RememberTool::class)->run($call, new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($scene->company->id, $scene->workerId)));
}

/** Tělo výsledku nástroje (obal se zdrojem před větou pro Báru), nebo jen klíč `$key` z něj. */
function savedTo(string $text, string $key = 'saved_to'): array
{
    return json_decode(explode("\n\n", $text)[0], true, flags: JSON_THROW_ON_ERROR)['body'][$key];
}

/** Svoboda se zakázkou ve firmě scény: `[person_id, job_id]`. */
function svoboda(Appointments $scene, string $phone = '+420602333444'): array
{
    $person = People::create($scene->company, 'Petr Svoboda', $phone);

    return [$person, Jobs::create($scene->company, $person, 'Koupelna Svoboda')];
}

it('„klíče jsou pod rohožkou“ u Svobody: paměť patří k zakázce Svobody, s původem', function () {
    $scene = Appointments::scene();
    [, $job] = svoboda($scene);

    $result = rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda']);

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toContain(RememberTool::REMEMBERED)
        ->and(savedTo($result['text']))->toBe(['about' => 'zakázka', 'title' => 'Koupelna Svoboda', 'customer' => 'Petr Svoboda'])
        ->and(storedMemories($scene->company))->toHaveCount(1)
        ->and(storedMemories($scene->company)[0])->toMatchArray([
            'subject_type' => 'job', 'job_id' => $job, 'person_id' => null, 'user_id' => null,
            'kind' => 'fact', 'text' => KEYS, 'origin' => 'said', 'forgotten_at' => null,
        ]);
});

it('co mění jednání se zákazníkem, se jako paměť neuloží a Bára se dozví, že je to dohoda pro propose_rule', function () {
    $scene = Appointments::scene();
    svoboda($scene);

    $result = rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda', 'kind' => 'preference', 'text' => 'Svobodovi volej jen odpoledne.', 'affects_customer_or_money' => true]);

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toStartWith(RememberTool::AGREEMENT)
        ->and(Memories::count($scene->company))->toBe(0)
        ->and(Memories::inputs($scene->company, RememberMemory::class))->toBe([]);
});

// Ceny a slevy odfiltruje jen propose_rule (review #1265 kolo 2): remember posílá k dohodě i pokyn o penězích.
it('pokyn o penězích se neuloží a Bára jde k propose_rule bez ohledu na about_money', function (mixed $aboutMoney) {
    $scene = Appointments::scene();
    $direct = rememberDirectly($scene, ['subject' => 'none', 'kind' => 'preference', 'text' => 'Faktury připomínat 3 dny po splatnosti.', 'affects_customer_or_money' => true, 'about_money' => $aboutMoney]);

    expect([$direct->text, $direct->isError, Memories::count($scene->company)])->toBe([RememberTool::AGREEMENT, false, 0]);
})->with(['true' => [true], 'pole chybí' => [null]]);

it('bez výslovného false se nic neuloží, v tahu ani přímo na nástroji', function (Closure $input) {
    $scene = Appointments::scene();
    svoboda($scene);
    $given = $input(['subject' => 'job', 'name' => 'Petr Svoboda', 'kind' => 'fact', 'text' => KEYS, 'about_money' => false]);

    // V tahu jde volání s polem tak, jak ho model poslal; vynechá se jen tam, kde ho neposlal.
    $inTurn = rememberCall($scene, $given, array_key_exists('affects_customer_or_money', $given) ? [] : ['affects_customer_or_money']);
    $direct = rememberDirectly($scene, $given);

    expect($inTurn['text'])->not->toContain(RememberTool::REMEMBERED)
        ->and([$direct->text, $direct->isError, $direct->actionInvocationId])->toBe([RememberTool::AGREEMENT, false, null])
        ->and(Memories::count($scene->company))->toBe(0)
        ->and(Memories::inputs($scene->company, RememberMemory::class))->toBe([]);
})->with([
    'pole chybí' => [fn (array $base) => $base],
    'null' => [fn (array $base) => [...$base, 'affects_customer_or_money' => null]],
    'text "false"' => [fn (array $base) => [...$base, 'affects_customer_or_money' => 'false']],
    'nula' => [fn (array $base) => [...$base, 'affects_customer_or_money' => 0]],
    'true' => [fn (array $base) => [...$base, 'affects_customer_or_money' => true]],
]);

it('schéma pole affects_customer_or_money vyžaduje jako boolean', function () {
    $schema = json_decode(app(RememberTool::class)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect($schema['required'])->toContain('affects_customer_or_money')
        ->and($schema['properties']['affects_customer_or_money']['type'])->toBe('boolean');
});

it('směruje jen podle pole: stejný text bez dopadu na zákazníka a peníze se uloží', function () {
    $scene = Appointments::scene();
    svoboda($scene);

    rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda', 'text' => 'Svobodovi dávat slevu 10 %.']);

    expect(array_column(storedMemories($scene->company), 'text'))->toBe(['Svobodovi dávat slevu 10 %.']);
});

it('paměť o člověku patří k člověku, ne k jeho zakázce', function () {
    $scene = Appointments::scene();
    [$person] = svoboda($scene);

    $result = rememberCall($scene, ['subject' => 'person', 'name' => 'Petr Svoboda', 'text' => 'Zvonit dvakrát, mají psa.']);

    expect(savedTo($result['text']))->toBe(['about' => 'člověk', 'name' => 'Petr Svoboda'])
        ->and(storedMemories($scene->company)[0])->toMatchArray(['subject_type' => 'person', 'person_id' => $person, 'job_id' => null, 'user_id' => null]);
});

it('paměť o řemeslníkovi nese člena, se kterým Bára mluví, ať model pošle cokoli', function () {
    $scene = Appointments::scene();
    // Kolega z téže firmy: jeho ID by jako subjekt prošlo, kdyby ho kód vzal z volání.
    $colleague = Companies::user();
    Companies::addMember($scene->company, $colleague);
    BlindFake::knows($colleague->id, 'test posílá schválně ID kolegy, které Bára nezná, v každém poli; kód ho nesmí vzít');

    $result = rememberCall($scene, ['subject' => 'tradesman', 'name' => $colleague->id, 'person_id' => $colleague->id, 'job_id' => $colleague->id, 'kind' => 'vocabulary', 'text' => 'Kolínko je přechodová lišta.']);

    expect(savedTo($result['text']))->toBe(['about' => 'řemeslník, se kterým mluvíš'])
        ->and(storedMemories($scene->company)[0])->toMatchArray(['subject_type' => 'tradesman', 'user_id' => $scene->workerId, 'person_id' => null, 'job_id' => null, 'kind' => 'vocabulary']);
});

it('člověk bez jména: výsledek ho řekne číslem, pod kterým ho řemeslník zná', function () {
    $scene = Appointments::scene();
    $person = People::create($scene->company, null, '+420602333444');
    Jobs::create($scene->company, $person, 'Koupelna');

    $aboutPerson = rememberCall($scene, ['subject' => 'person', 'name' => '+420602333444', 'text' => 'Zvonit dvakrát, mají psa.']);
    $aboutJob = rememberCall($scene, ['subject' => 'job', 'name' => '+420602333444']);

    expect(savedTo($aboutPerson['text']))->toBe(['about' => 'člověk', 'name' => '+420 602 333 444'])
        ->and(savedTo($aboutJob['text']))->toBe(['about' => 'zakázka', 'title' => 'Koupelna', 'customer' => '+420 602 333 444'])
        ->and(array_column(storedMemories($scene->company), 'subject_type'))->toEqualCanonicalizing(['person', 'job']);
});

it('paměť bez vazby žádné ID nenese', function () {
    $scene = Appointments::scene();

    $result = rememberCall($scene, ['subject' => 'none', 'text' => 'Sběrný dvůr má v pátek otevřeno do dvanácti.']);

    expect(savedTo($result['text']))->toBe(['about' => 'bez vazby'])
        ->and(storedMemories($scene->company)[0])->toMatchArray(['subject_type' => 'none', 'person_id' => null, 'job_id' => null, 'user_id' => null, 'kind' => 'fact']);
});

it('část jména nic neuloží a vrátí kandidáta; s person_id paměť patří k jeho zakázce', function () {
    $scene = Appointments::scene();
    [$person, $job] = svoboda($scene);

    // Prázdné `job_id` je jako žádné: člověk má jednu otevřenou zakázku, je to ona.
    [[$text]] = rememberFromResult($scene, ['subject' => 'job', 'name' => 'Svoboda'], fn (string $result) => ['subject' => 'job', 'name' => 'Svoboda', 'person_id' => savedTo($result, 'candidates')[0]['person_id'], 'job_id' => '']);

    expect(array_column(savedTo($text, 'candidates'), 'person_id'))->toBe([$person])
        ->and($text)->toContain('Nic se neuložilo')
        ->and(array_column(storedMemories($scene->company), 'job_id'))->toBe([$job]);
});

it('dva lidé stejného příjmení: Bára dostane oba a person_id pak stačí i bez jména', function () {
    $scene = Appointments::scene();
    [$petr] = svoboda($scene);
    $jan = People::create($scene->company, 'Jan Svoboda', '+420602555666');

    [[$text]] = rememberFromResult($scene, ['subject' => 'person', 'name' => 'Svoboda', 'text' => 'Zvonit dvakrát, mají psa.'], fn (string $result) => ['subject' => 'person', 'person_id' => savedTo($result, 'candidates')[0]['person_id'], 'text' => 'Zvonit dvakrát, mají psa.']);

    expect(array_column(savedTo($text, 'candidates'), 'person_id'))->toBe([$jan, $petr])
        ->and(array_column(storedMemories($scene->company), 'person_id'))->toBe([$jan]);
});

it('zákazník s víc otevřenými zakázkami: Bára je dostane na výběr a uloží až s job_id', function () {
    $scene = Appointments::scene();
    [$person, $bathroom] = svoboda($scene);
    $kitchen = Jobs::create($scene->company, $person, 'Kuchyň Svoboda');

    [[$text]] = rememberFromResult($scene, ['subject' => 'job', 'name' => 'Petr Svoboda'], fn (string $result) => ['subject' => 'job', 'name' => 'Petr Svoboda', 'job_id' => savedTo($result, 'jobs')[1]['id']]);

    expect(array_column(savedTo($text, 'jobs'), 'id'))->toBe([$bathroom, $kitchen])
        ->and($text)->toContain('Nic se neuložilo')
        ->and(array_column(storedMemories($scene->company), 'job_id'))->toBe([$kitchen]);
});

it('zakázka, která mezi otevřenými zakázkami člověka není, nic neuloží', function (Closure $jobId) {
    $scene = Appointments::scene();
    svoboda($scene);
    BlindFake::knows($id = $jobId($scene), REMEMBER_REFUSED);

    $result = rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda', 'job_id' => $id]);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain('Nic se neuložilo')
        ->and(Memories::count($scene->company))->toBe(0);
})->with([
    'zakázka jiného zákazníka' => [fn (Appointments $scene) => $scene->jobId],
    'zakázka jiné firmy' => [function () {
        $other = Companies::create('Cizí firma');

        return Jobs::create($other, People::create($other, 'Petr Svoboda', '+420602333444'));
    }],
    'není to ID' => [fn () => 'koupelna'],
]);

it('uzavřená zakázka se nepočítá: bez job_id ani s ním k ní paměť nevznikne, vedle otevřené na výběr není', function () {
    $scene = Appointments::scene();
    [$person, $closed] = svoboda($scene);
    Appointments::ok(CompanyActions::run($scene->company, new OverrideJobStatus($closed, JobStatus::Lost, 1, CloseReason::CustomerRejected)));
    BlindFake::knows($closed, 'test chyby: uzavřenou zakázku Báře výsledek nenabídne, test posílá její id schválně');

    $withoutId = rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda']);
    $withId = rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda', 'job_id' => $closed]);

    expect($withoutId['text'])->toContain('nemá otevřenou zakázku')
        ->and($withId['error'])->toBeTrue()
        ->and($withId['text'])->toContain('Nic se neuložilo')
        ->and(Memories::count($scene->company))->toBe(0);

    $kitchen = Jobs::create($scene->company, $person, 'Kuchyň Svoboda');
    rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda']);

    expect(array_column(storedMemories($scene->company), 'job_id'))->toBe([$kitchen]);
});

it('člověk bez otevřené zakázky: paměť k zakázce nevznikne', function () {
    $scene = Appointments::scene();
    People::create($scene->company, 'Petr Svoboda', '+420602333444');

    $result = rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda']);

    expect($result['text'])->toContain('nemá otevřenou zakázku')
        ->and(Memories::count($scene->company))->toBe(0);
});

it('neznámý člověk ani člověk jiné firmy paměť nedostane', function (string $subject, Closure $input) {
    $scene = Appointments::scene();
    $other = Companies::create('Cizí firma');
    BlindFake::knows($foreign = People::create($other, 'Petr Svoboda', '+420602333444'), REMEMBER_REFUSED);

    $result = rememberCall($scene, ['subject' => $subject, ...$input($foreign)]);

    expect($result['text'])->toContain('Nikoho takového')->toContain('Nic se neuložilo')
        ->and(Memories::count($scene->company))->toBe(0)
        ->and(Memories::count($other))->toBe(0);
})->with(['person', 'job'])->with([
    'jméno' => [fn () => ['name' => 'Petr Svoboda']],
    'cizí ID' => [fn (string $foreign) => ['name' => 'Petr Svoboda', 'person_id' => $foreign]],
]);

it('bez jména člověka se Bára dozví, že chybí name, a nic se neuloží', function (string $subject, array $input) {
    $scene = Appointments::scene();
    svoboda($scene);

    $result = rememberCall($scene, ['subject' => $subject, ...$input]);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain('Chybí name')->toContain('Nic se neuložilo')
        ->and(Memories::count($scene->company))->toBe(0);
})->with(['person', 'job'])->with([
    'name chybí' => [[]],
    'name jsou jen mezery' => [['name' => '  ']],
]);

it('zápis, který akce odmítne, Báře řekne, že se nic neuložilo, a proč', function () {
    $scene = Appointments::scene();

    // Schéma prázdný text pustí, odmítne ho až zápis paměti.
    $result = rememberCall($scene, ['subject' => 'none', 'text' => '   ']);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toStartWith('Nic se neuložilo: Paměť je neprázdný text')
        ->and(Memories::count($scene->company))->toBe(0);
});

it('oprava přes replaces nahradí starou paměť: Bára drží a příště ví jen novou', function () {
    $scene = Appointments::scene();
    [, $job] = svoboda($scene);
    $old = Memories::id(Memories::remember($scene->company, KEYS, 'job', $job, actor: $scene->tradesman()));
    BlindFake::knows($old, 'paměť k zakázce Svobody z přípravy testu; Bára ji drží a vybaví se jí u té zakázky, test ten krok vynechává');

    $result = rememberCall($scene, ['subject' => 'job', 'name' => 'Petr Svoboda', 'text' => 'Klíče jsou u sousedky.', 'replaces' => "memories/{$old}"]);
    $next = TradesmanTurns::ask($scene, 'Co mám zítra?', [Reply::withText('Zítra nic.')])->prompts()[0];
    $held = app(Recollections::class);
    $recalled = CompanyContext::run($scene->company->id, fn () => $held->about(MemoryAudience::member($scene->workerId), CarbonImmutable::now(), [new Touched(MemorySubject::Job, $job)]));

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toContain(RememberTool::REMEMBERED)
        ->and(array_column(storedMemories($scene->company), 'supersedes_id', 'text'))->toBe([KEYS => null, 'Klíče jsou u sousedky.' => $old])
        ->and(Memories::stored($scene->company, $old)['forgotten_at'])->not->toBeNull()
        ->and(array_map(fn (Recalled $one) => $one->text, $recalled->items))->toBe(['Klíče jsou u sousedky.'])
        ->and(json_encode($next->stablePrefix, JSON_UNESCAPED_UNICODE))->not->toContain(KEYS);
});

it('opravit jde jen paměť, kterou Bára před řemeslníkem drží; jinak se nic neuloží', function (Closure $replaces) {
    $scene = Appointments::scene();
    $address = $replaces($scene);
    BlindFake::knows(Str::after($address, '/'), REMEMBER_REFUSED);
    $before = storedMemories($scene->company);

    $result = rememberCall($scene, ['subject' => 'none', 'text' => 'Kolínko je rohová lišta.', 'replaces' => $address]);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toStartWith(RememberTool::NOTHING_REPLACED)
        ->and(array_column(storedMemories($scene->company), 'text'))->not->toContain('Kolínko je rohová lišta.')
        // Nic se nezměnilo: ani nový řádek, ani další zapomenutí.
        ->and(storedMemories($scene->company))->toBe($before);
})->with([
    'zvyk kolegy z téže firmy' => [function (Appointments $scene) {
        $colleague = Companies::user();
        Companies::addMember($scene->company, $colleague);

        return 'memories/'.Memories::id(Memories::remember($scene->company, 'Kolínko je přechodová lišta.', 'tradesman', $colleague->id, 'vocabulary', actor: $scene->tradesman()));
    }],
    'paměť jiné firmy' => [fn () => 'memories/'.Memories::id(Memories::remember(Companies::create('Cizí firma'), 'Kolínko je přechodová lišta.'))],
    'adresa jiného druhu záznamu' => [fn (Appointments $scene) => 'jobs/'.$scene->jobId],
    'není to adresa' => [fn () => 'to o kolínku'],
    'zapomenutá paměť' => [function (Appointments $scene) {
        $id = Memories::id(Memories::remember($scene->company, 'Kolínko je přechodová lišta.', actor: $scene->tradesman()));
        Memories::forget($scene->company, $id);

        return "memories/{$id}";
    }],
    'nahrazená paměť' => [function (Appointments $scene) {
        $old = Memories::id(Memories::remember($scene->company, 'Kolínko je přechodová lišta.', actor: $scene->tradesman()));
        Memories::remember($scene->company, 'Kolínko je koncová lišta.', supersedes: $old, actor: $scene->tradesman());

        return "memories/{$old}";
    }],
]);

it('výsledek zápisu nese adresu právě uložené paměti a jde rovnou zapomenout', function () {
    $scene = Appointments::scene();

    $result = rememberCall($scene, ['subject' => 'none', 'text' => 'Sběrný dvůr má v pátek otevřeno do dvanácti.']);
    $id = storedMemories($scene->company)[0]['id'];
    $body = json_decode(explode("\n\n", $result['text'])[0], true, flags: JSON_THROW_ON_ERROR)['body'];
    $forgotten = TradesmanTurns::ask($scene, 'Tohle zapomeň.', [Reply::withToolCall(ForgetMemoryTool::NAME, ['address' => $body['address']], id: 'call_forget'), Reply::withText('Dobře.')]);

    expect($body['address'])->toBe("memories/{$id}")
        // Text paměti výsledek neopakuje.
        ->and($result['text'])->not->toContain('Sběrný dvůr')
        ->and(array_last($forgotten->prompts()[1]->messages)->content[0]->isError)->toBeFalse()
        ->and(Memories::stored($scene->company, $id)['forgotten_at'])->not->toBeNull();
});

it('prázdné replaces nic neopravuje: paměť se uloží jako nová', function () {
    $scene = Appointments::scene();

    $result = rememberCall($scene, ['subject' => 'none', 'text' => 'Sběrný dvůr má v pátek otevřeno do dvanácti.', 'replaces' => ' ']);

    expect($result['text'])->toContain(RememberTool::REMEMBERED)
        ->and(array_column(storedMemories($scene->company), 'supersedes_id'))->toBe([null]);
});

it('riziko nese zápis paměti: drobnost bez potvrzení, i v myšlení; režim zákazník nástroj nemá (#1221)', function () {
    $tool = app(TurnTools::class)->get(RememberTool::NAME);

    expect($tool->riskType())->toBe(RememberMemory::class)
        ->and(ToolClasses::of($tool))->toBe('write_internal')
        ->and($tool->modes())->toBe([AssistantMode::Tradesman, AssistantMode::Watcher]);
});

it('obnovený tah po zapomenutí vrátí původní výsledek a nic nezapíše znovu', function () {
    $scene = Appointments::scene();
    svoboda($scene);
    $model = FakeModel::swap([Reply::withToolCall(RememberTool::NAME, ['subject' => 'job', 'name' => 'Petr Svoboda', 'kind' => 'fact', 'text' => KEYS, 'affects_customer_or_money' => false, 'about_money' => false], id: 'call_remember'), Reply::withText('Dobře.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'U Svobody jsou klíče pod rohožkou.']);

    expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    // Řemeslník paměť mezitím nechal zapomenout: vstup příkazu zápisu je vyprázdněný.
    Memories::forget($scene->company, storedMemories($scene->company)[0]['id']);
    TradesmanTurns::run($scene);

    $stored = storedMemories($scene->company);
    $text = array_last($model->prompts()[1]->messages)->content[0]->content;
    expect($text)->toContain(RememberTool::REMEMBERED)
        // Kostra zapomenuté paměti subjekt drží dál, výsledek je stejný jako napoprvé.
        ->and(savedTo($text))->toBe(['about' => 'zakázka', 'title' => 'Koupelna Svoboda', 'customer' => 'Petr Svoboda'])
        ->and($stored)->toHaveCount(1)
        ->and($stored[0]['text'])->toBeNull()
        ->and($stored[0]['forgotten_at'])->not->toBeNull()
        ->and(Memories::inputs($scene->company, RememberMemory::class))->toHaveCount(1);
});

it('obnovený tah vrátí stejný výsledek jako první volání, i když má zákazník mezitím zakázek víc', function () {
    $scene = Appointments::scene();
    [$person] = svoboda($scene);
    $model = FakeModel::swap([Reply::withToolCall(RememberTool::NAME, ['subject' => 'job', 'name' => 'Petr Svoboda', 'kind' => 'fact', 'text' => KEYS, 'affects_customer_or_money' => false, 'about_money' => false], id: 'call_remember'), Reply::withText('Dobře.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'U Svobody jsou klíče pod rohožkou.']);

    expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Jobs::create($scene->company, $person, 'Kuchyň Svoboda');
    TradesmanTurns::run($scene);

    expect(savedTo(array_last($model->prompts()[1]->messages)->content[0]->content))->toBe(['about' => 'zakázka', 'title' => 'Koupelna Svoboda', 'customer' => 'Petr Svoboda'])
        ->and(Memories::count($scene->company))->toBe(1);
});

it('obnovený tah s replaces vrátí původní výsledek a nezapíše nic dalšího', function () {
    $scene = Appointments::scene();
    [, $job] = svoboda($scene);
    $old = Memories::id(Memories::remember($scene->company, 'Klíče jsou pod rohožkou.', 'job', $job, actor: $scene->tradesman()));
    BlindFake::knows($old, 'paměť k zakázce Svobody z přípravy testu; Bára ji drží a vybaví se jí u té zakázky, test ten krok vynechává');
    $model = FakeModel::swap([Reply::withToolCall(RememberTool::NAME, ['subject' => 'job', 'name' => 'Petr Svoboda', 'kind' => 'fact', 'text' => KEYS, 'affects_customer_or_money' => false, 'about_money' => false, 'replaces' => "memories/{$old}"], id: 'call_remember'), Reply::withText('Dobře.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'U Svobody jsou klíče pod rohožkou, ne u sousedky.']);

    expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    TradesmanTurns::run($scene);

    $text = array_last($model->prompts()[1]->messages)->content[0]->content;
    expect($text)->toContain(RememberTool::REMEMBERED)
        ->and(storedMemories($scene->company))->toHaveCount(2)
        ->and(array_column(storedMemories($scene->company), 'supersedes_id', 'text'))->toBe(['Klíče jsou pod rohožkou.' => null, KEYS => $old])
        ->and(Memories::inputs($scene->company, RememberMemory::class))->toHaveCount(2);
});
