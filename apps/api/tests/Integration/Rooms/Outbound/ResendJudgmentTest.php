<?php

use App\Domain\Actions\Outcome;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\RequeueJudgedMessage;
use App\Domain\Rooms\Outbound\Actions\WithdrawJudgedMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Resend\ResendJudgments;
use App\Domain\Steps\StepKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\BlockedResend;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Proposals;

/*
 * „Poslat znovu?“, když zákazník mezitím napsal (#199, zakladatel 3. 11. 2026: „zalezi co napsal“), šev 1: souhlas
 * řemeslníka provede příkaz `resend_message` a ten zprávu nechá na úsudku myšlení. Exekutor návrhů je konzument
 * logu, proto bez obalující transakce.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník napsal před souhlasem | `needs_judgment`: zpráva zůstane neznámá a nezařazená, karta `failed` s důvodem v kroku „zahodil“, `room.resend_blocked` bez textu, podnět místnosti |
 * | exekutor běží znovu | druhé zastavení ani druhý podnět nevznikne |
 * | zákazník nenapsal | nový pokus jako dřív, zastavení nevzniká |
 * | zákazník napsal, ale původ se při převzetí nepřeověřuje (vlastní zpráva řemeslníka) | nový pokus jako dřív, zastavení nevzniká |
 * | zpráva se od zastavení změnila | úsudek nečeká: poslat ani stáhnout nejde (`judgment_not_pending`) |
 *
 * Zákazník, který napíše až po souhlasu (v okně na vrácení), dál dostane při převzetí „Poslat i tak?“
 * (`ApprovedOutboundTest`); karty „Poslat i tak?“ úsudek nemají, rozhodl řemeslník (#685).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class]);
    Outbound::registerTestModules();
});
afterEach(fn () => Outbound::resetClock());

it('zákazník mezitím napsal: zpráva znovu neodejde, karta skončí „nešlo to“ s důvodem a myšlení dostane podnět', function () {
    $a = Companies::create('Hájek podlahy');
    ['message' => $message, 'room' => $room, 'proposal' => $proposal] = BlockedResend::approved($a);

    Outbound::dispatch('2026-11-03 10:20');
    $blocked = CompanyActions::events($a, 'room.resend_blocked');
    $settled = array_values(array_filter(Outbound::steps($a), fn ($step) => $step->proposal_id === $proposal && $step->kind === StepKind::Discarded));
    $cues = CompanyContext::run($a->id, fn () => AssistantCue::query()->where('source_ref', BlockedResend::blockedEvent($a, $message))->get(['subject_type', 'subject_id'])->toArray());

    expect(Proposals::load($a, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(array_map(fn ($step) => $step->result, $settled))->toEqual([['outcome' => Outcome::Rejected->value, 'reason' => ResendMessageCommand::NEEDS_JUDGMENT]])
        ->and(Outbound::message($a, $message))->status->toBe(OutboundStatus::Unknown)->attempt->toBe(1)
        // Událost nese jen odkazy a kód důvodu, text zprávy ani zákazníka ne (ADR 0040).
        ->and($blocked)->toEqual([['type' => 'room.resend_blocked', 'aggregate_id' => $message, 'payload' => [
            'room_id' => $room, 'proposal_id' => $proposal, 'reason' => 'customer_wrote', 'version' => Outbound::message($a, $message)->version,
        ]]])
        ->and($cues)->toBe([['subject_type' => 'room', 'subject_id' => $room]])
        ->and(TestTransport::$sent)->toHaveCount(1);
});

it('exekutor běží znovu: druhé zastavení ani druhý podnět nevznikne', function () {
    $a = Companies::create('Hájek podlahy');
    ['message' => $message] = BlockedResend::approved($a);
    $cues = fn () => CompanyContext::run($a->id, fn () => AssistantCue::query()->count());
    $before = $cues();

    app(EventConsumers::class)->run();

    expect(CompanyActions::events($a, 'room.resend_blocked'))->toHaveCount(1)
        ->and($cues())->toBe($before)
        ->and(Outbound::message($a, $message)->status)->toBe(OutboundStatus::Unknown);
});

it('zákazník nenapsal: „Poslat znovu?“ zprávu pošle jako nový pokus a úsudek nevzniká', function () {
    $a = Companies::create('Hájek podlahy');
    ['message' => $message, 'proposal' => $proposal] = BlockedResend::asked($a);
    TestTransport::$send = 'sent';
    Proposals::answer($a, Proposals::tradesman($a), $proposal, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    Outbound::dispatch('2026-11-03 10:20');

    expect(Proposals::load($a, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(Outbound::message($a, $message))->status->toBe(OutboundStatus::Sent)->attempt->toBe(2)
        ->and(BlockedResend::blockedEvent($a, $message))->toBeNull();
});

it('zákazník napsal po zprávě, jejíž původ se nepřeověřuje: „Poslat znovu?“ ji pošle jako dřív a úsudek nevzniká', function (InitiatedBy $origin) {
    $a = Companies::create('Hájek podlahy');
    ['message' => $message, 'proposal' => $proposal] = BlockedResend::approved($a, $origin);

    Outbound::dispatch('2026-11-03 10:20');

    expect(Proposals::load($a, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(Outbound::message($a, $message))->status->toBe(OutboundStatus::Sent)->attempt->toBe(2)
        ->and(BlockedResend::blockedEvent($a, $message))->toBeNull();
})->with([InitiatedBy::Tradesman]);

it('zpráva se od zastavení změnila (třeba pozdní doručenka): úsudek nečeká, poslat ani stáhnout nejde', function () {
    $a = Companies::create('Hájek podlahy');
    ['message' => $message] = BlockedResend::approved($a);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message)->increment('version');
    Outbound::at('2026-11-03 10:20');

    $resend = CompanyActions::run($a, new RequeueJudgedMessage($message, now()->toIso8601ZuluString('microsecond')));
    $withdraw = CompanyActions::run($a, new WithdrawJudgedMessage($message));

    expect([$resend->outcome, $resend->data['code'] ?? null])->toBe([Outcome::Rejected, ResendJudgments::NOT_PENDING])
        ->and([$withdraw->outcome, $withdraw->data['code'] ?? null])->toBe([Outcome::Rejected, ResendJudgments::NOT_PENDING])
        ->and(Outbound::message($a, $message))->status->toBe(OutboundStatus::Unknown)->attempt->toBe(1);
});
