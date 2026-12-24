<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\PersonErasure\EraseTurnLog;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Company\Company;
use App\Domain\Conversation\Kinds\FileUser\ConversationFiles;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Files\Internal\Jobs\DeleteErasedContent;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\People\Actions\ErasePerson;
use App\Support\Tenancy\Connections;
use App\Support\Time\DatabaseClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\Proposals;

/*
 * Výmaz člověka a rozhovor řemeslníka s Bárou (#1569; zakladatel 24. 12. 2026: „Ano, smazat“). Tahy běží celé se slepým
 * fakem; tabulky se čtou pod vlastníkem schématu, mimo RLS. Jména a adresy jsou vymyšlené.
 *
 * | Záznam rozhovoru | Po výmazu |
 * |---|---|
 * | zpráva řemeslníka a odpověď Báry v tahu, kde nástroj dostal ID člověka nebo jeho zakázky | místo bez obsahu (`erased`) |
 * | tah, kde nástroj ID nedostal, ale vrátil člověka ve výsledku (hledání podle jména) | místo bez obsahu |
 * | tah, kde šla řeč o vymazaném i o jiném zákazníkovi | zmizí celý (volný text se nedělí) |
 * | tah o jiném zákazníkovi, tah bez nástroje | beze změny |
 * | tah, který kartu vymazaného založil | místo bez obsahu, i bez ID v nástrojích |
 * | tah o zakázce z doby, kdy byla jeho, a tah o ní po přepsání na jiného zákazníka | první zmizí, druhý zůstane |
 * | místo karty vymazaného, věta řemeslníka k ní a odpověď Báry na ni | místo bez obsahu a bez odkazu na kartu |
 * | fotka poslaná v takovém tahu | záznam bez obsahu, soubor smazaný, obsah z úložiště po potvrzení |
 * | fotka z jiného tahu | zůstane |
 * | rozhovor kolegy z téže firmy | stejně jako rozhovor toho, kdo maže |
 * | rozhovor jiné firmy, i když nástroj dostal stejné ID | beze změny |
 * | pořadí (`seq`), ID záznamu a tahu | zůstanou |
 * | výmaz puštěný znovu po obnově ze zálohy | smaže totéž, jinak nic |
 */
uses(CleanDatabase::class);

const TALK_PHONE = '731000222';
const TALK_WORDS = ['Horákov', 'Lipov'];

beforeEach(function () {
    DatabaseClock::reset();
    // Skutečný režim řemeslníka: odpovědi Báry jdou do rozhovoru jako v provozu.
    TradesmanTurns::install();
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    Queue::fake([EraseTurnLog::class, DeleteErasedContent::class, ScanFileObject::class]);
    $this->scene = Appointments::scene(phone: TALK_PHONE);
});

/**
 * Záznamy rozhovoru člena `$userId` pod vlastníkem schématu, v pořadí.
 *
 * @return list<array{id: string, seq: int, kind: string, body: array<string, mixed>, proposal_id: ?string, step_id: ?string, turn_id: ?string}>
 */
function talk(Company $company, string $userId): array
{
    return DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', $company->id)->where('user_id', $userId)->orderBy('seq')
        ->get(['id', 'seq', 'kind', 'body', 'proposal_id', 'step_id', 'turn_id'])
        ->map(fn (object $row): array => [...(array) $row, 'body' => (array) json_decode((string) $row->body, true)])->all();
}

/**
 * Texty, které v rozhovoru scény zbyly, v pořadí.
 *
 * @return list<string>
 */
function talkTexts(Appointments $scene): array
{
    return array_values(array_filter(array_map(fn (array $entry) => $entry['body']['text'] ?? null, talk($scene->company, $scene->workerId))));
}

/** V kolika záznamech rozhovorů firmy je některé ze slov vymazaného. */
function talkMentions(Company $company): int
{
    return DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', $company->id)
        ->where(fn ($rows) => array_map(fn (string $word) => $rows->orWhereRaw('conversation_entries::text like ?', ["%{$word}%"]), TALK_WORDS))->count();
}

/** Řemeslník scény něco napíše a Bára se v tahu podívá na záznamy `$addresses`, než odpoví `$answer`. */
function askAbout(Appointments $scene, string $said, array $addresses, string $answer): void
{
    foreach ($addresses as $address) {
        BlindFake::knows((string) RecordAddress::idOf($address), 'záznam z přípravy testu; v rozhovoru ho Bára má z hledání, test ten krok vynechává');
    }
    TradesmanTurns::ask($scene, $said, [...array_map(fn (string $address) => Reply::withToolCall(GetRecordTool::NAME, ['address' => $address]), $addresses), Reply::withText($answer)]);
    Turns::drainEvents();
}

function eraseFromTalk(Appointments $scene, ?string $personId = null): void
{
    $result = CompanyActions::run($scene->company, new ErasePerson($personId ?? $scene->customerId), actor: $scene->tradesman());

    expect($result->ok())->toBeTrue($result->reason ?? '')->and($result->data['erased'])->toBeTrue();
    Turns::drainEvents();
    // Paměť nástrojů a záznamy volání modelu maže po potvrzeném výmazu job, který konzument zařadil.
    Queue::pushed(EraseTurnLog::class)->each(fn (EraseTurnLog $job) => app()->call([$job, 'handle']));
}

it('z rozhovoru zmizí tahy, ve kterých Bára pracovala s vymazaným nebo s jeho zakázkou; tah o obou zákaznících celý, ostatní zůstanou', function () {
    $scene = $this->scene;
    $other = $scene->otherCustomer();
    ToolMemories::say($scene, 'Co mám zítra?');
    askAbout($scene, 'Co víš o Horákové z Lipové?', ["people/{$scene->customerId}"], 'Horáková je z Lipové.');
    askAbout($scene, 'A co koupelna v Lipové?', ["jobs/{$scene->jobId}"], 'Koupelna u Horákové čeká na obklad.');
    askAbout($scene, 'Porovnej Horákovou a souseda.', ["people/{$scene->customerId}", "people/{$other->customerId}"], 'Horákovou i souseda máš v lidech.');
    askAbout($scene, 'Co soused?', ["people/{$other->customerId}"], 'Souseda máš v lidech.');
    $before = talk($scene->company, $scene->workerId);
    expect(talkMentions($scene->company))->toBe(6);

    eraseFromTalk($scene);

    $after = talk($scene->company, $scene->workerId);
    $erased = array_values(array_filter($after, fn (array $entry) => $entry['kind'] === 'erased'));
    expect(talkMentions($scene->company))->toBe(0)
        ->and(talkTexts($scene))->toBe(['Co mám zítra?', 'Hotovo.', 'Co soused?', 'Souseda máš v lidech.'])
        // Místo zůstává: pořadí, ID záznamu a tahu se nemění, obsah a odkazy jsou pryč.
        ->and(array_map(fn (array $entry) => [$entry['id'], $entry['seq'], $entry['turn_id']], $after))->toBe(array_map(fn (array $entry) => [$entry['id'], $entry['seq'], $entry['turn_id']], $before))
        ->and(count($erased))->toBeGreaterThanOrEqual(6)
        ->and(array_unique(array_map(fn (array $entry) => [$entry['body'], $entry['proposal_id'], $entry['step_id']], $erased), SORT_REGULAR))->toBe([[[], null, null]])
        // Co zbylo, je beze změny.
        ->and(array_values(array_filter($after, fn (array $entry) => $entry['kind'] !== 'erased')))->toEqual(array_values(array_filter($before, fn (array $entry) => ! in_array($entry['id'], array_column($erased, 'id'), true))));

    // Aplikace dostane místo bez textu, bloku a karty; Bára ho v dalším tahu nedostane vůbec.
    $shown = array_values(array_filter(TradesmanTurns::api($scene), fn (array $entry) => $entry['kind'] === 'erased'));
    expect(array_unique(array_map(fn (array $entry) => [$entry['author'], $entry['text'], $entry['block'], $entry['proposal_id'], $entry['step_id']], $shown), SORT_REGULAR))->toBe([['assistant', null, null, null, null]]);
    $model = ToolMemories::say($scene, 'A co dnes?');
    // Slova jen ze smazaných zpráv a bez diakritiky (jména z testu jsou i v popisech nástrojů; historie může být JSON
    // s escapovanými znaky). Při nálezu ukáže okolí.
    $seen = print_r($model->prompts(), true);
    $around = fn (string $word): string => ($at = strpos($seen, $word)) === false ? '' : substr($seen, max(0, $at - 300), 600);
    expect([$around('A co koupelna'), $around('obklad'), $around('Porovnej')])->toBe(['', '', ''])
        ->and($seen)->toContain('Souseda');
});

it('tah, kde nástroj ID nedostal, ale vymazaného vrátil ve výsledku, zmizí taky; stopa volání jsou jen ID', function () {
    $scene = $this->scene;
    $dvorak = RecordTools::customer($scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    TradesmanTurns::ask($scene, 'Kde mám Dvořáka?', [Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Dvořák', 'kinds' => ['people']]), Reply::withText('Dvořáka máš v lidech.')]);
    Turns::drainEvents();
    $traces = DB::connection(Connections::OWNER)->table('assistant_turn_steps')->where('company_id', $scene->company->id)->whereNotNull('record_ids')->pluck('record_ids', 'kind')->all();
    expect(array_keys($traces))->toBe(['tool_result'])
        ->and(json_decode((string) $traces['tool_result'], true))->toContain($dvorak->customerId);

    eraseFromTalk($scene, $dvorak->customerId);

    expect(talkTexts($scene))->toBe([])
        ->and(array_unique(array_column(talk($scene->company, $scene->workerId), 'kind')))->toBe(['erased']);
});

it('místo karty vymazaného, věta řemeslníka k ní i odpověď Báry na ni zmizí; karta, která se ho netýká, zůstane na místě', function () {
    $scene = $this->scene;
    $card = fn (string $type, array $payload): string => Proposals::id(Proposals::raise($scene->company, $type, $payload, $scene->workerId, subjectType: 'conversation'));
    $his = $card('notice', ['text' => 'Poptávka: Horáková, koupelna v Lipové.', 'job_id' => $scene->jobId]);
    $own = $card('question', ['kind' => 'text', 'text' => 'Mám ti ráno připomenout nákup?', 'options' => ['ano']]);
    foreach ([$his, $own] as $proposalId) {
        expect(Conversations::append($scene->system(), $scene->workerId, 'proposal_ref', [], proposalId: $proposalId)->ok())->toBeTrue();
    }
    // Řemeslník odpoví větou ke kartě: jeho zpráva kartu nese a Bára na ni odpoví v tahu bez nástroje.
    expect(Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Tu poptávku od Horákové odlož.'], proposalId: $his)->ok())->toBeTrue();
    FakeModel::swap([Reply::withText('Poptávku Horákové jsem odložila.')]);
    TradesmanTurns::run($scene);
    Turns::drainEvents();
    expect(talkTexts($scene))->toBe(['Tu poptávku od Horákové odlož.', 'Poptávku Horákové jsem odložila.']);

    eraseFromTalk($scene);

    $after = talk($scene->company, $scene->workerId);
    expect(talkTexts($scene))->toBe([])
        ->and(array_values(array_filter(array_column($after, 'proposal_id'))))->toBe([$own])
        ->and(array_column(array_filter($after, fn (array $entry) => $entry['proposal_id'] === $own), 'kind'))->toBe(['proposal_ref'])
        ->and(array_count_values(array_column($after, 'kind'))['erased'])->toBeGreaterThanOrEqual(3);
});

it('tah, který kartu vymazaného založil, zmizí, i když žádný nástroj jeho ID nedostal', function () {
    $scene = $this->scene;
    ToolMemories::say($scene, 'Zapiš poptávku od Horákové z Lipové.');
    $turnId = (string) collect(talk($scene->company, $scene->workerId))->pluck('turn_id')->filter()->last();
    $card = Proposals::make('notice', ['text' => 'Poptávka: Horáková, koupelna v Lipové.', 'job_id' => $scene->jobId], $scene->workerId, subjectType: 'conversation', turnId: $turnId);
    expect(Proposals::send($scene->company, $card)->ok())->toBeTrue();
    Turns::drainEvents();
    expect(talkTexts($scene))->toBe(['Zapiš poptávku od Horákové z Lipové.', 'Hotovo.']);

    eraseFromTalk($scene);

    expect(talkTexts($scene))->toBe([])
        ->and(array_unique(array_column(talk($scene->company, $scene->workerId), 'kind')))->toBe(['erased']);
});

it('zakázka přepsaná před výmazem na jiného zákazníka: zmizí jen tahy z doby, kdy byla jeho', function () {
    $scene = $this->scene;
    $other = $scene->otherCustomer();
    askAbout($scene, 'Co koupelna v Lipové?', ["jobs/{$scene->jobId}"], 'Koupelna v Lipové čeká na obklad.');
    expect(Jobs::run($scene->company, new ChangeJobCustomer($scene->jobId, $other->customerId, Jobs::load($scene->company, $scene->jobId)->version))->ok())->toBeTrue();
    askAbout($scene, 'A teď ta koupelna?', ["jobs/{$scene->jobId}"], 'Koupelna je teď souseda.');

    eraseFromTalk($scene);

    expect(talkTexts($scene))->toBe(['A teď ta koupelna?', 'Koupelna je teď souseda.']);
});

it('fotka poslaná v tahu o vymazaném zmizí i ze souborů a z úložiště; fotka z jiného tahu zůstane', function () {
    $scene = $this->scene;
    $photo = function (string $suffix, ?string $text) use ($scene): string {
        $entry = (string) Str::uuid7();
        expect(app(ConversationFiles::class)->append($scene->tradesman(), $entry, FileFixtures::stream(FileFixtures::png($suffix)), $text)->ok())->toBeTrue();

        return (string) collect(talk($scene->company, $scene->workerId))->firstWhere('id', $entry)['body']['file_id'];
    };
    $kept = $photo('ucet', null);
    FakeModel::swap([Reply::withText('Účtenku mám.')]);
    TradesmanTurns::run($scene);
    $gone = $photo('lipova', 'Fotka koupelny u Horákové v Lipové.');
    BlindFake::knows($scene->jobId, 'zakázka z přípravy testu; v rozhovoru ji Bára má z hledání');
    FakeModel::swap([Reply::withToolCall(GetRecordTool::NAME, ['address' => "jobs/{$scene->jobId}"]), Reply::withText('Fotku jsem si prohlédla.')]);
    TradesmanTurns::run($scene);
    Turns::drainEvents();
    $files = fn (): array => DB::connection(Connections::OWNER)->table('files')->where('company_id', $scene->company->id)->whereIn('id', [$kept, $gone])->pluck('id')->all();
    expect($files())->toEqualCanonicalizing([$kept, $gone]);

    eraseFromTalk($scene);

    expect($files())->toBe([$kept])
        ->and(talkTexts($scene))->toBe(['Účtenku mám.'])
        ->and(array_column(array_filter(talk($scene->company, $scene->workerId), fn (array $entry) => $entry['kind'] === 'file_user'), 'body'))->toHaveCount(1);
    Queue::assertPushed(DeleteErasedContent::class, 1);
});

it('smaže i rozhovor kolegy z téže firmy; rozhovor jiné firmy nechá, i když v něm nástroj dostal stejné ID', function () {
    $scene = $this->scene;
    $colleague = new Appointments($scene->company, Proposals::tradesman($scene->company), $scene->customerId, $scene->jobId);
    $foreign = Appointments::scene(phone: '602999888');
    askAbout($colleague, 'Kdy jdu k Horákové do Lipové?', ["people/{$scene->customerId}"], 'Horákovou z Lipové máš v lidech.');
    askAbout($foreign, 'Znám nějakou Horákovou z Lipové?', ["people/{$scene->customerId}"], 'Horákovou z Lipové v lidech nemáš.');
    $foreignBefore = talk($foreign->company, $foreign->workerId);

    eraseFromTalk($scene);

    expect(talkTexts($colleague))->toBe([])
        ->and(talkMentions($scene->company))->toBe(0)
        ->and(talk($foreign->company, $foreign->workerId))->toEqual($foreignBefore)
        ->and(talkMentions($foreign->company))->toBe(2);
});

it('výmaz puštěný znovu po obnově ze zálohy smaže totéž: stopa, podle které tahy najde, výmaz přežila', function () {
    $scene = $this->scene;
    askAbout($scene, 'Co víš o Horákové z Lipové?', ["people/{$scene->customerId}"], 'Horáková je z Lipové.');
    ToolMemories::say($scene, 'Co mám zítra?');
    $owner = DB::connection(Connections::OWNER);
    $backup = $owner->table('conversation_entries')->where('company_id', $scene->company->id)->get(['id', 'kind', 'body', 'step_id'])->all();
    eraseFromTalk($scene);
    $erased = talk($scene->company, $scene->workerId);
    expect(talkMentions($scene->company))->toBe(0);

    // Obnova ze zálohy vrátí záznamy i člověka do stavu před výmazem; výmaz se pak pouští znovu (zásada 6).
    foreach ($backup as $row) {
        $owner->table('conversation_entries')->where('id', $row->id)->update(['kind' => $row->kind, 'body' => $row->body, 'step_id' => $row->step_id]);
    }
    $owner->table('persons')->where('id', $scene->customerId)->update(['erased_at' => null]);
    expect(talkMentions($scene->company))->toBe(2);

    eraseFromTalk($scene);

    expect(talk($scene->company, $scene->workerId))->toEqual($erased)
        ->and(talkTexts($scene))->toBe(['Co mám zítra?', 'Hotovo.']);
});
