<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\People\Actions\ErasePerson;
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
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/*
 * Tah, který při výmazu člověka už běží (#298, review #2274 kolo 3). Deník maže až job po potvrzeném výmazu, takže tah
 * do té doby žije: výmaz ho musí předběhnout, jinak by založil kartu nebo předání, které už žádný krok výmazu nesmaže.
 *
 * | Stav | Po výmazu |
 * |---|---|
 * | výmaz potvrzený mezi odpovědí modelu a nástrojem | nástroj se nespustí, žádná karta ani zpráva, tah skončí |
 * | běžící tah nad místností vymazaného převezme další pokus | žádné předání řemeslníkovi, tah skončí |
 * | výmaz zákazníka zakázky potvrzený mezi odpovědí modelu a nástrojem tahu nad zakázkou | žádná karta ani rozhodnutí, tah skončí |
 */
uses(CleanDatabase::class);

beforeEach(function () {
    DatabaseClock::reset();
    Proposals::registerTestModules();
    Turns::registerTestModules();
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene(phone: '731000444');
    $this->room = (string) CompanyContext::run($this->scene->company->id, fn () => Room::query()->where('person_id', $this->scene->customerId)->value('id'));
});

afterEach(fn () => Turns::repairInserts());

/** Výmaz bez jobu mazání deníku: ten ve skutečnosti přijde na řadu až později. */
function eraseBeforeLogJob(Appointments $scene): void
{
    expect(CompanyActions::run($scene->company, new ErasePerson($scene->customerId), actor: $scene->tradesman())->ok())->toBeTrue();
}

/** @return array{int, int} počet návrhů a rozhodnutí firmy */
function cardsAndDecisions(string $companyId): array
{
    $owner = DB::connection(Connections::OWNER);

    return [$owner->table('proposals')->where('company_id', $companyId)->count(), $owner->table('assistant_decisions')->where('company_id', $companyId)->count()];
}

function turnStates(string $companyId, string $subjectId): array
{
    return DB::connection(Connections::OWNER)->table('assistant_turns')->where('company_id', $companyId)->where('subject_id', $subjectId)->orderBy('id')->pluck('state')->all();
}

function runningTurn(string $companyId, AssistantMode $mode, string $subjectType, string $subjectId, string $trigger, ?string $lastInputId): void
{
    DB::connection(Connections::OWNER)->table('assistant_turns')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $companyId, 'mode' => $mode->value, 'subject_type' => $subjectType, 'subject_id' => $subjectId,
        'trigger' => $trigger, 'last_input_id' => $lastInputId, 'agent_version' => 'test-1', 'state' => 'running',
    ]);
}

it('výmaz potvrzený mezi odpovědí modelu a nástrojem tah ukončí: nástroj se nespustí, žádná karta ani zpráva', function () {
    $scene = $this->scene;
    $company = $scene->company->id;
    $before = [cardsAndDecisions($company), FollowUpTurns::outbound($scene->company, $this->room)];

    ToolMemories::customerSays($scene->company, '731000444', 'Dobrý den, kdy přijedete?', function () use ($scene) {
        eraseBeforeLogJob($scene);

        return ReplyTurns::call('Přijedu zítra v osm.');
    }, ReplyTurns::checkPasses());

    expect(turnStates($company, $this->room))->toBe(['done'])
        ->and([cardsAndDecisions($company), FollowUpTurns::outbound($scene->company, $this->room)])->toBe($before);
});

it('běžící tah nad místností vymazaného, který převezme další pokus, skončí bez předání řemeslníkovi', function () {
    $scene = $this->scene;
    $company = $scene->company->id;
    runningTurn($company, AssistantMode::Customer, RoomTurnSubject::NAME, $this->room, 'message', (string) Str::uuid7());
    eraseBeforeLogJob($scene);
    $before = cardsAndDecisions($company);

    Turns::run($scene->company, $this->room);

    expect(turnStates($company, $this->room))->toBe(['done'])
        ->and(cardsAndDecisions($company))->toBe($before);
});

it('tah nad zakázkou, jejíhož zákazníka výmaz vymazal mezi odpovědí modelu a nástrojem, skončí bez karty i rozhodnutí', function () {
    $scene = $this->scene;
    $company = $scene->company->id;
    $before = cardsAndDecisions($company);

    WatcherThoughts::job($scene, [function () use ($scene) {
        eraseBeforeLogJob($scene);

        return ReplyTurns::silent();
    }]);

    expect(turnStates($company, $scene->jobId))->toBe(['done'])
        ->and(cardsAndDecisions($company))->toBe($before);
});
