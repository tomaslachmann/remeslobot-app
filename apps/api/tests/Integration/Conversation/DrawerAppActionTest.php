<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AnswerContactQuestion\AnswerContactQuestionTool;
use App\Domain\Assistant\Tools\CancelCost\CancelCostTool;
use App\Domain\Assistant\Tools\ForgetMemory\ForgetMemoryTool;
use App\Domain\Assistant\Tools\Notebook\NotebookTool;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Events\ContactsChanged;
use App\Domain\Conversation\Kinds\AppAction\AppActionKind;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;
use App\Domain\Memories\Events\MemoryForgotten;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\DeviceInfo;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Contacts\ContactQuestions;
use Tests\Support\Contacts\ContactsGrant;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Memories;

/*
 * Úkony řemeslníka v Šuplíku a kontaktech udělané v aplikaci (#2203, ADR 0049 zásada 10): požadavek z telefonu dostane
 * jeden záznam `app_action` v jeho rozhovoru a Bára v dalším tahu čte fakta pod `tradesman_in_app`. Tentýž úkon přes
 * nástroj Báry záznam nedostane, odmítnutý ani prázdný úkon taky ne. Fakta se porovnávají celá, takže v nich kromě
 * ID a kódů nic být nemůže.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    TimeTravel::to($this, '2026-11-23 10:00');
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->company = $this->scene->company->id;
    $worker = $this->scene->workerId;
    $this->token = UserContext::run($worker, fn () => app(AccessTokens::class)->issue($worker, new DeviceInfo((string) Str::uuid7(), 'ios')));

    // Požadavek z telefonu; potom doběhnou konzumenti.
    $this->send = function (string $method, string $path, array $body = []): TestResponse {
        $response = $this->withToken($this->token)->json($method, "/api/companies/{$this->company}/{$path}", $body, IdempotencyKey::header());
        Turns::drainEvents();

        return $response;
    };
    $this->recorded = fn (): int => count(array_filter(TradesmanTurns::entries($this->scene), fn (array $entry) => $entry[0] === 'app_action'));
    // Úkony, jak je v dalším tahu dostane model, bez polí jádra: kdo (ověří se tady) a kdy.
    $this->told = function (): array {
        $prompt = TradesmanTurns::ask($this->scene, 'Co je nového?', [Reply::withText('Nic.')])->prompts()[0];

        return array_map(function (array $facts): array {
            expect($facts[AppActionKind::DONE_BY])->toBe(AppActionKind::DONE_BY_TRADESMAN);

            return array_diff_key($facts, [AppActionKind::DONE_BY => true, AppActionKind::DONE_AT => true]);
        }, TradesmanTurns::toldInApp($prompt->system));
    };
    $this->undo = function (string $change): TestResponse {
        $rows = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/steps")->assertOk()->json('items');
        $step = array_values(array_filter($rows, fn (array $row) => ($row['change'] ?? null) === $change))[0];

        return ($this->send)('POST', "drawer/steps/{$step['id']}/undo");
    };
});

afterEach(fn () => Turns::repairInserts());

it('vrácení kroků nákladu v Šuplíku Bára ví; totéž zrušení jejím nástrojem a nemožné vrácení záznam nemají', function () {
    $this->turns->turn('Přidej náklady za cestu 2000 Kč.', [Reply::withToolCall(RecordCostTool::NAME, [
        'job_id' => $this->scene->jobId, 'overhead' => false, 'total' => 2000, 'currency' => 'CZK', 'description' => 'cesta', 'purchased_on' => '2026-11-20',
    ], id: 'call_cost')]);
    $recorded = $this->turns->costIds()[0];
    ($this->undo)('cost_recorded')->assertOk();
    ($this->undo)('cost_recorded')->assertUnprocessable();

    $spoken = $this->turns->spoken(30000, 'parkování', job: false);
    $this->turns->turn('To parkování smaž.', [Reply::withToolCall(CancelCostTool::NAME, ['cost_id' => $spoken, 'restore' => false], id: 'call_cancel')]);
    Turns::drainEvents();
    expect(($this->recorded)())->toBe(1);

    ($this->undo)('cost_cancelled')->assertOk();

    expect(($this->recorded)())->toBe(2)
        ->and(($this->told)())->toBe([
            ['action' => 'cost_cancelled', 'cost_id' => $recorded, 'job_id' => $this->scene->jobId],
            ['action' => 'cost_restored', 'cost_id' => $spoken, 'job_id' => null],
        ]);
});

it('odpojení doložené účtenky vrácením kroku Bára ví', function () {
    $trip = $this->turns->spoken(200000, 'cesta');
    $file = $this->turns->png('doklad-k-ceste');
    $this->turns->read($file, $this->turns->receipt(['total' => 200000, 'job' => 'job', 'job_id' => $this->scene->jobId]), said: 'Tady je účtenka k cestě.');
    Turns::drainEvents();
    expect(($this->recorded)())->toBe(0);

    ($this->undo)('cost_receipt_attached')->assertOk();

    expect(($this->told)())->toBe([['action' => 'cost_receipt_detached', 'cost_id' => $trip, 'file_id' => $file]]);
});

it('odškrtnutí v Zápisníku Bára ví; odškrtnutí jejím nástrojem, věc beze změny a zrušená věc záznam nemají', function () {
    $add = fn (string $text): string => CompanyActions::run($this->scene->company, new AddNotebookEntry('Nákup', $text, null, null, null, 'conversation'), actor: $this->scene->tradesman())->data['entry_id'];
    [$silicone, $glue] = [$add('silikon'), $add('lepidlo')];
    BlindFake::knows($glue, 'záznam z přípravy testu; Bára ho má z výsledku zápisu, test ten krok vynechává');
    $tool = fn (string $state) => TradesmanTurns::ask($this->scene, 'Lepidlo mám.', [Reply::withToolCall(NotebookTool::NAME, [
        'entry_id' => $glue, 'list' => null, 'text' => null, 'quantity' => null, 'unit' => null, 'job_id' => null, 'from_quote' => false, 'state' => $state,
    ], id: 'call_note_'.$state), Reply::withText('Hotovo.')]);

    $tool('done');
    ($this->send)('PUT', "drawer/notebook/entries/{$silicone}/state", ['state' => 'done'])->assertOk();
    ($this->send)('PUT', "drawer/notebook/entries/{$silicone}/state", ['state' => 'done'])->assertOk();
    $tool('cancelled');
    ($this->send)('PUT', "drawer/notebook/entries/{$glue}/state", ['state' => 'done'])->assertUnprocessable();

    expect(($this->recorded)())->toBe(1)
        ->and(($this->told)())->toBe([['action' => 'notebook_entry_state_changed', 'entry_id' => $silicone, 'previous_state' => 'open', 'state' => 'done']]);
});

it('„zapomeň“ z aplikace Bára ví jedním záznamem i u paměti se starším zněním; její nástroj záznam nemá', function () {
    $company = $this->scene->company;
    $actor = $this->scene->tradesman();
    $old = Memories::id(Memories::remember($company, 'Klíče jsou pod rohožkou.', actor: $actor));
    $current = Memories::id(Memories::remember($company, 'Klíče jsou u sousedky.', supersedes: $old, actor: $actor));
    $other = Memories::id(Memories::remember($company, 'Lepidlo bereme u Nováka.', kind: 'preference', actor: $actor));
    TradesmanTurns::ask($this->scene, 'Tohle zapomeň.', [Reply::withToolCall(ForgetMemoryTool::NAME, ['address' => "memories/{$other}"], id: 'call_forget'), Reply::withText('Dobře.')]);
    Turns::drainEvents();
    expect(Memories::stored($company, $other)['text'])->toBeNull()
        ->and(($this->recorded)())->toBe(0);

    ($this->send)('POST', "memories/{$current}/forget")->assertNoContent();

    expect(Memories::stored($company, $old)['text'])->toBeNull()
        ->and(($this->recorded)())->toBe(1)
        ->and(($this->told)())->toBe([['action' => 'memory_forgotten', 'memory_id' => $current]]);
});

it('po „zapomeň“ z aplikace se zapomenutý text do dalšího tahu nedostane ani z paměti nástrojů', function () {
    $text = 'Zvonit dvakrát, mají psa.';
    TradesmanTurns::ask($this->scene, 'Zapiš si, jak to u nich chodí.', [Reply::withToolCall(RememberTool::NAME, [
        'subject' => 'none', 'kind' => 'fact', 'text' => $text, 'affects_customer_or_money' => false, 'about_money' => false,
    ], id: 'call_remember'), Reply::withText('Dobře.')]);
    Turns::drainEvents();
    // Všechno, co model v dalším tahu dostane: systém, stálá část i zprávy.
    $seen = function (string $at): string {
        TimeTravel::to($this, $at);

        return print_r(TradesmanTurns::ask($this->scene, 'Co je nového?', [Reply::withText('Nic.')])->prompts(), true);
    };
    $before = $seen('2026-11-23 10:04');
    preg_match('~memories/([0-9a-f-]{36})~', $before, $memory);

    ($this->send)('POST', "memories/{$memory[1]}/forget")->assertNoContent();

    // Před zapomenutím je text v paměti i ve vstupu `remember` z paměti nástrojů.
    expect(substr_count($before, $text))->toBeGreaterThan(1)
        ->and($seen('2026-11-23 10:08'))->not->toContain($text)->toContain('memory_forgotten');
});

it('událost starší verze, ze které úkon poznat nejde, Báře nic neřekne', function (TellsConversation $type, array $payload) {
    $now = CarbonImmutable::now();
    $event = new StoredEvent((string) Str::uuid7(), $this->company, 1, $type->name(), 1, $type->aggregate(), (string) Str::uuid7(), 'tradesman', $this->scene->workerId, (string) Str::uuid7(), $now, $this->scene->company->timezone->localDate($now), $payload, $type, true);

    expect($type->toldFacts([$event]))->toBe([]);
})->with([
    'paměť' => [new MemoryForgotten, []],
    'kontakty' => [new ContactsChanged, ['version' => 3]],
]);

it('u kontaktů Bára ví jen o změně přístupu včetně prvního importu; běžná, opakovaná ani zastaralá dávka záznam nemá', function () {
    $hashes = array_map(fn (string $seed) => hash('sha256', $seed), ['a', 'b', 'c']);
    $version = 0;
    $sync = function (string $access, array $added, array $removed = [], bool $reset = false) use (&$version): void {
        $version = ($this->send)('PUT', 'contacts', ['access' => $access, 'added' => $added, 'removed' => $removed, 'version' => $version, 'reset' => $reset])->assertOk()->json('version');
    };

    // Povolení přístupu je vlastní záznam, tady jde jen o záznamy synchronizace.
    ContactsGrant::give($this->company, $this->scene->workerId);
    Turns::drainEvents();
    $before = ($this->recorded)();

    $sync('none', []);
    $sync('all', $hashes);
    $sync('all', [hash('sha256', 'd')]);
    $sync('all', [], [$hashes[0]]);
    $sync('all', $hashes, reset: true);
    ($this->send)('PUT', 'contacts', ['access' => 'none', 'added' => [], 'removed' => [], 'version' => 0])->assertConflict();
    expect(($this->recorded)())->toBe($before + 1);

    $sync('limited', [$hashes[1]]);
    $sync('none', []);

    expect(array_slice(($this->told)(), $before))->toBe(array_map(fn (string $access) => ['action' => 'contacts_access_changed', 'access' => $access], ['all', 'limited', 'none']));
});

it('soukromé označení a odpověď na otázku z aplikace Bára ví bez člověka a čísla; odpověď jejím nástrojem záznam nemá', function () {
    $company = $this->scene->company;
    $worker = $this->scene->workerId;
    ContactsGrant::give($company->id, $worker);
    ($this->send)('PUT', 'contacts', ['access' => 'all', 'added' => [], 'removed' => [], 'version' => 0])->assertOk();
    $first = ContactQuestions::customer($company, '+420602555444', [$worker]);
    $second = ContactQuestions::customer($company, '+420602555445', [$worker]);
    ContactQuestions::offer($company, $worker, $first);
    ContactQuestions::offer($company, $worker, $second);
    Turns::drainEvents();
    $before = ($this->recorded)();
    BlindFake::knows($second, 'člověk z otázky; Bára ho má z pokynu v kontextu, test ten krok vynechává');

    TradesmanTurns::ask($this->scene, 'Ta je zákaznice.', [Reply::withToolCall(AnswerContactQuestionTool::NAME, ['person_id' => $second, 'use_for_work' => true], id: 'call_answer'), Reply::withText('Dobře.')]);
    Turns::drainEvents();
    expect(($this->recorded)())->toBe($before)
        ->and(CompanyContext::run($company->id, fn () => UserContext::run($worker, fn () => DB::table('contact_questions')->whereNull('use_for_work')->count())))->toBe(1);

    $hash = CompanyContext::run($company->id, fn () => app(ContactKeys::class)->hash($worker, '+420777000999'));
    // Druhé označení a zrušení už zrušeného nic nemění.
    foreach ([true, true, false, false] as $private) {
        ($this->send)('PUT', 'contacts/privacy', ['hmac' => $hash, 'private' => $private])->assertOk();
    }
    ($this->send)('PUT', "contacts/questions/{$first}", ['use_for_work' => false])->assertOk();
    ($this->send)('PUT', "contacts/questions/{$first}", ['use_for_work' => true])->assertUnprocessable();

    // První záznamy jsou povolení přístupu, synchronizace a dvě označení čísel z přípravy (běží za řemeslníka jako z aplikace).
    expect(array_slice(($this->told)(), $before))->toBe([
        ['action' => 'contact_privacy_changed', 'private' => true],
        ['action' => 'contact_privacy_changed', 'private' => false],
        ['action' => 'contact_question_answered', 'use_for_work' => false],
    ]);
});
