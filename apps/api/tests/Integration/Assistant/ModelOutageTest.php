<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Outage\ModelOutage;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchTurnSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Drawer\Searches\DrawerSearchState;
use App\Domain\Rooms\Outbound\Responses\RoomResponses;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\Rooms;

/*
 * Model neodpovídá (#83, příběh 147): tah, kterému job vyčerpal pokusy na výpadku modelu, se neukončí zálohou, jen
 * počká. Zákazníkovi nic neodejde, řemeslník dostane jednu větu a po obnově modelu tah doběhne. Výpadek delší než
 * řetěz kol skončí předáním řemeslníkovi, pořád bez zprávy zákazníkovi. Dokud Bára zkouší znovu, telefon mlčí (#2539).
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

const OUTAGE_PHONE = '+420777123456';

/**
 * Oznámení řemeslníkovi ve firmě: subjekt, text, klíč, jak se o něm dozví.
 *
 * @return list<array{subject: string, text: string, key: string, inform: string}>
 */
function outageNotices(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $p) => ['subject' => "{$p->subject_type}:{$p->subject_id}", 'text' => json_decode($p->payload, true)['text'], 'key' => $p->idempotency_key, 'inform' => $p->inform])->all());
}

/** Job tahu nad místností spadl na výjimce `$failure` a vyčerpal pokusy: vrátí úklid, který by poslal. */
function outageRecovery(Company $company, string $subjectType, string $subjectId, AssistantMode $mode, Throwable $failure, int $round = 0): RecoverAssistantTurn
{
    Queue::fake();
    (new RunAssistantTurn($company->id, $subjectType, $subjectId, $mode, $round))->failed($failure);

    return Queue::pushed(RecoverAssistantTurn::class)->sole();
}

function modelDown(): Closure
{
    return fn () => throw ModelFailed::unavailable('Anthropic: HTTP 529: Overloaded');
}

function failedTurn(Closure $run): TurnFailed
{
    try {
        $run();
    } catch (TurnFailed $failure) {
        return $failure;
    }

    throw new LogicException('Tah měl selhat.');
}

it('výpadek modelu v tahu zákazníka: nic mu neodejde, řemeslník dostane jednu větu a tah po obnově odpoví', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, OUTAGE_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([modelDown()]);
    $failure = failedTurn(fn () => Turns::run($a, $room));
    expect($failure->modelUnavailable)->toBeTrue();

    $recover = outageRecovery($a, 'room', $room, AssistantMode::Customer, $failure);
    expect($recover)->modelUnavailable->toBeTrue()->turnId->toBe($failure->turnId)->attempt->toBe(1);
    app()->call([$recover, 'handle']);
    // Totéž podruhé (úklid spadl a opakuje se): pořád jedna věta.
    app()->call([$recover, 'handle']);
    [$turn] = Turns::all($a);

    expect($turn)->state->toBe('running')->attempts->toBe(1)->outage_attempts->toBe(1)
        ->and(Turns::outbound($a, $room))->toBe([])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(outageNotices($a))->toBe([['subject' => "room:{$room}", 'text' => ModelOutage::TEXT, 'key' => "turn:{$turn->id}:outage", 'inform' => 'quiet']]);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->round === 1 && $job->delay === RecoverAssistantTurn::delayAfter(1));

    // Model pořád neodpovídá: další kolo tah zase jen odloží a druhou větu nepřidá.
    FakeModel::swap([modelDown()]);
    $again = failedTurn(fn () => Turns::run($a, $room));
    app()->call([outageRecovery($a, 'room', $room, AssistantMode::Customer, $again, round: 1), 'handle']);
    expect(Turns::all($a)[0])->state->toBe('running')
        ->and(outageNotices($a))->toHaveCount(1)
        ->and(Turns::outbound($a, $room))->toBe([]);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->round === 2 && $job->delay === RecoverAssistantTurn::delayAfter(2));

    // Model se vrátil: tentýž tah doběhne a zákazník dostane odpověď, ne šablonu předání.
    FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);
    expect(Turns::run($a, $room))->toBeFalse()
        ->and(array_column(Turns::all($a), 'state'))->toBe(['done'])
        ->and(Turns::outbound($a, $room))->toHaveCount(1)
        ->and(Turns::outbound($a, $room)[0]['body'])->toEndWith('Kde to je?')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('výpadek delší než řetěz kol: tah skončí předáním řemeslníkovi a zákazník pořád nedostane nic', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, OUTAGE_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([modelDown()]);
    $failure = failedTurn(fn () => Turns::run($a, $room));

    app()->call([outageRecovery($a, 'room', $room, AssistantMode::Customer, $failure, round: RecoverAssistantTurn::ROUNDS - 1), 'handle']);
    [$turn] = Turns::all($a);

    expect($turn)->state->toBe('failed')->error->toBe('model_unavailable')
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'model_unavailable', customerNotified: false)])
        // Pokusy došly: teď to řemeslník uslyší.
        ->and(CompanyContext::run($a->id, fn () => DB::table('proposals')->where('type', 'question')->pluck('inform')->all()))->toBe(['alert'])
        ->and(Turns::outbound($a, $room))->toBe([])
        ->and(outageNotices($a))->toBe([]);
    Queue::assertNotPushed(RunAssistantTurn::class);
});

it('jiné selhání modelu než výpadek tah neodkládá: po vyčerpání pokusů skončí zálohou jako dřív', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, OUTAGE_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([fn () => throw ModelFailed::because('Anthropic: HTTP 401: invalid x-api-key')]);
    $failure = failedTurn(fn () => Turns::run($a, $room));
    expect($failure->modelUnavailable)->toBeFalse()
        // Výpadek volání stranou uvnitř nástroje nese selhání jako předchozí příčinu.
        ->and((new TurnFailed($failure->turnId, 1, new RuntimeException('Nástroj spadl.', previous: ModelFailed::unavailable('Anthropic: HTTP 529'))))->modelUnavailable)->toBeTrue();

    app()->call([outageRecovery($a, 'room', $room, AssistantMode::Customer, $failure), 'handle']);
    [$turn] = Turns::all($a);

    expect($turn)->state->toBe('failed')->error->toBe('retries_exhausted')
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'retries_exhausted', customerNotified: true)])
        ->and(Turns::outbound($a, $room))->toHaveCount(1)
        ->and(outageNotices($a))->toBe([]);
});

it('odklad platí jen pro tah, který selhal, a jen v tomtéž pokusu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, OUTAGE_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([modelDown()]);
    $first = failedTurn(fn () => Turns::run($a, $room));
    FakeModel::swap([modelDown()]);
    failedTurn(fn () => Turns::run($a, $room));

    // Tah mezitím převzal další job: úklid staršího pokusu ho neodloží, nic neoznámí a nic nepošle.
    app()->call([outageRecovery($a, 'room', $room, AssistantMode::Customer, $first), 'handle']);

    expect(Turns::all($a)[0])->state->toBe('running')->attempts->toBe(2)
        ->and(outageNotices($a))->toBe([]);
    Queue::assertNotPushed(RunAssistantTurn::class);
});

it('výpadek modelu v rozhovoru s řemeslníkem: větu dostane do svého rozhovoru a zákazníkovi nic neodejde', function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    FakeModel::swap([modelDown()]);
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Napiš Novákové, že přijdu později.']);
    $failure = failedTurn(fn () => app(AssistantTurns::class)->run($scene->company->id, ConversationTurnSubject::NAME, $scene->workerId, AssistantMode::Tradesman));

    app()->call([outageRecovery($scene->company, ConversationTurnSubject::NAME, $scene->workerId, AssistantMode::Tradesman, $failure), 'handle']);
    [$turn] = Turns::all($scene->company);

    expect($turn)->state->toBe('running')
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0)
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(array_column(outageNotices($scene->company), 'text'))->toBe([ModelOutage::TEXT])
        ->and(outageNotices($scene->company)[0]['key'])->toBe("turn:{$turn->id}:outage");
});

it('několik zpráv zákazníka během výpadku strop převzetí nevyčerpá: tah běží dál a zákazník nic nedostane', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, OUTAGE_PHONE, 'Kape mi baterie.')->roomId;

    // Tři joby (první zpráva a dvě další) po třech pokusech: devět převzetí, strop pádů workeru je pět.
    foreach (range(1, 9) as $attempt) {
        FakeModel::swap([modelDown()]);
        expect(failedTurn(fn () => Turns::run($a, $room)))->attempt->toBe($attempt)->modelUnavailable->toBeTrue();
    }

    expect(Turns::all($a))->toHaveCount(1)
        ->and(Turns::all($a)[0])->state->toBe('running')->attempts->toBe(9)->outage_attempts->toBe(9)
        ->and(Turns::outbound($a, $room))->toBe([])
        ->and(Turns::handoffs($a))->toBe([]);

    FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);
    Turns::run($a, $room);
    expect(Turns::all($a)[0])->state->toBe('done')
        ->and(Turns::outbound($a, $room))->toHaveCount(1);
});

it('pády, které nejsou výpadek modelu, strop převzetí dál hlídá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, OUTAGE_PHONE, 'Kape mi baterie.')->roomId;
    foreach (range(1, AssistantTurns::MAX_ATTEMPTS) as $attempt) {
        FakeModel::swap([fn () => throw ModelFailed::because('Anthropic: HTTP 401: invalid x-api-key')]);
        failedTurn(fn () => Turns::run($a, $room));
    }

    Turns::run($a, $room);

    expect(Turns::all($a)[0])->state->toBe('failed')->error->toBe('resume_limit')->outage_attempts->toBe(0);
});

it('navazující tah po kartě předá úklidu, že model neodpovídá, a cizí tah na výpadku neukončí šablonou', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, OUTAGE_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([modelDown()]);
    $failure = failedTurn(fn () => Turns::run($a, $room));
    Queue::fake();

    (new RunFollowUpTurn($a->id, 'room', $room, AssistantMode::Customer, (string) Str::uuid7()))->failed($failure);

    Queue::assertPushed(RecoverAssistantTurn::class, fn (RecoverAssistantTurn $job) => $job->modelUnavailable && $job->turnId === $failure->turnId);
    expect(FallbackReason::afterFailure(true))->toBe(FallbackReason::ModelUnavailable)
        ->and(FallbackReason::afterFailure(false))->toBe(FallbackReason::RetriesExhausted);
});

it('vynucená odpověď při výpadku modelu: zákazník šablonu nedostane, věc dostane řemeslník', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, OUTAGE_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([Reply::withText('Pošlete fotku baterie.'), modelDown()]);

    Turns::run($a, $room);
    [$turn] = Turns::all($a);

    expect($turn)->state->toBe('failed')->error->toBe('model_unavailable')
        ->and(Turns::outbound($a, $room))->toBe([])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'model_unavailable', customerNotified: false)]);
});

it('řemeslník zákazníkovi napsal sám, zatímco tah čekal na model: po obnově Bára druhou odpověď nepošle', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, OUTAGE_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([modelDown()]);
    $failure = failedTurn(fn () => Turns::run($a, $room));
    app()->call([outageRecovery($a, 'room', $room, AssistantMode::Customer, $failure), 'handle']);
    expect(app(TradesmanMessages::class)->write(Outbound::tradesman($a), $room, 'Přijedu zítra v osm.', null, 'test:own')->ok())->toBeTrue();
    $own = Turns::outbound($a, $room);

    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);
    Turns::run($a, $room);

    expect(Turns::all($a)[0])->state->toBe('done')
        ->and(Turns::outbound($a, $room))->toBe($own)
        ->and(array_column($own, 'body'))->toBe(['Přijedu zítra v osm.'])
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('navazující tah po kartě se za předběhnutý nepokládá: nese odpověď řemeslníka, která odejít musí', function () {
    $a = Companies::create('Hájek instalatérství');
    $input = Rooms::sms($a, OUTAGE_PHONE, 'Kolik stojí výměna baterie?');
    $room = (string) $input->roomId;
    expect(app(TradesmanMessages::class)->write(Outbound::tradesman($a), $room, 'Ozvu se odpoledne.', null, 'test:own')->ok())->toBeTrue();
    $overtaken = fn (AssistantTurn $turn): bool => CompanyContext::run($a->id, fn () => app(TurnSubjects::class)->get('room')->overtaken($turn));

    $followUp = app(TurnFollowUps::class)->start($a->id, AssistantMode::Customer, 'room', $room, null, $input->messageId, 'test', (string) Str::uuid7());
    app(TurnJournal::class)->outage($followUp);
    expect($overtaken($followUp))->toBeFalse();
    app(TurnJournal::class)->finish($followUp, TurnState::Done);

    // Běžný tah nad toutéž zprávou po výpadku předběhnutý je: řemeslník už zákazníkovi napsal sám.
    FakeModel::swap([modelDown()]);
    $failure = failedTurn(fn () => Turns::run($a, $room));
    $turn = collect(Turns::all($a))->firstWhere('id', $failure->turnId);
    expect($turn->trigger)->toBe('message')
        ->and($overtaken(new AssistantTurn($turn->id, $a->id, AssistantMode::Customer, 'room', $room, null, $input->messageId, 'test', now()->toImmutable())))->toBeTrue();
});

it('odpověď parťáka tah nepředbíhá, jen zpráva, kterou napsal řemeslník sám', function () {
    $a = Companies::create('Hájek instalatérství');
    $input = Rooms::sms($a, OUTAGE_PHONE, 'Kape mi baterie.');
    $room = (string) $input->roomId;
    FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);
    Turns::run($a, $room);
    $wrote = fn (): bool => CompanyContext::run($a->id, fn () => app(RoomResponses::class)->tradesmanWroteAfter($room, $input->messageId));

    // Odpověď parťáka (stejný původ má i odpověď schválená z karty) po zprávě odešla, řemeslník ale nepsal.
    expect(Turns::outbound($a, $room))->toHaveCount(1)
        ->and($wrote())->toBeFalse();

    app(TradesmanMessages::class)->write(Outbound::tradesman($a), $room, 'Přijedu zítra v osm.', null, 'test:own');

    expect($wrote())->toBeTrue();
});

it('tah Hlídače na výpadku nečeká a místnost nedrží: zákazník, který mezitím napíše, dostane odpověď', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $a = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($a, OUTAGE_PHONE, 'Kape mi baterie.')->roomId;
    FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);
    Turns::run($a, $room);
    CompanyActions::run($a, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    FakeModel::swap([modelDown()]);
    $failure = failedTurn(fn () => Turns::run($a, $room, AssistantMode::Watcher));

    app()->call([outageRecovery($a, 'room', $room, AssistantMode::Watcher, $failure), 'handle']);
    $watcher = collect(Turns::all($a))->firstWhere('id', $failure->turnId);

    expect($watcher)->state->toBe('failed')->error->toBe('model_unavailable')
        ->and(outageNotices($a))->toBe([])
        ->and(Turns::handoffs($a))->toBe([]);

    Rooms::sms($a, OUTAGE_PHONE, 'V koupelně.');
    FakeModel::swap([ReplyTurns::call('Přijedeme zítra.'), ReplyTurns::checkPasses()]);
    Turns::run($a, $room);

    expect(Turns::outbound($a, $room))->toHaveCount(2)
        ->and(Turns::outbound($a, $room)[1]['body'])->toEndWith('Přijedeme zítra.');
});

it('hledání v šuplíku na výpadku nečeká: skončí hned a řemeslník dostane u hledání větu zálohy', function () {
    ['scene' => $scene] = RecordTools::scene();
    $search = DrawerSearches::ask($scene, 'Kde je ta faktura za bazén?');
    FakeModel::swap([modelDown()]);
    $failure = failedTurn(fn () => DrawerSearches::runTurn($scene));

    app()->call([outageRecovery($scene->company, DrawerSearchTurnSubject::NAME, $scene->workerId, AssistantMode::DrawerSearch, $failure), 'handle']);
    $read = DrawerSearches::read($scene, $search);

    expect(Turns::all($scene->company)[0])->state->toBe('failed')->error->toBe('model_unavailable')
        ->and([$read->state, $read->answer])->toEqual([DrawerSearchState::Failed, ['sentence' => DrawerSearches::FALLBACK, 'records' => []]])
        ->and(outageNotices($scene->company))->toBe([]);
    Queue::assertNotPushed(RunAssistantTurn::class);
});
