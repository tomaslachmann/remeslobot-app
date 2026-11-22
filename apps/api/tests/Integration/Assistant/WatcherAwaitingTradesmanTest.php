<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\RevisitAt\RevisitAtTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Risk\GrantedAreas;

/*
 * Termín čeká na řemeslníka (#41 po ADR 0044): rytmus z tabulky #41 není pravidlo v kódu, ale chování myšlení. Bára
 * si po podržení naplánuje návrat (`revisit_at`), v den lhůty dopoledne řemeslníkovi připomene čekající kartu
 * oznámením, ne další otázkou, a zákazníkovi pošle „pořád ověřuju“ (`still_confirming`). Šev 3 s fake modelem:
 * test drží, že tahle cesta nástroji projde; jestli ji model zvolí a kdy, měří eval. „Teď“ je pondělí 9. 11. 2026
 * 10:00, lhůta na potvrzení úterý 10. 11. 12:00.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník podržel termín, Bára si naplánuje návrat na úterý 9:00 | plánovač v 9:00 vzbudí Hlídače; řemeslník dostane oznámení, zákazník „pořád ověřuju“ s lhůtou |
 * | podržení od Báry, u řemeslníka k němu čeká karta | oznámení vedle karty projde (výjimka z „neptej se znovu“), druhá otázka nevznikne (review #1351 L2) |
 *
 * TODO(#232): eval případy tabulky #41 (připomínky řemeslníkovi, večerní podržení bez připomínek ve 17:00 a 20:00,
 * `still_confirming` ráno, nic po potvrzení).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    // „Pořád ověřuju“ slibuje lhůtu: oblast termínů je povolená, jinak by vznikla karta.
    GrantedAreas::install(granted: true, onlyType: AppointmentsArea::class);
    Outbound::at('2026-11-09 10:00');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('návrat k termínu, který čeká na řemeslníka: řemeslník dostane připomínku oznámením a zákazník „pořád ověřuju“', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $room = WatcherThoughts::room($scene);

    WatcherThoughts::cue($scene);
    WatcherThoughts::think($scene, Reply::withToolCall(RevisitAtTool::NAME, ['when' => '2026-11-10T09:00:00+01:00', 'reason' => 'waiting_for_tradesman'], id: 'call_revisit'));

    Outbound::at('2026-11-10 09:00');
    Artisan::call('assistant:cues');
    $woken = Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectId === $room && $job->mode === AssistantMode::Watcher)->count();
    $reminder = 'Novákovi pořád čeká potvrzení termínu ve středu v 9:00, lhůta je dnes ve 12:00.';
    FakeModel::swap([
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => $reminder], id: 'call_notice'),
        Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => StillConfirmingTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $id]]], id: 'call_still'),
        ReplyTurns::silent(),
    ]);
    Turns::run($scene->company, $room, AssistantMode::Watcher);
    $notices = CompanyContext::run($scene->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'notice')->pluck('payload')->map(fn (array $payload) => $payload['text'] ?? null)->all());
    $still = array_values(array_filter(Outbound::outgoing($scene->company, $room), fn (RoomMessage $message) => $message->template === StillConfirmingTemplate::NAME));
    Outbound::dispatch('2026-11-10 09:01');

    expect($woken)->toBeGreaterThanOrEqual(1)
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman)
        // Druhé oznámení je zpráva o odeslané šabloně v povolené oblasti („proveď a oznam“).
        ->and($notices)->toHaveCount(2)
        ->and($notices[0])->toBe($reminder)
        ->and($still)->toHaveCount(1)
        ->and(Outbound::message($scene->company, $still[0]->id))
        ->status->toBe(OutboundStatus::Sent)
        ->body->toEndWith('Termín ve středu 11. listopadu v 9:00 pro vás pořád ověřuju s řemeslníkem. Ozvu se vám nejpozději v úterý 10. listopadu ve 12:00.');
});

it('podržení od Báry s čekající kartou: připomínka oznámením projde vedle karty a druhá otázka nevznikne', function () {
    $scene = Appointments::scene();
    // Podržení v rozhovoru se zákazníkem: Bára termín podrží a řemeslník k němu dostane kartu.
    RecordingDecision::install();
    $hold = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));
    HoldTurns::consumers();
    $id = HoldTurns::appointments($scene)[0]->id;
    $cards = fn (string $type) => CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', $type)->where('status', ProposalStatus::Pending)->count());
    $waiting = $cards('question');
    Outbound::at('2026-11-10 09:00');
    $reminder = 'Novákovi pořád čeká potvrzení termínu ve středu v 9:00, lhůta je dnes ve 12:00.';

    WatcherThoughts::cue($scene);
    $model = WatcherThoughts::think($scene, Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => $reminder], id: 'call_notice'));

    expect($hold->isError)->toBeFalse()
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($waiting)->toBe(1)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and($cards('question'))->toBe(1)
        ->and(CompanyContext::run($scene->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'notice')->pluck('payload')->map(fn (array $payload) => $payload['text'] ?? null)->all()))->toBe([$reminder]);
});
