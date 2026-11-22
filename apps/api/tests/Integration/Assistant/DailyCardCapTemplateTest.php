<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cards\DailyCardCap;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Denní strop karet Hlídače (#248) a karta se zprávou ze šablony z myšlení (#227 část 2c): slibující šablona bez
 * povolení oblasti končí kartou `approval`, takže strop platí i pro ni (rozhodnutí orchestrátora 22. 11. 2026).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | dnes 5 karet, myšlení pošle slibující šablonu bez povolení | karta nevznikne s `daily_card_cap`, zákazníkovi nic, věc dostane večerní porada, model dostane text stropu |
 * | dnes 4 karty, táž šablona | karta vznikne jako pátá |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
    GrantedAreas::install();
});

/**
 * Firma s `$cards` kartami Hlídače dnes a myslící tah, který pošle slibující šablonu k podrženému termínu zákazníka.
 *
 * @return array{Appointments, string, FakeModel} scéna, místnost zákazníka, model s výsledky nástrojů
 */
function templateCapTurn(int $cards): array
{
    $scene = Appointments::scene();
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
    foreach (range(1, $cards) as $_) {
        $turn = Turns::finished($scene->company, AssistantMode::Watcher, $room);
        expect(Proposals::send($scene->company, Proposals::make('question', ['kind' => 'text', 'text' => 'Mám Novákovi nabídnout čtvrtek? '.Str::random(6)], $room, turnId: $turn))->ok())->toBeTrue();
    }
    $appointment = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    CompanyActions::run($scene->company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $model = FakeModel::swap([Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => StillConfirmingTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_card'), ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($scene->company->id, 'room', $room, AssistantMode::Watcher);

    return [$scene, $room, $model];
}

/** @return list<Proposal> karty „navrhni“ s odpovědí zákazníkovi z tahu */
function templateCapReplyCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'approval')->get()->all());
}

it('slibující šablona na plném stropu: karta nevznikne, zákazníkovi nic, věc dostane večerní porada', function () {
    [$scene, $room, $model] = templateCapTurn(5);

    $overflows = CompanyContext::run($scene->company->id, fn () => AssistantCue::query()->where('source_ref', 'like', DailyCardCap::NAME.':%')->get()->all());
    $result = ReplyTurns::results($model)[0];

    expect(templateCapReplyCards($scene))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and($result[1])->toBeTrue()
        ->and($result[0])->toContain(DailyCardCap::FULL)
        ->and($overflows)->toHaveCount(1)
        ->and([$overflows[0]->subject_type, $overflows[0]->subject_id])->toBe(['room', $room]);
});

it('slibující šablona pod stropem: karta vznikne jako pátá', function () {
    [$scene, , $model] = templateCapTurn(4);

    expect(templateCapReplyCards($scene))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][0])->not->toContain(DailyCardCap::FULL);
});
