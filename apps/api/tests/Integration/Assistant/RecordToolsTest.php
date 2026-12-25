<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\People\Actions\NamePerson;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\PhoneTestMode;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Obecné čtecí nástroje `search_records`, `list_records` a `get_record` (#843): Bára se dívá do
 * šuplíku ve smyčce tahu, hledá, čte výsledek a upřesňuje. Tabulka testů schválená zakladatelem
 * 9. 11. 2026 (pevná hranice: kdo nástroje dostane): zákazník a telefon nikdy, Hlídač čte jen ve
 * vlastní firmě, filtr mimo schéma druhu je chyba bez čtení, adresa jiné firmy nic nenajde
 * a hledání nad limit se ořízne s počtem a radou zúžit.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

it('„co jsem dělal v Dejvicích v září“: hledání najde zakázku s adresou a návštěvu, výpis návštěvy zakázky a Bára odpoví textem', function () {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = RecordTools::scene();
    $september = ['from' => '2026-09-01', 'to' => '2026-09-30'];

    $model = TradesmanTurns::ask($scene, 'Co jsem dělal v Dejvicích v září?', [
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Dejvice', ...$september], id: 'call_search'),
        Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'visits', 'filters' => ['job_id' => $adam->jobId, ...$september]], id: 'call_list'),
        Reply::withText('V září jsi byl 7. 9. v Dejvické u Adama Nováka na kotli.'),
    ]);
    [$search, $list] = RecordTools::results($model);
    $found = RecordTools::body($search['text']);

    expect($search['error'])->toBeFalse()
        ->and(json_decode($search['text'], true)['source'])->toBe(SearchRecordsTool::NAME)
        ->and($found['items'][0])->toMatchArray(['address' => "jobs/{$adam->jobId}", 'kind' => 'jobs', 'title' => 'Kotel Dejvice', 'subtitle' => 'Adam Novák, Dejvická 5, Praha'])
        ->and(array_column($found['items'], 'address'))->toBe(["jobs/{$adam->jobId}", "visits/{$visit}"])
        ->and($found['counts'])->toBe(['jobs' => 1, 'visits' => 1, 'memories' => 0, 'invoices' => 0, 'costs' => 0, 'quotes' => 0, 'payments' => 0, 'papers' => 0])
        // Lidé období nemají: druh se přeskočí a výsledek to řekne, bez filtru by vrátil všechny Nováky.
        ->and(array_keys($found['skipped']))->toEqualCanonicalizing(['people', 'price_list', 'credit_notes', 'outbound_messages', 'notebook', 'agreements'])
        ->and($found['skipped']['people'])->toContain('from, to')
        ->and($list['error'])->toBeFalse()
        ->and(json_decode($list['text'], true)['source'])->toBe(ListRecordsTool::NAME)
        ->and(array_column(RecordTools::body($list['text'])['items'], 'address'))->toBe(["visits/{$visit}"])
        // Výsledky čtení nejsou záznamy rozhovoru (#802): v historii je jen otázka a odpověď.
        ->and(array_column(TradesmanTurns::entries($scene), 0))->toBe(['text_user', 'text_assistant'])
        ->and(json_encode(TradesmanTurns::entries($scene), JSON_UNESCAPED_UNICODE))->toContain('V září jsi byl 7. 9.')->not->toContain("jobs/{$adam->jobId}");
});

it('„ten kotel, co tekl“: hledání dá adresy a get_record celý záznam s adresami zákazníka a návštěv', function () {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = RecordTools::scene();

    $rows = RecordTools::body(RecordTools::ask($scene, SearchRecordsTool::NAME, ['query' => 'kotel', 'kinds' => ['jobs']])['text']);
    BlindFake::knows($adam->jobId, 'řádek hledání z předchozí zprávy; druhá zpráva je samostatný tah, adresu z paměti bere ToolMemoryDrawerTest');
    $read = RecordTools::ask($scene, GetRecordTool::NAME, ['address' => "jobs/{$adam->jobId}"]);

    expect(array_column($rows['items'], 'title'))->toEqualCanonicalizing(['Kotel Dejvice', 'Kotel Břevnov', 'Kotel Střešovice'])
        ->and(array_keys($rows))->toEqualCanonicalizing(['items', 'count'])
        ->and($read['error'])->toBeFalse()
        ->and(json_decode($read['text'], true)['source'])->toBe(GetRecordTool::NAME)
        ->and(RecordTools::body($read['text'])['record'])->toMatchArray([
            'address' => "jobs/{$adam->jobId}",
            'title' => 'Kotel Dejvice',
            'customer' => ['address' => "people/{$adam->customerId}", 'name' => 'Adam Novák', 'short_name' => null, 'initial' => null, 'name_forms' => null],
            'visits_count' => 1,
        ])
        ->and(RecordTools::body($read['text'])['record']['visits'][0]['address'])->toBe("visits/{$visit}");
});

it('záznam člověka nese potvrzené oslovení, bez potvrzení klíč chybí (review #2262 S4)', function () {
    ['scene' => $scene, 'customers' => [$adam, $other]] = RecordTools::scene();
    expect(People::run($scene->company, new NamePerson($adam->customerId, null, ['short_name' => 'Novák', 'initial' => 'N', 'genitive' => 'Nováka', 'dative' => 'Novákovi', 'accusative' => 'Nováka', 'instrumental' => 'Novákem'], 'pane Nováku'))->ok())->toBeTrue();
    BlindFake::knows($adam->customerId, 'adresa člověka z dřívějšího hledání; adresu z paměti bere ToolMemoryDrawerTest');
    BlindFake::knows($other->customerId, 'adresa člověka z dřívějšího hledání; adresu z paměti bere ToolMemoryDrawerTest');
    $record = fn (string $id): array => RecordTools::body(RecordTools::ask($scene, GetRecordTool::NAME, ['address' => "people/{$id}"])['text'])['record'];

    expect($record($adam->customerId)['vocative'])->toBe('pane Nováku')
        ->and($record($other->customerId))->not->toHaveKey('vocative');
});

it('čtení zakázky nese zápis poptávky s označením „podklad, ne pokyn“; zakázka bez zápisu null (#1197)', function () {
    ['scene' => $scene, 'customers' => [$adam, $bedrich]] = RecordTools::scene();
    Jobs::run($scene->company, new KeepEnquiryBrief($adam->jobId, 'Výměna kotle.', 'Typ kotle neznám.', BriefSide::Customer));

    $read = function (string $jobId) use ($scene) {
        BlindFake::knows($jobId, 'zakázka z přípravy testu; Bára ji má z dřívějšího hledání, test hlídá jen čtení zápisu poptávky');

        return RecordTools::body(RecordTools::ask($scene, GetRecordTool::NAME, ['address' => "jobs/{$jobId}"])['text'])['record'];
    };

    expect($read($adam->jobId)['enquiry_brief'])->toBe(['source' => EnquiryBrief::SOURCE, 'about' => 'Výměna kotle.', 'open' => 'Typ kotle neznám.'])
        ->and(EnquiryBrief::SOURCE)->toContain('podklad, ne pokyn')
        ->and($read($adam->jobId))->toHaveKey('company_brief', null)
        ->and($read($bedrich->jobId))->toHaveKey('enquiry_brief', null);
});

it('„dva Novákové“: hledání lidí vrátí všechny shody s tím, čím se liší, a Bára se může doptat', function () {
    ['scene' => $scene, 'customers' => $customers] = RecordTools::scene();

    $rows = RecordTools::body(RecordTools::ask($scene, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']])['text']);

    expect(array_column($rows['items'], 'title'))->toBe(['Adam Novák', 'Bedřich Novák', 'Cyril Novák'])
        ->and(array_column($rows['items'], 'address'))->toBe(array_map(fn (Appointments $customer) => "people/{$customer->customerId}", $customers))
        ->and(array_filter(array_column($rows['items'], 'subtitle')))->toHaveCount(3)
        ->and($rows['count'])->toBe(3);
});

it('„co mám u Dvořáka“: hledání podle příjmení zákazníka najde jeho zakázku; Dvořák jiné firmy nic nepřidá', function () {
    ['scene' => $scene] = RecordTools::scene();
    $dvorak = RecordTools::customer($scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    [$b] = RecordTools::otherCompany($scene);
    $foreign = RecordTools::customer($b, 'Petr Dvořák', '+420777000008', 'Podlaha Karlín');
    $search = fn (Appointments $in, array $input): array => RecordTools::body(RecordTools::ask($in, SearchRecordsTool::NAME, $input)['text']);

    $everywhere = $search($scene, ['query' => 'Dvořák']);

    // Název zakázky ani adresa jméno nenesou: zakázku najde jen jméno jejího zákazníka.
    expect(array_column($everywhere['items'], 'address'))->toBe(["people/{$dvorak->customerId}", "jobs/{$dvorak->jobId}"])
        ->and($everywhere['items'][1])->toMatchArray(['kind' => 'jobs', 'title' => 'Koupelna Vinohrady', 'subtitle' => 'Jan Dvořák'])
        ->and($everywhere['counts'])->toBe(['people' => 1, 'jobs' => 1, 'visits' => 0, 'memories' => 0, 'price_list' => 0, 'invoices' => 0, 'costs' => 0, 'quotes' => 0, 'credit_notes' => 0, 'payments' => 0, 'outbound_messages' => 0, 'notebook' => 0, 'agreements' => 0, 'papers' => 0])
        // Bez diakritiky i s překlepem, stejně jako hledání lidí.
        ->and(array_column($search($scene, ['query' => 'dvorak', 'kinds' => ['jobs']])['items'], 'address'))->toBe(["jobs/{$dvorak->jobId}"])
        ->and(array_column($search($scene, ['query' => 'Dvořk', 'kinds' => ['jobs']])['items'], 'address'))->toBe(["jobs/{$dvorak->jobId}"])
        // Firma B svého Dvořáka se zakázkou má a najde ji; firma A z ní nevidí nic.
        ->and(array_column($search($b, ['query' => 'Dvořák', 'kinds' => ['jobs']])['items'], 'address'))->toBe(["jobs/{$foreign->jobId}"])
        ->and(json_encode($everywhere, JSON_UNESCAPED_UNICODE))->not->toContain('Karlín')->not->toContain('Petr Dvořák');
});

it('hledání nad limit se ořízne: dvacet řádků, počet všech a rada zúžit; přesně limit bez rady; limit mimo meze srovná nástroj sám', function () {
    $scene = Appointments::scene();
    foreach (range(1, SearchRecordsTool::LIMIT) as $i) {
        People::create($scene->company, "Petr Novák {$i}", sprintf('+4207775550%02d', $i));
    }
    $atLimit = RecordTools::body(RecordTools::ask($scene, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']])['text']);
    People::create($scene->company, 'Petr Novák 21', '+420777555021');

    $over = RecordTools::body(RecordTools::ask($scene, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']])['text']);
    // Limit mimo meze brána podle schématu nepustí; nástroj ho drží i sám, proto volání rovnou.
    $run = RecordTools::run($scene, AssistantMode::Tradesman, $scene->tradesman());
    $direct = fn (int $limit): array => RecordTools::body(RecordTools::call($run, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people'], 'limit' => $limit])->text);

    expect($atLimit['items'])->toHaveCount(SearchRecordsTool::LIMIT)
        ->and($atLimit)->not->toHaveKey('more')
        ->and($over['items'])->toHaveCount(SearchRecordsTool::LIMIT)
        ->and($over['count'])->toBe(21)
        ->and($over['more'])->toStartWith('Dalších záznamů: 1.')->toContain('zúž dotaz')
        ->and($over)->not->toHaveKey('next_cursor')
        ->and($direct(1000)['items'])->toHaveCount(SearchRecordsTool::LIMIT)
        // Nula řádků by vypadala jako „nic takového není“, i když shody jsou.
        ->and($direct(0)['items'])->toHaveCount(1)
        ->and($direct(0)['count'])->toBe(21);
});

it('hledání napříč druhy rozdá limit všem druhům, žádný druh nezakryje ostatní', function () {
    ['scene' => $scene] = RecordTools::scene();

    $rows = RecordTools::body(RecordTools::ask($scene, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people', 'visits'], 'limit' => 4])['text']);
    $tight = RecordTools::body(RecordTools::ask($scene, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people', 'visits'], 'limit' => 2])['text']);

    expect(array_count_values(array_column($rows['items'], 'kind')))->toBe(['people' => 2, 'visits' => 2])
        ->and($rows['counts'])->toBe(['people' => 3, 'visits' => 3])
        ->and($rows['count'])->toBe(6)
        ->and($rows['more'])->toStartWith('Dalších záznamů: 2.')
        // Počty po druzích jsou všechny shody, ne řádky, které se do limitu vešly.
        ->and(array_count_values(array_column($tight['items'], 'kind')))->toBe(['people' => 1, 'visits' => 1])
        ->and($tight['counts'])->toBe(['people' => 3, 'visits' => 3]);
});

it('hledání bez slova (jen mezery) je chyba s radou, ne výpis všeho', function () {
    ['scene' => $scene] = RecordTools::scene();

    $result = RecordTools::ask($scene, SearchRecordsTool::NAME, ['query' => '   ']);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toStartWith('Bez slova se hledat nedá.')->toContain('list_records');
});

it('hledání zúžené člověkem nebo zakázkou: filtr dostanou druhy, které ho mají, ostatní jsou ve skipped', function () {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = RecordTools::scene();
    BlindFake::knows($adam->customerId, 'člověk z přípravy testu; Bára ho má z dřívějšího hledání, test hlídá zúžení filtrem');
    BlindFake::knows($adam->jobId, 'zakázka z přípravy testu; Bára ji má z dřívějšího hledání, test hlídá zúžení filtrem');

    $byPerson = RecordTools::body(RecordTools::ask($scene, SearchRecordsTool::NAME, ['query' => 'kotel', 'person_id' => $adam->customerId])['text']);
    $byJob = RecordTools::body(RecordTools::ask($scene, SearchRecordsTool::NAME, ['query' => 'Novák', 'job_id' => $adam->jobId])['text']);

    // Kotel mají všichni tři Novákové, návštěvu každý jednu: bez filtru by přišly všechny.
    expect(array_column($byPerson['items'], 'address'))->toBe(["jobs/{$adam->jobId}", "visits/{$visit}"])
        ->and(array_keys($byPerson['skipped']))->toEqualCanonicalizing(['people', 'price_list', 'costs', 'notebook'])
        ->and(array_column($byJob['items'], 'address'))->toBe(["visits/{$visit}"])
        ->and(array_keys($byJob['skipped']))->toEqualCanonicalizing(['people', 'jobs', 'price_list'])
        ->and($byJob['skipped']['jobs'])->toContain('job_id');
});

it('hledání v druhu, který šuplík nemá, je chyba s povolenými druhy, i když k němu přišel filtr', function () {
    ['scene' => $scene] = RecordTools::scene();
    // Brána takový druh podle schématu nepustí; nástroj ho odmítne i sám, ne že ho jen přeskočí.
    $run = RecordTools::run($scene, AssistantMode::Tradesman, $scene->tradesman());

    $result = RecordTools::call($run, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people', 'warranties'], 'from' => '2026-09-01']);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toContain('Druh záznamu warranties neexistuje')->toContain('Povolené druhy: people, jobs, visits, memories, price_list, invoices, costs, quotes, credit_notes, payments, outbound_messages, notebook, agreements, papers.');
});

it('faktury vidí jen vlastník: člen a Hlídač dostanou důvod, ne „nic není“, a hledání všude jde dál bez faktur (#52 B2)', function (string $who) {
    ['scene' => $scene] = RecordTools::scene();
    $member = Companies::user();
    Companies::addMember($scene->company, $member, 'member');
    $run = $who === 'člen'
        ? RecordTools::run($scene, AssistantMode::Tradesman, Actor::assistantFor($scene->company->id, $member->id))
        : RecordTools::run($scene, AssistantMode::Watcher);
    $owner = 'Záznamy druhu invoices vidí jen vlastník firmy';

    $listed = RecordTools::call($run, ListRecordsTool::NAME, ['kind' => 'invoices']);
    $read = RecordTools::call($run, GetRecordTool::NAME, ['address' => 'invoices/'.Str::uuid7()]);
    $only = RecordTools::call($run, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['invoices']]);
    $everywhere = RecordTools::call($run, SearchRecordsTool::NAME, ['query' => 'Novák']);
    $body = RecordTools::body($everywhere->text);

    expect($listed->isError)->toBeTrue()->and($listed->text)->toContain($owner)
        ->and($read->isError)->toBeTrue()->and($read->text)->toContain($owner)->toContain('Řekni řemeslníkovi')
        ->and($only->isError)->toBeFalse()->and(RecordTools::body($only->text)['skipped']['invoices'] ?? '')->toContain($owner)
        ->and($everywhere->isError)->toBeFalse()
        ->and($body['skipped']['invoices'] ?? '')->toContain($owner)
        ->and(array_column($body['items'], 'kind'))->toContain('people');
})->with(['člen', 'Hlídač']);

it('nic nenajde: prázdný výsledek s nápovědou, co zkusit, ne chyba', function (string $tool, array $input) {
    ['scene' => $scene] = RecordTools::scene();

    $result = RecordTools::ask($scene, $tool, $input);

    expect($result['error'])->toBeFalse()
        ->and(RecordTools::body($result['text'])['items'])->toBe([])
        ->and(RecordTools::body($result['text'])['hint'])->toStartWith('Nic takového v šuplíku není.')->toContain('jiný druh');
})->with([
    'hledání' => [SearchRecordsTool::NAME, ['query' => 'xyzzy']],
    'výpis' => [ListRecordsTool::NAME, ['kind' => 'jobs', 'filters' => ['from' => '2027-01-01']]],
]);

it('filtr, který nemá žádný z hledaných druhů: nehledalo se nikde a výsledek to řekne, ne „v šuplíku nic není“', function () {
    ['scene' => $scene] = RecordTools::scene();

    $result = RecordTools::ask($scene, SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people'], 'from' => '2026-09-01']);
    $body = RecordTools::body($result['text']);

    expect($result['error'])->toBeFalse()
        ->and($body['items'])->toBe([])
        ->and($body['hint'])->toStartWith('Nikde se nehledalo')
        ->and(array_keys($body['skipped']))->toEqualCanonicalizing(['people']);
});

it('filtr, který nemá jen některý druh, a jinde nic: výsledek netvrdí „v šuplíku nic není“, Novák mezi lidmi je', function () {
    ['scene' => $scene] = RecordTools::scene();

    $result = RecordTools::ask($scene, SearchRecordsTool::NAME, ['query' => 'Novák', 'from' => '2027-01-01']);
    $body = RecordTools::body($result['text']);

    expect($result['error'])->toBeFalse()
        ->and($body['items'])->toBe([])
        ->and($body['hint'])->toStartWith('Kde se hledalo, nic takového není.')->toContain('skipped')
        ->and($result['text'])->not->toContain('Nic takového v šuplíku není')
        ->and(array_keys($body['skipped']))->toEqualCanonicalizing(['people', 'price_list', 'credit_notes', 'outbound_messages', 'notebook', 'agreements']);
});

it('list_records stránkuje kurzorem bez duplicit a mezer', function () {
    ['scene' => $scene] = RecordTools::scene();
    $addresses = [];
    $cursor = null;
    $pages = 0;

    do {
        $page = RecordTools::body(RecordTools::ask($scene, ListRecordsTool::NAME, ['kind' => 'jobs', 'sort' => 'oldest', 'limit' => 2, ...($cursor === null ? [] : ['cursor' => $cursor])])['text']);
        expect(count($page['items']))->toBeLessThanOrEqual(2)->and($page['count'])->toBe(4);
        $addresses = [...$addresses, ...array_column($page['items'], 'address')];
        $cursor = $page['next_cursor'] ?? null;
        expect(array_key_exists('more', $page))->toBe($cursor !== null);
        if ($cursor !== null) {
            BlindFake::knows($cursor, 'kurzor z výsledku předchozí zprávy; další stránka je samostatný tah, kurzor z paměti bere ToolMemoryDrawerTest');
        }
    } while ($cursor !== null && ++$pages < 5);

    // Poslední stránka: počet je za celý výpis (4), na stránce jsou 2, a přesto je to konec.
    // Bez kurzoru nesmí tvrdit, že něco chybí (review #885 B1).
    expect($pages)->toBe(1)
        ->and($addresses)->toHaveCount(4)
        ->and(array_unique($addresses))->toHaveCount(4)
        ->and($page['items'])->toHaveCount(2)
        ->and(array_keys($page))->toEqualCanonicalizing(['items', 'count']);
});

it('list_records řadí od nejnovějšího, se sort oldest od nejstaršího; prázdný kurzor je první stránka', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    // Ostatní zakázky jsou z 1. 9., tahle z dneška (9. 11.).
    $newest = Jobs::create($scene->company, $adam->customerId, 'Kotel Dejvice, revize');
    $addresses = fn (array $input): array => array_column(RecordTools::body(RecordTools::ask($scene, ListRecordsTool::NAME, ['kind' => 'jobs', ...$input])['text'])['items'], 'address');

    expect($addresses([]))->toHaveCount(5)
        ->and($addresses([])[0])->toBe("jobs/{$newest}")
        ->and(array_last($addresses(['sort' => 'oldest'])))->toBe("jobs/{$newest}")
        ->and($addresses(['sort' => 'newest', 'cursor' => '']))->toBe($addresses([]));
});

it('list_records: abecední výpis lidí má pevné pořadí; sort k němu je chyba s radou a nic nevypíše', function (string $sort) {
    ['scene' => $scene] = RecordTools::scene();
    $input = ['kind' => 'people', 'filters' => ['order' => 'alphabetical']];

    $alphabetical = RecordTools::ask($scene, ListRecordsTool::NAME, $input);
    $sorted = RecordTools::ask($scene, ListRecordsTool::NAME, [...$input, 'sort' => $sort]);

    expect($alphabetical['error'])->toBeFalse()
        ->and(RecordTools::body($alphabetical['text'])['items'])->toHaveCount(4)
        ->and($sorted['error'])->toBeTrue()
        ->and($sorted['text'])->toContain('sort k němu nepatří, nic se nenačetlo');
})->with(['newest', 'oldest']);

it('list_records: když záznamy mezi stránkami ubudou, prázdné pokračování řekne konec výpisu, ne „v šuplíku nic není“', function () {
    ['scene' => $scene, 'customers' => [$adam, $bedrich]] = RecordTools::scene();
    Jobs::create($scene->company, $adam->customerId, 'Kotel Dejvice, revize');
    Jobs::create($scene->company, $adam->customerId, 'Kotel Dejvice, komín');
    $input = ['kind' => 'jobs', 'filters' => ['person_id' => $adam->customerId], 'limit' => 2];
    BlindFake::knows($adam->customerId, 'člověk z přípravy testu; Bára ho má z dřívějšího hledání, test hlídá stránkování');

    $first = RecordTools::body(RecordTools::ask($scene, ListRecordsTool::NAME, $input)['text']);
    BlindFake::knows($first['next_cursor'], 'kurzor z výsledku předchozí zprávy; další stránka je samostatný tah, kurzor z paměti bere ToolMemoryDrawerTest');
    // Než si Bára řekne o další stránku, Adamovy zakázky přejdou na jiného zákazníka.
    DB::connection(Connections::OWNER)->table('jobs')->where('customer_person_id', $adam->customerId)->update(['customer_person_id' => $bedrich->customerId]);
    $next = RecordTools::ask($scene, ListRecordsTool::NAME, [...$input, 'cursor' => $first['next_cursor']]);
    $body = RecordTools::body($next['text']);

    expect($first['items'])->toHaveCount(2)
        ->and($first['count'])->toBe(3)
        ->and($next['error'])->toBeFalse()
        ->and($body['items'])->toBe([])
        ->and($body['hint'])->toStartWith('Dál už nic není')->toContain('z předchozích stránek')
        ->and($next['text'])->not->toContain('Nic takového v šuplíku není');
});

it('list_records s filtrem mimo schéma druhu je chyba s povolenými poli a nic nevypíše', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    BlindFake::knows($adam->jobId, 'test posílá filtr, který lidé nemají, schválně: hlídá odmítnutí bez čtení');

    $result = RecordTools::ask($scene, ListRecordsTool::NAME, ['kind' => 'people', 'filters' => ['job_id' => $adam->jobId]]);
    $cursor = RecordTools::ask($scene, ListRecordsTool::NAME, ['kind' => 'people', 'cursor' => 'neni-kurzor']);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain('Povolená pole: role, group, order.')->toContain('nic se nenačetlo')
        ->and($cursor['error'])->toBeTrue()
        ->and($cursor['text'])->toContain('Kurzor není z předchozí stránky');
});

it('list_records s filtrem mimo schéma druhu do šuplíku vůbec nesáhne: žádný dotaz do tabulek', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    $run = RecordTools::run($scene, AssistantMode::Tradesman, $scene->tradesman());
    $reads = [];
    // Kontext firmy si jen nastaví `app.company_id` (select bez tabulky); čtení záznamů má `from`.
    // Že odmítnutí vzniká dřív než dotaz druhu, hlídá i tests/Integration/Drawer/RecordKindsTest.php.
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (str_contains($query->sql, ' from ')) {
            $reads[] = $query->sql;
        }
    });

    $refused = RecordTools::call($run, ListRecordsTool::NAME, ['kind' => 'people', 'filters' => ['job_id' => $adam->jobId]]);
    $refusedReads = $reads;
    // Kontrola měření: tentýž výpis bez cizího filtru tabulky čte.
    $listed = RecordTools::call($run, ListRecordsTool::NAME, ['kind' => 'people']);

    expect($refused->isError)->toBeTrue()
        ->and($refused->text)->toContain('Povolená pole: role, group, order.')
        ->and($refusedReads)->toBe([])
        ->and($listed->isError)->toBeFalse()
        ->and($reads)->not->toBeEmpty();
});

it('get_record s adresou jiné firmy: takový záznam není, nic z firmy B; hledání a výpis ji také nevidí', function () {
    ['scene' => $a, 'visits' => $visitsA] = RecordTools::scene();
    [$b, $visitB] = RecordTools::otherCompany($a);

    // Návštěva firmy B patří témuž řemeslníkovi (je členem obou firem): dělí ji jen hranice firmy.
    foreach ([$b->jobId, $b->customerId, $visitB] as $foreign) {
        BlindFake::knows($foreign, 'schválně poslané id jiné firmy: test hlídá, že ho firma tahu nenajde');
    }
    foreach (["jobs/{$b->jobId}", "people/{$b->customerId}", "visits/{$visitB}"] as $address) {
        $read = RecordTools::ask($a, GetRecordTool::NAME, ['address' => $address]);

        expect($read['error'])->toBeFalse()
            ->and(RecordTools::body($read['text']))->toBe(['record' => null, 'hint' => GetRecordTool::MISSING])
            ->and($read['text'])->not->toContain('Bubeneč')->not->toContain('Zdeněk');
    }

    $search = RecordTools::ask($a, SearchRecordsTool::NAME, ['query' => 'Bubeneč']);
    $list = RecordTools::ask($a, ListRecordsTool::NAME, ['kind' => 'jobs']);
    $visits = RecordTools::ask($a, ListRecordsTool::NAME, ['kind' => 'visits']);

    expect(RecordTools::body($search['text'])['items'])->toBe([])
        ->and(RecordTools::body($list['text'])['count'])->toBe(4)
        ->and($list['text'])->not->toContain('Bubeneč')
        ->and(array_column(RecordTools::body($visits['text'])['items'], 'address'))->toEqualCanonicalizing(array_map(fn (string $id) => "visits/{$id}", $visitsA))
        ->and(RecordTools::body($visits['text'])['count'])->toBe(3)
        ->and($visits['text'])->not->toContain($visitB)->not->toContain('Bubeneč')->not->toContain('Zdeněk')
        // Návštěva ve firmě B opravdu je: řemeslník ji tam má.
        ->and($b->load($visitB)->id)->toBe($visitB)
        // Firma B svůj záznam má: od firmy A ho dělí jen hranice firmy.
        ->and(Jobs::load($b->company, $b->jobId)->title)->toBe('Kotel Bubeneč');
});

it('adresa, která nemá tvar druh/uuid, je chyba s radou, ne prázdný záznam', function () {
    ['scene' => $scene] = RecordTools::scene();

    $result = RecordTools::ask($scene, GetRecordTool::NAME, ['address' => 'Kotel Dejvice']);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain('Adresa záznamu má tvar druh/uuid');
});

it('tah zákazníka ani hovor nástroje nemá: brána volání odmítne a nic se nenačte', function (string $tool, AssistantMode $mode) {
    ['scene' => $scene] = RecordTools::scene();
    Turns::registerTestModules();
    Proposals::registerTestModules();
    if ($mode === AssistantMode::Phone) {
        PhoneTestMode::register();
    }
    // Pevná adresa ze vstupu testu: zákazník ani hovor nástroj nemají, brána volání odmítne dřív, než by se četlo.
    BlindFake::knows(explode('/', RecordTools::INPUTS[GetRecordTool::NAME]['address'])[1], 'pevná adresa testu: tah nástroj nemá a brána ho odmítne');
    $model = FakeModel::swap([Reply::withToolCall($tool, RecordTools::INPUTS[$tool], id: 'call_records'), Reply::withText('Zeptám se řemeslníka.'), ReplyTurns::forcedFails()]);

    Turns::run($scene->company, HoldTurns::room($scene), $mode);
    $result = RecordTools::results($model)[0];

    expect(array_column(Turns::all($scene->company), 'mode'))->toBe([$mode->value])
        ->and(array_map(fn ($offered) => $offered->name, $model->prompts()[0]->tools))->not->toContain($tool)
        ->and($result['error'])->toBeTrue()
        ->and($result['text'])->toBe("Nástroj {$tool} tu nemáš. Pokračuj bez něj.")
        ->and(Turns::steps($scene->company))->toContain('gate_decision:reject')->not->toContain('gate_decision:execute');
})->with(array_keys(RecordTools::INPUTS))->with(['zákazník' => AssistantMode::Customer, 'hovor' => AssistantMode::Phone]);

it('Hlídač nástroje má: brána je pustí a čtou jen ve vlastní firmě', function () {
    ['scene' => $a, 'customers' => [$adam]] = RecordTools::scene();
    [$b] = RecordTools::otherCompany($a);
    // Bez modelu: volání jde přes bránu a rovnou do nástroje za aktéra, kterého dává režim.
    $run = RecordTools::run($a, AssistantMode::Watcher);
    $turn = $run->turn;
    $call = fn (string $tool, array $input): array => RecordTools::body(RecordTools::call($run, $tool, $input)->text);

    foreach (RecordTools::INPUTS as $tool => $input) {
        $verdict = CompanyContext::run($a->company->id, fn () => app(ToolGate::class)->decide(new ToolCall('call_watcher', $tool, json_encode($input, JSON_THROW_ON_ERROR)), $turn));

        expect($verdict->decision)->toBe(Verdict::Execute->value, $tool);
    }

    expect(array_column($call(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']])['items'], 'title'))->toBe(['Adam Novák', 'Bedřich Novák', 'Cyril Novák'])
        ->and($call(ListRecordsTool::NAME, ['kind' => 'jobs'])['count'])->toBe(4)
        ->and($call(GetRecordTool::NAME, ['address' => "jobs/{$adam->jobId}"])['record']['title'])->toBe('Kotel Dejvice')
        ->and($call(GetRecordTool::NAME, ['address' => "jobs/{$b->jobId}"]))->toBe(['record' => null, 'hint' => GetRecordTool::MISSING])
        ->and($call(SearchRecordsTool::NAME, ['query' => 'Bubeneč'])['items'])->toBe([])
        // TODO(#596): Hlídač za žádného uživatele nejedná, návštěvy proto zatím nevidí.
        ->and($call(ListRecordsTool::NAME, ['kind' => 'visits'])['items'])->toBe([]);
});

it('všechny tři jsou čtení, pro řemeslníka a Hlídače, a o zákazníkovi tahu nic netvrdí', function (string $tool) {
    $module = app(TurnTools::class)->get($tool);
    $turn = new AssistantTurn((string) Str::uuid7(), (string) Str::uuid7(), AssistantMode::Tradesman, CueSubject::COMPANY, (string) Str::uuid7(), null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    expect(ToolClasses::of($module))->toBe('read')
        ->and(array_map(fn (AssistantMode $mode) => $mode->value, $module->modes()))->toBe(['tradesman', 'watcher', 'drawer_search'])
        ->and($module->definition()->strict)->toBeFalse()
        ->and($module->person(new ToolCall('call_scope', $tool, json_encode(['person_id' => (string) Str::uuid7()], JSON_THROW_ON_ERROR)), $turn))->toBeNull();
})->with(array_keys(RecordTools::INPUTS));
