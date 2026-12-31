<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Assistant\Tools\PersonContact\PersonContactTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Rules;

/*
 * Nástroj `get_person_contact` (#704): řemeslník se Báry zeptá na telefon nebo e-mail člověka a dostane
 * ho. Jen čtení v rámci firmy tahu a jen v rozhovoru s řemeslníkem; víc shod vede k doptání, celý
 * seznam lidí nástroj nevydá. Od #1995 nese i fakt `contact` (co o člověku Bára ví a neví, bez hodnot) a otevřené
 * zakázky s adresou místa realizace (`open_jobs`).
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

/**
 * Tah, ve kterém model zavolá `get_person_contact`; vrátí, co dostal model jako výsledek, bez připojené
 * poznámky tahu o zbývajících voláních.
 *
 * @return array{text: string, error: bool}
 */
function contactCall(Appointments $scene, array $input): array
{
    $model = TradesmanTurns::ask($scene, 'Jaký má telefon?', [Reply::withToolCall(PersonContactTool::NAME, $input, id: 'call_contact'), Reply::withText('Tady je.')]);
    $result = ReplyTurns::toolResult($model, 'call_contact');
    $cut = strpos($result->content, "\n\nV tomto tahu");

    return ['text' => $cut === false ? $result->content : substr($result->content, 0, $cut), 'error' => $result->isError];
}

/**
 * Fakt `contact` (#1995) s výchozími hodnotami: bez kanálů, kontaktů a fakturačních údajů.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function contactFact(array $changes = []): array
{
    return [...['reachable_channels' => [], 'recorded' => [], 'unverified' => [], 'billing' => ['name' => false, 'address' => false, 'ico' => false, 'dic' => false]], ...$changes];
}

/** Tělo výsledku bez přehledu dohod (`autonomy`, #1618), ten má vlastní test. */
function contactBody(array $result): array
{
    $body = json_decode(explode("\n\n", $result['text'])[0], true, flags: JSON_THROW_ON_ERROR)['body'];
    unset($body['autonomy']);

    return $body;
}

it('na dotaz podle jména vrátí telefon a e-mail, nic dalšího', function () {
    $scene = Appointments::scene();
    $jana = People::create($scene->company, 'Jana Nováková', '+420777555444');
    People::run($scene->company, new AddPersonIdentifier($jana, 'email', 'Jana@Example.cz'));

    $result = contactCall($scene, ['name' => 'Nováková']);

    expect($result['error'])->toBeFalse()
        ->and(json_decode($result['text'], true)['source'])->toBe(PersonContactTool::NAME)
        ->and(contactBody($result))->toBe(['name' => 'Jana Nováková', 'identifiers' => [
            ['type' => 'phone', 'value' => '+420 777 555 444'],
            ['type' => 'email', 'value' => 'jana@example.cz'],
            // E-mail je mezi kanály, protože falešný ovladač v testech doručuje (#244); v produkci nedoručuje a kanál
            // se nenabídne (EmailTransportTest, not_delivering). Fakt bere kanály z téže nabídky jako odeslání.
        ], 'contact' => contactFact(['reachable_channels' => ['sms', 'email'], 'recorded' => ['email', 'phone']])]);
});

it('člověk bez telefonu i e-mailu vrátí prázdný seznam, ne vymyšlené číslo', function () {
    $scene = Appointments::scene();
    People::run($scene->company, new CreatePerson('Karel Dvořák', roles: [PersonRole::Customer]));

    expect(contactBody(contactCall($scene, ['name' => 'Karel Dvořák'])))->toBe(['name' => 'Karel Dvořák', 'identifiers' => [], 'contact' => contactFact()]);
});

it('kontakt, který člověk uvedl sám, řekne odděleně jako neověřený', function () {
    $scene = Appointments::scene();
    $karel = People::run($scene->company, new CreatePerson('Karel Novák', roles: [PersonRole::Customer]))->data['person_id'];
    People::run($scene->company, new RecordUnverifiedContact($karel, null, ['phone' => '602111222']));

    expect(contactBody(contactCall($scene, ['name' => 'Karel Novák'])))->toBe(['name' => 'Karel Novák', 'identifiers' => [], 'unverified_contacts' => [['type' => 'phone', 'value' => '+420 602 111 222']], 'contact' => contactFact(['unverified' => ['phone']])]);
});

it('víc shod dá kandidáty k doptání a person_id pak vybere jednoho', function () {
    $scene = Appointments::scene();
    $jana = People::create($scene->company, 'Jana Nováková', '+420777555444');
    People::create($scene->company, 'Eva Nováková', '+420777555333');

    $candidates = contactBody(contactCall($scene, ['name' => 'Nováková']));
    BlindFake::knows($jana, 'kandidát z výsledku první zprávy; druhý tah je samostatný, z paměti ho bere ToolMemoryPeopleTest');
    $chosen = contactBody(contactCall($scene, ['name' => 'Nováková', 'person_id' => $jana]));

    expect(array_column($candidates['candidates'], 'name'))->toBe(['Eva Nováková', 'Jana Nováková'])
        ->and($chosen['name'])->toBe('Jana Nováková')
        ->and($chosen['identifiers'])->toBe([['type' => 'phone', 'value' => '+420 777 555 444']]);
});

it('po doptání: znovu jméno s person_id z kandidátů vrátí jen vybraného člověka', function () {
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Nováková', '+420777555444');
    People::create($scene->company, 'Eva Nováková', '+420777555333');
    $candidates = contactBody(contactCall($scene, ['name' => 'Nováková']))['candidates'];
    $eva = $candidates[array_search('Eva Nováková', array_column($candidates, 'name'), true)]['person_id'];
    BlindFake::knows($eva, 'kandidát z výsledku první zprávy; druhý tah je samostatný, z paměti ho bere ToolMemoryPeopleTest');

    $result = contactCall($scene, ['name' => 'Nováková', 'person_id' => $eva]);

    expect($result['error'])->toBeFalse()
        ->and(contactBody($result))->toBe(['name' => 'Eva Nováková', 'identifiers' => [['type' => 'phone', 'value' => '+420 777 555 333']], 'contact' => contactFact(['reachable_channels' => ['sms'], 'recorded' => ['phone']])]);
});

it('shod nad limit: model dostane jen limit a pokyn doptat se; přesně limit bez pokynu', function () {
    $scene = Appointments::scene();
    foreach (range(1, PersonContactTool::LIMIT) as $i) {
        People::create($scene->company, "Petr Novák {$i}", '+42077755500'.$i);
    }
    $atLimit = contactCall($scene, ['name' => 'Novák']);
    People::create($scene->company, 'Petr Novák 6', '+420777555006');

    $over = contactCall($scene, ['name' => 'Novák']);

    expect(contactBody($atLimit)['candidates'])->toHaveCount(PersonContactTool::LIMIT)
        ->and($atLimit['text'])->not->toContain('Takových lidí je víc')
        ->and(contactBody($over)['candidates'])->toHaveCount(PersonContactTool::LIMIT)
        ->and($over['text'])->toContain('Takových lidí je víc');
});

it('„ukaž všechny“: bez jména nevydá nikoho a řekne Báře, ať se zeptá, koho hledá', function () {
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Nováková', '+420777555444');

    $result = contactCall($scene, ['name' => '  ']);

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toContain('koho hledá')
        ->and($result['text'])->not->toContain('+420');
});

it('person_id bez jména stačí: je to adresa z výsledku, nové hledání podle jména netřeba', function () {
    $scene = Appointments::scene();
    $jana = People::create($scene->company, 'Jana Nováková', '+420777555444');
    BlindFake::knows($jana, 'člověk z přípravy testu; Bára by ho v předchozí zprávě dohledala přes search_records, test ten krok vynechává');

    $result = contactCall($scene, ['person_id' => $jana]);

    expect($result['error'])->toBeFalse()
        ->and(contactBody($result)['name'])->toBe('Jana Nováková');
});

it('person_id, které není UUID, nikoho neurčuje: chyba jmenuje čtecí nástroj, tah pokračuje', function () {
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Nováková', '+420777555444');

    $result = contactCall($scene, ['name' => 'Jana Nováková', 'person_id' => 'neni-uuid']);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain(SearchRecordsTool::NAME)->not->toContain('+420');
});

it('prázdné jméno s platným person_id vrátí kontakt', function () {
    $scene = Appointments::scene();
    $jana = People::create($scene->company, 'Jana Nováková', '+420777555444');
    BlindFake::knows($jana, 'člověk z přípravy testu; Bára by ho v předchozí zprávě dohledala přes search_records, test ten krok vynechává');

    expect(contactBody(contactCall($scene, ['name' => '', 'person_id' => $jana])))
        ->toBe(['name' => 'Jana Nováková', 'identifiers' => [['type' => 'phone', 'value' => '+420 777 555 444']], 'contact' => contactFact(['reachable_channels' => ['sms'], 'recorded' => ['phone']])]);
});

it('prázdné jméno i prázdné person_id: Bára se zeptá, koho hledá', function () {
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Nováková', '+420777555444');

    $result = contactCall($scene, ['name' => '', 'person_id' => '']);

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toStartWith('Bez jména nikoho nedohledáš.');
});

it('člověk jiné firmy: nenajde ho jméno ani person_id', function () {
    $scene = Appointments::scene();
    $other = Companies::create('Cizí firma');
    $foreign = People::create($other, 'Jana Nováková', '+420777555444');
    BlindFake::knows($foreign, 'schválně poslané cizí id: test hlídá, že ho firma tahu nenajde');

    foreach ([['name' => 'Jana Nováková'], ['name' => 'Jana Nováková', 'person_id' => $foreign]] as $input) {
        $result = contactCall($scene, $input);

        expect($result['text'])->not->toContain('777')
            ->and($result['text'])->toContain(isset($input['person_id']) ? SearchRecordsTool::NAME : 'Nikoho takového');
    }
});

it('je čtení a jen v režimu řemeslníka', function () {
    $tool = app(TurnTools::class)->get(PersonContactTool::NAME);

    expect(ToolClasses::of($tool))->toBe('read')
        ->and(array_map(fn ($mode) => $mode->value, $tool->modes()))->toBe(['tradesman']);
});

it('u člověka s rozhovorem vrátí poslední zprávu v obalu historie s časem v pásmu firmy (#795)', function () {
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Nováková', '+420777555444');
    $first = Rooms::sms($scene->company, '+420777555444', 'Dobrý den, kape mi kohoutek.');
    $last = Rooms::sms($scene->company, '+420777555444', 'Ještě jednou děkuji.');
    // Tah běží v čase, který test neposune, proto je zpráva stará od skutečného „teď“: 20 dní a pár minut.
    $at = CarbonImmutable::now()->subDays(20)->subMinutes(5);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $first->messageId)->update(['created_at' => $at->subDays(90)->utc()->format('Y-m-d H:i:sP')]);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $last->messageId)->update(['created_at' => $at->utc()->format('Y-m-d H:i:sP')]);

    $body = contactBody(contactCall($scene, ['name' => 'Jana Nováková']));

    expect($body['last_message_age'])->toBe(['days' => 20, 'hours' => 480])
        ->and($body['last_message'])->toMatchArray([
            'source' => 'sms',
            'author' => 'customer',
            'received_at' => $at->setTimezone('Europe/Prague')->format('c'),
            'body' => 'Ještě jednou děkuji.',
        ])
        ->and(array_keys($body))->toEqualCanonicalizing(['name', 'identifiers', 'contact', 'last_message', 'last_message_age']);
});

it('člověk bez místnosti nemá last_message', function () {
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Nováková', '+420777555444');

    expect(contactBody(contactCall($scene, ['name' => 'Jana Nováková'])))->not->toHaveKey('last_message');
});

it('poslední zpráva, která k zákazníkovi nedošla (stažená, nedoručená), se přeskočí', function (string $status) {
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Nováková', '+420777555444');
    $first = Rooms::sms($scene->company, '+420777555444', 'Dobrý den, kape mi kohoutek.');
    // Odchozí zpráva vznikne akcí jako v aplikaci; stav, který určuje, jestli došla, a čas se přepíšou.
    $dropped = RecordingOutbound::write($scene->company, (string) $first->roomId);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $first->messageId)->update(['created_at' => '2026-10-01 08:00:00+00']);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $dropped)->update(['created_at' => '2026-10-02 08:00:00+00', 'status' => $status]);

    $body = contactBody(contactCall($scene, ['name' => 'Jana Nováková']));

    expect($body['last_message']['body'])->toBe('Dobrý den, kape mi kohoutek.');
})->with(['withdrawn', 'failed', 'undone']);

it('vrátí otevřené zakázky s adresou místa realizace: adresu uloženou u zakázky Bára vidí (#1995)', function () {
    $scene = Appointments::scene();
    $addressed = Jobs::create($scene->company, $scene->customerId, 'Podlaha Vinohradská', 'Vinohradská 112, Praha 3, třetí patro bez výtahu');
    BlindFake::knows($scene->customerId, 'zákazník z přípravy testu; Bára by ho dohledala přes search_records');

    $body = contactBody(contactCall($scene, ['person_id' => $scene->customerId]));

    $jobs = array_map(fn (array $job): array => array_intersect_key($job, array_flip(['id', 'title', 'has_address', 'job_site_address'])), $body['open_jobs']);

    expect($jobs)->toBe([
        ['id' => $scene->jobId, 'title' => 'Koupelna Nováková', 'has_address' => false, 'job_site_address' => null],
        ['id' => $addressed, 'title' => 'Podlaha Vinohradská', 'has_address' => true, 'job_site_address' => 'Vinohradská 112, Praha 3, třetí patro bez výtahu'],
    ])->and(array_keys($body['open_jobs'][0]))->toEqualCanonicalizing(['id', 'title', 'status', 'has_address', 'job_site_address']);
});

it('člověk bez otevřené zakázky nemá open_jobs', function () {
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Nováková', '+420777555444');

    expect(contactBody(contactCall($scene, ['name' => 'Jana Nováková'])))->not->toHaveKey('open_jobs');
});

it('fakt contact ukáže rozpor (ověřený i neověřený telefon) a které fakturační údaje má, bez hodnot (#1995)', function () {
    $scene = Appointments::scene();
    $jana = People::create($scene->company, 'Jana Nováková', '+420777555444');
    People::run($scene->company, new RecordUnverifiedContact($jana, null, ['phone' => '602111222', 'email' => 'jana@example.cz']));
    DB::connection(Connections::OWNER)->table('persons')->where('id', $jana)->update(['billing_city' => 'Praha', 'ico' => '27074358']);

    $result = contactCall($scene, ['name' => 'Jana Nováková']);

    expect(contactBody($result)['contact'])->toBe(contactFact([
        'reachable_channels' => ['sms'], 'recorded' => ['phone'], 'unverified' => ['email', 'phone'],
        'billing' => ['name' => false, 'address' => true, 'ico' => true, 'dic' => false],
    ]))->and(json_encode(contactBody($result)['contact']))->not->toContain('Praha')->not->toContain('27074358');
});

it('open_jobs nese i zakázku, která čeká na kontrolu řemeslníka: řemeslník ji zná (#1995, okraj 5)', function () {
    $scene = Appointments::scene();
    $held = Jobs::create($scene->company, $scene->customerId, 'Schody');
    Proposals::send($scene->company, new RaiseProposal('notice', 'room', HoldTurns::room($scene), ['text' => 'Zakázka ke kontrole.'], JobsUnderReview::key($held), about: About::noArea()->waiting()));
    BlindFake::knows($scene->customerId, 'zákazník z přípravy testu; Bára by ho dohledala přes search_records');

    expect(array_column(contactBody(contactCall($scene, ['person_id' => $scene->customerId]))['open_jobs'], 'id'))->toBe([$scene->jobId, $held]);
});

it('fakt contact ukáže fakturační jméno a DIČ, bez hodnot (#1995)', function () {
    $scene = Appointments::scene();
    $jana = People::create($scene->company, 'Jana Nováková', '+420777555444');
    DB::connection(Connections::OWNER)->table('persons')->where('id', $jana)->update(['billing_name' => 'Nováková Interiéry', 'dic' => 'CZ27074358']);

    $result = contactCall($scene, ['name' => 'Jana Nováková']);

    expect(contactBody($result)['contact']['billing'])->toBe(['name' => true, 'address' => false, 'ico' => false, 'dic' => true])
        ->and(json_encode(contactBody($result)['contact']))->not->toContain('Interi')->not->toContain('27074358');
});

it('nese, co je s Bárou u člověka domluvené: totéž `autonomy` a `agreements` jako čtení člověka (#1618)', function () {
    $scene = Appointments::scene();
    $jana = People::create($scene->company, 'Jana Nováková', '+420777555444');
    Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']);
    Rules::agree($scene->company, 'autonomy', 'person', $jana, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    Rules::agree($scene->company, 'never_initiate', 'person', $jana, Rules::COMPOSED, ['forbids' => true, 'topic' => 'papers']);

    $body = json_decode(explode("\n\n", contactCall($scene, ['name' => 'Nováková'])['text'])[0], true, flags: JSON_THROW_ON_ERROR)['body'];
    $record = CompanyContext::run($scene->company->id, fn () => app(RecordKinds::class)->readForModel("people/{$jana}", $scene->assistantFor()));

    expect($body['autonomy'])->toBe($record['autonomy'])
        ->and($body['never_initiate'])->toBe($record['never_initiate'])
        ->and($body['agreements'])->toBe($record['agreements'])
        // Potvrzení přijetí je částí zpráv: dohoda o zprávách platí i pro ně (ADR 0044, #56).
        ->and(array_column($body['autonomy'], 'only_for', 'area'))->toBe(['messages' => 'Jana Nováková', 'message_receipts' => 'Jana Nováková']);
});
