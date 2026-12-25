<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\PersonErasure\EraseTurnLog;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Company\Company;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Actions\AttachEntryThinking;
use App\Domain\Conversation\Actions\KeepChangeSentence;
use App\Domain\Conversation\Actions\KeepConversationSummary;
use App\Domain\Conversation\Actions\ReserveChangeSentence;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Domain\Drawer\Searches\Actions\AdvanceDrawerSearch;
use App\Domain\Drawer\Searches\Actions\StartDrawerSearch;
use App\Domain\People\Actions\ErasePerson;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use App\Support\Time\DatabaseClock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversation\ChangeSentences;
use Tests\Support\Conversation\ConversationSummaries;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Výmaz člověka a texty rozhovoru a hledání ve vstupech příkazů (#1570, ADR 0040). Vstupy se čtou pod vlastníkem
 * schématu, mimo RLS. Jména a adresy jsou vymyšlené.
 *
 * | Vstup příkazu | Po výmazu |
 * |---|---|
 * | `AppendEntry` a `AttachEntryThinking` k záznamu, který výmaz z rozhovoru smazal | bez obsahu a bez přemýšlení, ID a druh zůstanou |
 * | tytéž k záznamu, který zůstal (jiný zákazník) | beze změny |
 * | odmítnutý `AppendEntry` (záznam nevznikl) | bez obsahu |
 * | přemýšlení, které dorazí až po výmazu | odmítne se a ve vstupu nezůstane |
 * | shrnutí, věta o změnách, otázka, průběh a odpověď hledání, všech členů firmy | prázdný vstup |
 * | uložená věta o změnách | smazaná |
 * | shrnutí, věta nebo odpověď hledání, které se skládaly přes výmaz | neuloží se a ve vstupu nezůstanou |
 * | věta, která se skládala přes výmaz, a jiná příprava mezitím založila novou rezervaci | neuloží se a ve vstupu nezůstane |
 * | věta, která se zapisuje ve chvíli výmazu | výmaz na ni počká a smaže ji i ze vstupu |
 * | tytéž vstupy jiné firmy | beze změny |
 */
uses(CleanDatabase::class);

const DERIVED_WRITERS = [KeepConversationSummary::class, KeepChangeSentence::class, StartDrawerSearch::class, AdvanceDrawerSearch::class];

beforeEach(function () {
    DatabaseClock::reset();
    TradesmanTurns::install();
    Queue::fake([EraseTurnLog::class, RunAssistantTurn::class]);
    $this->scene = Appointments::scene(phone: '731000333');
});

/**
 * Vstupy příkazů typu `$type` ve firmě v pořadí, jak vznikly.
 *
 * @return list<array<string, mixed>>
 */
function inputsOf(Company $company, string $type): array
{
    return DB::connection(Connections::OWNER)->table('action_invocations')->where('company_id', $company->id)->where('command_type', $type)->orderBy('id')
        ->pluck('input')->map(fn (string $input): array => json_decode($input, true))->all();
}

function eraseWithInputs(Appointments $scene): void
{
    $result = CompanyActions::run($scene->company, new ErasePerson($scene->customerId), actor: $scene->tradesman());

    expect($result->ok())->toBeTrue($result->reason ?? '')->and($result->data['erased'])->toBeTrue();
}

/** Akce v rozhovoru nebo hledání člena `$userId` v jeho kontextu. */
function asMember(string $userId, Actor $actor, Action $action): Result
{
    return UserContext::run($userId, fn () => app(Actions::class)->run($actor, $action));
}

/** Zapíše za člena `$userId` shrnutí, větu o změnách a hledání s průběhem a odpovědí; vrátí ID hledání. */
function writeDerivedTexts(Company $company, string $userId): string
{
    $system = Actor::system($company->id);
    expect(ConversationSummaries::keep($company->id, $userId, 1, 4, 'Horáková z Lipové chce opravit kohout.')->ok())->toBeTrue()
        ->and(asMember($userId, $system, new ReserveChangeSentence($userId, '2026-11-09', 20))->ok())->toBeTrue()
        ->and(asMember($userId, $system, new KeepChangeSentence($userId, str_repeat('a', 64), 'Od rána psala Horáková.', erasuresBefore: 0))->ok())->toBeTrue();
    $search = (string) asMember($userId, Actor::tradesman($company->id, $userId), new StartDrawerSearch($userId, 'Co dlužím Horákové?', 'people'))->data['search_id'];
    $turn = (string) Str::uuid7();
    foreach ([AdvanceDrawerSearch::status($search, $turn, 'Dívám se na Horákovou.'), AdvanceDrawerSearch::answered($search, $turn, 'Horákové nedlužíš nic.', [['title' => 'Horáková']])] as $step) {
        expect(asMember($userId, Actor::assistantFor($company->id, $userId), $step)->ok())->toBeTrue();
    }

    return $search;
}

it('obsah smazaných záznamů rozhovoru a přemýšlení u nich zmizí i ze vstupů příkazů; záznamy o jiném zákazníkovi je mají dál', function () {
    $scene = $this->scene;
    $other = $scene->otherCustomer();
    $blocks = [];
    foreach ([[$scene->customerId, 'Horáková'], [$other->customerId, 'Soused']] as [$personId, $name]) {
        BlindFake::knows($personId, 'záznam z přípravy testu; v rozhovoru ho Bára má z hledání, test ten krok vynechává');
        TradesmanTurns::ask($scene, "Co víš, {$name}?", [Reply::withToolCall(GetRecordTool::NAME, ['address' => "people/{$personId}"]), Reply::withText("{$name} je v lidech.")]);
        Turns::drainEvents();
        $turnId = (string) DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', $scene->company->id)->whereNotNull('turn_id')->orderByDesc('seq')->value('turn_id');
        foreach ([true, false] as $thought) {
            $blocks[$name][] = $block = (string) Conversations::append($scene->assistantFor(), $scene->workerId, 'block', Conversations::block(), turnId: $turnId)->data['entry_id'];
            if ($thought) {
                expect(asMember($scene->workerId, $scene->assistantFor(), new AttachEntryThinking($block, new EntryThinking("{$name} čeká.", 900)))->ok())->toBeTrue();
            }
        }
    }
    // Odmítnutý zápis záznam nemá: nejde z něj poznat, o kom je.
    $refused = Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Horákové už nepiš.'], proposalId: (string) Str::uuid7());
    expect($refused->rejectionCode(''))->toBe('unknown_proposal');
    $before = inputsOf($scene->company, AppendEntry::class);

    eraseWithInputs($scene);

    $gone = DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', $scene->company->id)->where('kind', 'erased')->pluck('id')->all();
    expect($gone)->toContain(...$blocks['Horáková'])->not->toContain(...$blocks['Soused'])
        ->and(inputsOf($scene->company, AppendEntry::class))->toBe(array_map(
            fn (array $input): array => in_array($input['entryId'], $gone, true) || $input['proposalId'] !== null ? [...$input, 'body' => null] : $input,
            $before,
        ))
        ->and(json_encode(inputsOf($scene->company, AppendEntry::class), JSON_UNESCAPED_UNICODE))->not->toContain('Horák')->toContain('Soused je v lidech.')
        ->and(array_column(inputsOf($scene->company, AttachEntryThinking::class), 'thinking', 'entryId'))->toBe([
            $blocks['Horáková'][0] => null,
            $blocks['Soused'][0] => ['text' => 'Soused čeká.', 'durationMs' => 900],
        ]);

    // Přemýšlení, které dorazí až po výmazu, se k místu po záznamu nezapíše a nezůstane ani ve vstupu.
    $late = UserContext::run($scene->workerId, fn () => app(Conversation::class)->attachThinking($scene->assistantFor(), new AttachEntryThinking($blocks['Horáková'][1], new EntryThinking('Horáková čeká.', 5))));
    $inputs = inputsOf($scene->company, AttachEntryThinking::class);
    expect($late->ok())->toBeFalse()
        ->and(end($inputs))->toBe([]);
});

it('shrnutí, věta o změnách a hledání zmizí i ze vstupů příkazů všech členů firmy; jiné firmě zůstanou', function () {
    $scene = $this->scene;
    $colleague = Proposals::tradesman($scene->company);
    $foreign = Appointments::scene(phone: '602999888');
    foreach ([[$scene->company, $scene->workerId], [$scene->company, $colleague], [$foreign->company, $foreign->workerId]] as [$company, $userId]) {
        writeDerivedTexts($company, $userId);
    }
    $foreignInputs = array_map(fn (string $type): array => inputsOf($foreign->company, $type), DERIVED_WRITERS);

    eraseWithInputs($scene);

    expect(array_map(fn (string $type): array => inputsOf($scene->company, $type), DERIVED_WRITERS))->toBe([[[], []], [[], []], [[], []], [[], [], [], []]])
        ->and([ChangeSentences::visible($scene->company->id, $scene->workerId), ChangeSentences::visible($scene->company->id, $colleague)])->toBe([0, 0])
        ->and(ChangeSentences::kept($foreign->company->id, $foreign->workerId))->toBe('Od rána psala Horáková.')
        ->and(array_map(fn (string $type): array => inputsOf($foreign->company, $type), DERIVED_WRITERS))->toBe($foreignInputs)
        ->and(json_encode($foreignInputs[0], JSON_UNESCAPED_UNICODE))->toContain('Horáková');
});

it('shrnutí, věta a odpověď hledání, které se skládaly přes výmaz, se neuloží a ve vstupu nezůstanou', function () {
    $scene = $this->scene;
    $me = $scene->workerId;
    $search = writeDerivedTexts($scene->company, $me);

    eraseWithInputs($scene);

    $summary = asMember($me, $scene->system(), new KeepConversationSummary($me, 1, 8, 'Horáková z Lipové čeká.', null, null, erasuresBefore: 0));
    $sentence = asMember($me, $scene->system(), new KeepChangeSentence($me, str_repeat('b', 64), 'Horáková psala znovu.', erasuresBefore: 0));
    expect($summary->rejectionCode(''))->toBe('summary_before_erasure')
        ->and($sentence->rejectionCode(''))->toBe('sentence_before_erasure')
        ->and(fn () => asMember($me, $scene->assistantFor(), AdvanceDrawerSearch::answered($search, (string) Str::uuid7(), 'Horákové nedlužíš nic.')))->toThrow(ModelNotFoundException::class)
        ->and(array_map(fn (string $type): array => inputsOf($scene->company, $type), DERIVED_WRITERS))->toBe([[[], []], [[], []], [[]], [[], []]]);
});

it('věta, která se skládala přes výmaz, se neuloží, ani když jiná příprava mezitím založila novou rezervaci', function () {
    $scene = $this->scene;
    $me = $scene->workerId;
    Conversations::assistantText($scene->company, $me, 'Horáková zaplatila.');
    // Zatímco model píše, proběhne výmaz a druhá příprava zarezervuje svůj pokus.
    FakeModel::swap([function () use ($scene, $me): Reply {
        eraseWithInputs($scene);
        expect(ChangeSentences::visible($scene->company->id, $me))->toBe(0)
            ->and(asMember($me, $scene->system(), new ReserveChangeSentence($me, '2026-11-09', 20))->ok())->toBeTrue();

        return ChangeSentences::reply('Od rána: Horáková zaplatila.');
    }]);

    expect(ChangeSentences::prepare($scene->company->id, $me))->toBeNull()
        ->and(ChangeSentences::visible($scene->company->id, $me))->toBe(1)
        ->and(ChangeSentences::kept($scene->company->id, $me))->toBeNull()
        ->and(inputsOf($scene->company, KeepChangeSentence::class))->toBe([[]]);
});

it('na větu, která se právě zapisuje, výmaz počká a smaže ji i ze vstupu příkazu', function () {
    $scene = $this->scene;
    $me = $scene->workerId;
    expect(asMember($me, $scene->system(), new ReserveChangeSentence($me, '2026-11-09', 20))->ok())->toBeTrue();
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    try {
        // Rozepsané uložení věty z jiného spojení: zámek, záznam příkazu i věta, zatím bez potvrzení.
        $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key('conversation_change_sentence', "{$scene->company->id}:{$me}")]);
        $process = AppProcess::start(<<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'sentence_erasure_test'");
            $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), new App\Domain\People\Actions\ErasePerson($argv[3]));
            echo $result->outcome->value;
            PHP, [$scene->company->id, $me, $scene->customerId]);
        AppProcess::waitUntilBlocked('sentence_erasure_test', 1, [$process], seconds: 30);
        $owner->table('action_invocations')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $scene->company->id, 'actor_kind' => 'system', 'command_type' => KeepChangeSentence::class,
            'input' => json_encode(['userId' => $me, 'fingerprint' => str_repeat('a', 64), 'sentence' => 'Od rána psala Horáková.']), 'outcome' => 'ok', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $owner->table('conversation_change_sentences')->where('company_id', $scene->company->id)->update(['fingerprint' => str_repeat('a', 64), 'sentence' => 'Od rána psala Horáková.', 'prepared_at' => now()]);
        $owner->commit();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
    }
    $process->wait();

    expect($process->getOutput())->toBe('ok', AppProcess::output($process))
        ->and(ChangeSentences::visible($scene->company->id, $me))->toBe(0)
        ->and(inputsOf($scene->company, KeepChangeSentence::class))->toBe([[]]);
});
