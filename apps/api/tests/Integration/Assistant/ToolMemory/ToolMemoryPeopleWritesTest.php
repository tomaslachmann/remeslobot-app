<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\ProposePersonMerge\ProposePersonMergeTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Proposals\Commands\MergePersons\MergePersonsCommand;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Paměť nástrojů u zápisů nad lidmi (#1667, rodič #1492): hledání, které vrátilo dva záznamy, a kandidáti, které nástroj
 * vrátil v dřívější zprávě, Bára ve druhé zprávě použije rovnou. Odvozený fake (id z bloku paměti v promptu, bez bloku
 * test spadne). Sloučení i zpráva zákazníkovi se dějí jen kartou: Bára nic nesloučí ani neodešle sama a pravdu o směru
 * a příjemci drží kód při zápisu. „Teď“ je pondělí 23. 11. 2026 10:00, druhá zpráva přijde v 10:04.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | hledání vrátí dva záznamy, pak „jo, slouč je“ | karta sloučení se správným směrem (from, into) z id v bloku, bez nového hledání |
 * | zpráva: dvě kandidátky, pak „ta s číslem na 777“ | `draft_customer_message` s `person_id` z bloku, karta jde té druhé |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    TimeTravel::to($this, '2026-11-23 10:00');
    Queue::fake();
    $this->scene = Appointments::scene();
    Turns::drainEvents();

    $this->body = fn (Prompt $prompt, string $tool): array => json_decode(explode("\n\n", ToolMemories::remembered($prompt, $tool)['result'])[0], true, flags: JSON_THROW_ON_ERROR)['body'];
    $this->secondMessage = fn () => TimeTravel::to($this, '2026-11-23 10:04');
    $this->cards = fn (string $type): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [$type])->where('status', 'pending')->orderBy('created_at')->get()
        ->map(fn (object $card) => json_decode($card->payload, true))->all());
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('hledání vrátí dva záznamy, pak „jo, slouč je“: karta sloučení se správným směrem z id v paměti, bez nového hledání', function () {
    $kept = People::create($this->scene->company, 'Jan Novák', '+420602111222');
    $merged = People::create($this->scene->company, 'Honza Novák', '+420777999888');
    ToolMemories::say($this->scene, 'Jan Novák a Honza Novák, nejsou to jedni?', Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']]));
    ($this->secondMessage)();

    $model = ToolMemories::say($this->scene, 'Jo, slouč je, zůstane Jan.', function (Prompt $prompt) {
        $rows = array_column(($this->body)($prompt, SearchRecordsTool::NAME)['items'], 'address', 'title');

        return Reply::withToolCall(ProposePersonMergeTool::NAME, ['from_person_id' => $rows['Honza Novák'], 'into_person_id' => $rows['Jan Novák']]);
    });

    [$text, $error] = ReplyTurns::results($model)[0];
    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and($error)->toBeFalse()
        ->and($text)->toStartWith(ProposeDecision::PENDING)
        ->and(array_map(fn (array $card) => $card['command']['input'], ($this->cards)(MergePersonsCommand::NAME)))->toBe([['from_person_id' => $merged, 'into_person_id' => $kept]]);
});

it('zpráva: dvě kandidátky, pak „ta s číslem na 777“: draft_customer_message s person_id z paměti, karta jde té druhé', function () {
    People::create($this->scene->company, 'Jana Nováková', '+420602555333');
    $jana = People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    Rooms::sms($this->scene->company, '+420602555333', 'Kdy dorazíte?');
    Rooms::sms($this->scene->company, '+420777555444', 'Dobrý den.');
    Turns::drainEvents();
    $text = 'Dnes přijdu asi o hodinu později.';
    ToolMemories::say($this->scene, 'Napiš Novákové, že přijdu později.', fn () => Reply::withToolCall(DraftCustomerMessageTool::NAME, ['name' => 'Nováková', 'text' => $text, 'claims' => TradesmanTurns::saidClaims($this->scene)]));
    $said = TradesmanTurns::lastSaid($this->scene);
    expect(($this->cards)('customer_reply'))->toBe([]);
    ($this->secondMessage)();

    ToolMemories::say($this->scene, 'Té s číslem na 777.', function (Prompt $prompt) use ($text, $said) {
        $chosen = array_values(array_filter(($this->body)($prompt, DraftCustomerMessageTool::NAME)['candidates'], fn (array $candidate) => str_contains((string) $candidate['identifier'], '777')));

        return Reply::withToolCall(DraftCustomerMessageTool::NAME, ['person_id' => $chosen[0]['person_id'], 'text' => $text, 'claims' => [['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => $said]]]);
    }, ReplyTurns::checkPasses());

    [$card] = ($this->cards)('customer_reply');
    expect($card['command']['input']['reply']['text'])->toBe($text)
        ->and($card['text'])->toContain('Jana Nováková, +420 777 555 444')
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('type', 'approval')->count()))->toBe(1)
        ->and(array_last(ToolMemories::records($this->scene->company))->input['person_id'])->toBe($jana);
});
