<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\PersonErasure\EraseTurnLog;
use App\Domain\Assistant\Subjects\Job\JobTurnSubject;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\ErasureSteps;
use App\Domain\People\Person;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\DatabaseClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Výmaz člověka a deník parťáka (#298, díl 1; tabulku schválil zakladatel 5. 11. 2026). Deník maže po potvrzeném výmazu
 * job {@see EraseTurnLog}, který zařadí konzument události `person.erased`. Tahy běží celé se slepým fakem,
 * dřívější tahy s pamětí nástrojů zakládá {@see ToolMemories::recordedTurn()} přímo v databázi. Tabulky se čtou pod
 * vlastníkem schématu, mimo RLS.
 *
 * | Data | Po výmazu |
 * |---|---|
 * | tahy a kroky nad místností a zakázkou člověka, i tah, který ještě běží | smazané |
 * | tahy nad místností člověka, který se do něj sloučil | smazané, i bez přesměrování místnosti |
 * | job tahu nad místností vymazaného, který doběhne po výmazu | nezaloží tah ani volání modelu |
 * | tahy nad zakázkou, která mezitím přešla na jiného zákazníka | smazané z doby vymazaného, z doby jiného zákazníka zůstanou (#1570) |
 * | paměť nástrojů firmy (i z rozhovoru řemeslníka) | smazaná |
 * | `model_calls` firmy (tah zákazníka, tah řemeslníka, který zákazníka jmenuje) | smazané ihned, ne až po retenci |
 * | `model_calls`, ze kterých čte cizí tah, který právě běží | zůstanou do retence, tah doběhne |
 * | tahy rozhovoru řemeslníka a jiného zákazníka | zůstanou jako kostra bez obsahu |
 * | agregát útraty `company_spend_days` | beze změny |
 * | deník a `model_calls` jiné firmy | beze změny |
 * | vrácený výmaz (jiný krok odmítl) | deník i kurzor místnosti zůstanou, další zpráva založí tah jen nad ní |
 * | job mazání puštěný podruhé | tahy vzniklé po výmazu nechá |
 */
uses(CleanDatabase::class);

const ERASED_PHONE = '731000111';
const ERASED_WORDS = ['Horákov', 'Lipov', ERASED_PHONE];

beforeEach(function () {
    DatabaseClock::reset();
    Proposals::registerTestModules();
    Turns::registerTestModules();
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene(phone: ERASED_PHONE);
    $this->room = (string) CompanyContext::run($this->scene->company->id, fn () => Room::query()->where('person_id', $this->scene->customerId)->value('id'));
});

afterEach(fn () => Turns::repairInserts());

/** Řádky tabulky deníku firmy pod vlastníkem schématu. */
function logRows(string $table, string $companyId): array
{
    return DB::connection(Connections::OWNER)->table($table)->where('company_id', $companyId)->orderByRaw("{$table}::text")->get()->all();
}

/** V kolika řádcích tabulky deníku firmy je některé ze slov vymazaného. */
function logMentions(string $table, string $companyId): int
{
    return DB::connection(Connections::OWNER)->table($table)->where('company_id', $companyId)
        ->where(fn ($rows) => array_map(fn (string $word) => $rows->orWhereRaw("{$table}::text like ?", ["%{$word}%"]), ERASED_WORDS))->count();
}

function eraseLogged(Appointments $scene): void
{
    $result = CompanyActions::run($scene->company, new ErasePerson($scene->customerId), actor: $scene->tradesman());

    expect($result->ok())->toBeTrue($result->reason ?? '')->and($result->data['erased'])->toBeTrue();
    eraseLogJobs();
}

/** Doběhne log událostí a pustí joby mazání deníku, které konzument zařadil. Vrátí, kolik jich bylo. */
function eraseLogJobs(): int
{
    Turns::drainEvents();
    $jobs = Queue::pushed(EraseTurnLog::class);
    $jobs->each(fn (EraseTurnLog $job) => app()->call([$job, 'handle']));

    return $jobs->count();
}

it('po výmazu nezbyde v deníku nic o člověku: tahy jeho místnosti a zakázky, paměť nástrojů a volání modelu firmy jsou pryč', function () {
    $scene = $this->scene;
    $company = $scene->company->id;
    $other = $scene->otherCustomer();
    $foreign = Appointments::scene(phone: '602999888');
    ToolMemories::customerSays($scene->company, ERASED_PHONE, 'Tady Horáková z Lipové 12, kape mi kohout.');
    ToolMemories::customerSays($scene->company, '602111222', 'Dobrý den, kdy přijedete?');
    ToolMemories::say($scene, 'Zavolej zítra Horákové na Lipovou 12.');
    ToolMemories::customerSays($foreign->company, '602999888', 'Tady Horáková z Lipové 12, jiná firma.');
    $jobTurn = ToolMemories::recordedTurn($scene->company, AssistantMode::Watcher, JobTurnSubject::NAME, $scene->jobId, $scene->customerId, 'get_job_details', 'Horáková, Lipová 12');
    ToolMemories::earlierTurn($scene, AssistantMode::Tradesman, 'message', null, 'list_open_jobs', 'Horáková: kohout');
    Turns::repairInserts();
    $spend = logRows('company_spend_days', $company);
    $foreignLog = [logRows('assistant_turns', $foreign->company->id), logRows('assistant_turn_steps', $foreign->company->id), logRows('model_calls', $foreign->company->id)];
    $turns = collect(logRows('assistant_turns', $company));
    $mine = $turns->whereIn('subject_id', [$this->room, $scene->jobId])->pluck('id');
    $kept = $turns->whereNotIn('id', $mine->all())->pluck('id');
    expect($mine)->toHaveCount(2)->toContain($jobTurn)->and($kept)->toHaveCount(3)
        ->and(logMentions('model_calls', $company))->toBeGreaterThan(1)
        ->and(logMentions('assistant_tool_records', $company))->toBe(2)
        ->and($spend)->not->toBe([]);

    eraseLogged($scene);

    $steps = collect(logRows('assistant_turn_steps', $company));
    expect(array_column(logRows('assistant_turns', $company), 'id'))->toEqualCanonicalizing($kept->all())
        ->and($steps->whereIn('turn_id', $mine->all()))->toHaveCount(0)
        ->and($steps->whereIn('turn_id', $kept->all()))->not->toHaveCount(0)
        ->and(logRows('model_calls', $company))->toBe([])
        ->and(logRows('assistant_tool_records', $company))->toBe([])
        ->and(logRows('company_spend_days', $company))->toEqual($spend)
        ->and([logRows('assistant_turns', $foreign->company->id), logRows('assistant_turn_steps', $foreign->company->id), logRows('model_calls', $foreign->company->id)])->toEqual($foreignLog)
        ->and($foreignLog[2])->not->toBe([]);
    foreach (['assistant_turns', 'assistant_turn_steps', 'assistant_tool_records', 'model_calls'] as $table) {
        expect(logMentions($table, $company))->toBe(0, $table);
    }
    // Jiný zákazník téže firmy o tahy nepřišel, jen o obsah volání.
    expect($turns->whereIn('id', $kept->all())->pluck('subject_type')->all())->toContain(RoomTurnSubject::NAME);
    expect($other->customerId)->not->toBe($scene->customerId);
});

it('smaže i tah, který nad místností člověka ještě běží, tahy místnosti sloučeného člověka i místnosti bez člověka, kterou mu řemeslník přiřadil', function () {
    $scene = $this->scene;
    $company = $scene->company->id;
    $merged = $scene->otherCustomer('731000222');
    $mergedRoom = (string) CompanyContext::run($company, fn () => Room::query()->where('person_id', $merged->customerId)->value('id'));
    ToolMemories::customerSays($scene->company, '731000222', 'Píšu z druhého čísla.');
    People::merge($scene->company, $merged->customerId, $scene->customerId);
    $hidden = (string) Rooms::hiddenCall($scene->company, 'call-1')->roomId;
    foreach ([[$this->room, 'running'], [$hidden, 'done']] as [$subjectId, $state]) {
        DB::connection(Connections::OWNER)->table('assistant_turns')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $company, 'mode' => AssistantMode::Customer->value, 'subject_type' => RoomTurnSubject::NAME, 'subject_id' => $subjectId,
            'trigger' => 'message', 'last_input_id' => (string) Str::uuid7(), 'agent_version' => 'test-1', 'state' => $state,
        ]);
    }
    expect(CompanyActions::run($scene->company, new AssignRoom($hidden, $scene->customerId))->ok())->toBeTrue();
    expect(collect(logRows('assistant_turns', $company))->whereIn('subject_id', [$this->room, $mergedRoom, $hidden]))->toHaveCount(3);

    eraseLogged($scene);

    expect(logRows('assistant_turns', $company))->toBe([])
        ->and(logRows('assistant_turn_steps', $company))->toBe([])
        ->and(logRows('model_calls', $company))->toBe([]);
});

it('tahy místnosti sloučeného člověka smaže i bez přesměrování místnosti: subjekty hledá podle všech ID člověka', function () {
    $scene = $this->scene;
    $company = $scene->company->id;
    $merged = $scene->otherCustomer('731000222');
    $mergedRoom = (string) CompanyContext::run($company, fn () => Room::query()->where('person_id', $merged->customerId)->value('id'));
    ToolMemories::customerSays($scene->company, '731000222', 'Píšu z druhého čísla.');
    People::merge($scene->company, $merged->customerId, $scene->customerId);
    // Sloučení místnost vždy přesměruje; bez přesměrování k ní vede jen ID sloučeného člověka.
    DB::connection(Connections::OWNER)->table('rooms')->where('id', $mergedRoom)->update(['assigned_room_id' => null, 'assigned_at' => null]);
    expect(array_column(logRows('assistant_turns', $company), 'subject_id'))->toBe([$mergedRoom]);

    eraseLogged($scene);

    expect(logRows('assistant_turns', $company))->toBe([]);
});

it('po výmazu se tah nad místností vymazaného znovu nespustí: job nezaloží tah ani volání modelu nad starými zprávami', function () {
    $scene = $this->scene;
    $company = $scene->company->id;
    ToolMemories::customerSays($scene->company, ERASED_PHONE, 'Tady Horáková z Lipové 12, kape mi kohout.');
    eraseLogged($scene);
    $model = FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($scene->company, $this->room);
    Turns::drainEvents();

    expect(logRows('assistant_turns', $company))->toBe([])
        ->and(logRows('model_calls', $company))->toBe([])
        ->and(logRows('assistant_tool_records', $company))->toBe([])
        ->and($model->prompts())->toBe([]);
});

it('nechá záznamy volání, ze kterých čte cizí tah, který právě běží: tah jiného zákazníka výmazem nepřijde o podklady', function () {
    $scene = $this->scene;
    $company = $scene->company->id;
    $other = $scene->otherCustomer('731000333');
    $otherRoom = (string) CompanyContext::run($company, fn () => Room::query()->where('person_id', $other->customerId)->value('id'));
    ToolMemories::customerSays($scene->company, ERASED_PHONE, 'Tady Horáková z Lipové 12, kape mi kohout.');
    ToolMemories::customerSays($scene->company, '731000333', 'Dobrý den, kdy přijedete?');
    Turns::repairInserts();
    $owner = DB::connection(Connections::OWNER);
    $finished = (string) $owner->table('assistant_turns')->where('subject_id', $otherRoom)->value('id');
    $step = (array) $owner->table('assistant_turn_steps')->where('turn_id', $finished)->whereNotNull('model_call_id')->orderBy('seq')->first();
    $running = (string) Str::uuid7();
    $owner->table('assistant_turns')->where('id', $finished)->delete();
    $owner->table('assistant_turns')->insert([
        'id' => $running, 'company_id' => $company, 'mode' => AssistantMode::Customer->value, 'subject_type' => RoomTurnSubject::NAME, 'subject_id' => $otherRoom,
        'trigger' => 'message', 'last_input_id' => (string) Str::uuid7(), 'agent_version' => 'test-1', 'state' => 'running',
    ]);
    $owner->table('assistant_turn_steps')->insert(['id' => (string) Str::uuid7(), 'turn_id' => $running] + $step);

    eraseLogged($scene);

    expect(array_column(logRows('assistant_turns', $company), 'id'))->toBe([$running])
        ->and(array_column(logRows('model_calls', $company), 'id'))->toBe([$step['model_call_id']])
        ->and(logMentions('model_calls', $company))->toBe(0);
});

it('vrácený výmaz deník nechá: zákazník nepřijde o kurzor místnosti a další zpráva založí tah jen nad ní', function () {
    $scene = $this->scene;
    $company = $scene->company->id;
    ToolMemories::customerSays($scene->company, ERASED_PHONE, 'Tady Horáková z Lipové 12, kape mi kohout.');
    Turns::repairInserts();
    $before = [logRows('assistant_turns', $company), logRows('assistant_turn_steps', $company), logRows('model_calls', $company), logRows('assistant_tool_records', $company)];
    $refusing = new class implements ErasureStep
    {
        public function name(): string
        {
            return 'refusing';
        }

        public function erase(ActionContext $context, Person $person, array $personIds): void
        {
            throw new Rejection('erasure_refused', 'Krok výmazu odmítl.');
        }
    };
    app()->instance(ErasureSteps::class, new ErasureSteps([$refusing]));

    $result = CompanyActions::run($scene->company, new ErasePerson($scene->customerId), actor: $scene->tradesman());

    expect($result->rejectionCode(''))->toBe('erasure_refused')
        ->and(eraseLogJobs())->toBe(0)
        ->and([logRows('assistant_turns', $company), logRows('assistant_turn_steps', $company), logRows('model_calls', $company), logRows('assistant_tool_records', $company)])->toEqual($before);

    ToolMemories::customerSays($scene->company, ERASED_PHONE, 'A ještě: přijeďte prosím až odpoledne.');
    $turns = collect(logRows('assistant_turns', $company))->where('subject_id', $this->room)->sortBy('id')->values();
    expect($turns)->toHaveCount(2)
        ->and($turns[1]->after_input_id)->toBe($turns[0]->last_input_id);
});

it('u zakázky přepsané na jiného zákazníka smaže jen tahy z doby, kdy byla vymazaného', function () {
    $scene = $this->scene;
    $company = $scene->company;
    $next = $scene->otherCustomer()->customerId;
    $job = Jobs::create($company, $next);
    $think = fn (): string => ToolMemories::recordedTurn($company, AssistantMode::Watcher, JobTurnSubject::NAME, $job, null, 'get_job_details', 'Koupelna');
    $move = fn (string $customer) => expect(CompanyActions::run($company, new ChangeJobCustomer($job, $customer, Jobs::load($company, $job)->version), actor: $scene->tradesman())->ok())->toBeTrue();
    $earlier = $think();
    $move($scene->customerId);
    $hers = $think();
    $move($next);
    $later = $think();
    expect(array_column(logRows('assistant_turns', $company->id), 'id'))->toContain($hers);

    eraseLogged($scene);

    expect(collect(logRows('assistant_turns', $company->id))->where('subject_id', $job)->pluck('id')->all())->toEqualCanonicalizing([$earlier, $later]);
});

it('job mazání puštěný podruhé nesmaže tahy, které vznikly po výmazu', function () {
    $scene = $this->scene;
    $company = $scene->company->id;
    $other = $scene->otherCustomer();
    ToolMemories::customerSays($scene->company, ERASED_PHONE, 'Tady Horáková z Lipové 12, kape mi kohout.');
    ToolMemories::customerSays($scene->company, '602111222', 'Dobrý den, kdy přijedete?');
    eraseLogged($scene);
    ToolMemories::say($scene, 'Co mám zítra?');
    Turns::repairInserts();
    $after = [logRows('assistant_turns', $company), logRows('assistant_turn_steps', $company)];

    app()->call([new EraseTurnLog($company, $scene->customerId), 'handle']);

    expect([logRows('assistant_turns', $company), logRows('assistant_turn_steps', $company)])->toEqual($after)
        ->and($after[0])->toHaveCount(2)
        ->and($other->customerId)->not->toBe($scene->customerId);
});

it('opakovaný výmaz už nic nemaže: deník, který vznikl po něm, zůstane', function () {
    $scene = $this->scene;
    eraseLogged($scene);
    ToolMemories::say($scene, 'Co mám zítra?');
    $after = [logRows('assistant_turns', $scene->company->id), logRows('model_calls', $scene->company->id)];

    $again = CompanyActions::run($scene->company, new ErasePerson($scene->customerId), actor: $scene->tradesman());

    expect($again->data['erased'])->toBeFalse()
        ->and($after[1])->not->toBe([])
        ->and([logRows('assistant_turns', $scene->company->id), logRows('model_calls', $scene->company->id)])->toEqual($after);
});
