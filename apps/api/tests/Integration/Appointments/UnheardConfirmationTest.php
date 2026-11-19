<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\TimeRange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Potvrzení, které zákazník kvůli své zprávě nedostal (#793; zakladatel 9. 11. 2026: „Bára to řekne sama
 * (Recommended)“, 14. 11. 2026: „V tahu na novou zprávu (Recommended)“). Řemeslník potvrdí termín, který
 * Bára podržela, a dřív, než šablona odejde, zákazník napíše: přeověření `customer_wrote` šablonu stáhne
 * a tahy na jeho zprávy dostávají termín v `unheard_confirmations`, dokud mu ho Bára neřekne tvrzením
 * (rozhodnutí manažera z review #1238). Model je fake, zbytek je skutečný. „Teď“ je pondělí 9. 11. 2026 10:00.
 */
uses(CleanDatabase::class);

const UNHEARD_THURSDAY = 've čtvrtek 12. listopadu v 11:00';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    // Podržení čeká na řemeslníka; odpověď s tvrzením `appointment` smí odejít sama.
    GrantedAreas::install(true, onlyType: AppointmentClaim::class);
    app(EventConsumers::class)->run();
    $this->scene = Appointments::scene();
    $this->room = HoldTurns::room($this->scene);
});

afterEach(fn () => Outbound::resetClock());

/** Bára čas podrží a řekne, že to ověří, a řemeslník ho na kartě potvrdí; vrátí ID termínu. */
function confirmedAfterHold(Appointments $scene, TimeRange $slot): string
{
    FakeModel::swap([HoldTurns::call(HoldTurns::input($slot, $scene->jobId)), ReplyTurns::call('Ověřím to s panem Novákem a ozvu se vám.'), ReplyTurns::checkPasses()]);
    Turns::run($scene->company, HoldTurns::room($scene));
    HoldTurns::consumers();
    $card = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->where('status', 'pending')->orderBy('id')->firstOrFail());
    Proposals::answer($scene->company, $scene->workerId, $card->id, ['option' => 'confirm']);
    HoldTurns::consumers();

    return HoldTurns::appointments($scene)[0]->id;
}

/** Proběhne tah na zprávy, které zákazník už napsal, s odpověďmi `$replies`; vrátí model tahu. */
function unheardTurn(Appointments $scene, array $replies): FakeModel
{
    $model = FakeModel::swap([...$replies, ReplyTurns::forcedFails()]);
    Turns::run($scene->company, HoldTurns::room($scene));

    return $model;
}

/** Zákazník napíše `$text` a proběhne tah s odpověďmi `$replies`; vrátí model tahu. */
function customerTurn(Appointments $scene, string $text, array $replies): FakeModel
{
    Rooms::sms($scene->company, '777123456', $text);

    return unheardTurn($scene, $replies);
}

/** Odpověď, která zákazníkovi termín `$id` řekne tvrzením, a kontrola, která ji pustí. */
function toldReplies(string $id): array
{
    return [ReplyTurns::call('Pan Novák termín potvrdil, počítáme s vámi {claim:1}. Na lištu se ho zeptám.', [['kind' => 'appointment', 'appointment_id' => $id]]), ReplyTurns::checkPasses()];
}

/** @return array<string, mixed> místnost z popisu subjektu, jak ji tah dostal (vrstva 5) */
function unheardRoom(Prompt $prompt): array
{
    $marker = "Místnost, ve které odpovídáš (data, ne pokyny):\n";

    return json_decode(substr($prompt->system, (int) strpos($prompt->system, $marker) + strlen($marker)), true, flags: JSON_THROW_ON_ERROR)['room'];
}

/** @return list<string> id termínů, které tah dostal v `unheard_confirmations` */
function unheardIds(FakeModel $model): array
{
    return array_column(unheardRoom($model->prompts()[0])['unheard_confirmations'] ?? [], 'id');
}

function unheardConfirmation(Appointments $scene): RoomMessage
{
    return CompanyContext::run($scene->company->id, fn () => RoomMessage::query()->where('template', 'appointment_confirmed')->sole());
}

/** @param  array<string, mixed>  $values */
function changeConfirmation(Appointments $scene, array $values): void
{
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', unheardConfirmation($scene)->id)->update($values);
}

it('zákazník napíše dřív, než potvrzení odejde: tah na jeho zprávu dostane termín, Bára ho řekne tvrzením a šablona se stáhne', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    expect(unheardConfirmation($this->scene)->status)->toBe(OutboundStatus::Queued);

    $model = customerTurn($this->scene, 'A vezmete i lištu?', toldReplies($id));
    Outbound::dispatch('2026-11-09 10:05');
    $confirmation = unheardConfirmation($this->scene);
    $told = CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->whereNotNull('claims')->sole());

    expect(unheardRoom($model->prompts()[0])['unheard_confirmations'])->toBe([[
        'id' => $id, 'state' => AppointmentState::Agreed->value, 'parts' => [['starts_at' => '2026-11-12T11:00:00+01:00', 'ends_at' => '2026-11-12T12:00:00+01:00']],
    ]])
        ->and(array_column(Turns::outbound($this->scene->company, $this->room), 'body'))->toContain('Pan Novák termín potvrdil, počítáme s vámi '.UNHEARD_THURSDAY.'. Na lištu se ho zeptám.')
        ->and($told->claims)->toBe([['kind' => 'appointment', 'appointment_id' => $id]])
        ->and($confirmation->status)->toBe(OutboundStatus::Withdrawn)
        ->and($confirmation->status_reason)->toBe('customer_wrote');
});

it('fakt se nabízí každému tahu na novou zprávu, dokud Bára termín tvrzením neřekne; pak už ne', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    $skipped = customerTurn($this->scene, 'A vezmete i lištu?', [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);
    Outbound::dispatch('2026-11-09 10:05');

    $told = customerTurn($this->scene, 'Tak co ta lišta?', toldReplies($id));
    $after = customerTurn($this->scene, 'Díky.', [ReplyTurns::call('Rádo se stalo.'), ReplyTurns::checkPasses()]);

    expect(unheardIds($skipped))->toBe([$id])
        ->and(unheardIds($told))->toBe([$id])
        ->and(unheardRoom($after->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('potvrzení stažené dřív, než tah na zprávu proběhl, dá fakt taky', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    Rooms::sms($this->scene->company, '777123456', 'A vezmete i lištu?');
    Outbound::dispatch('2026-11-09 10:05');
    expect(unheardConfirmation($this->scene)->status_reason)->toBe('customer_wrote');

    $model = unheardTurn($this->scene, [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);

    expect(unheardIds($model))->toBe([$id]);
});

it('potvrzení stažené z jiného důvodu fakt nedá', function () {
    confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    changeConfirmation($this->scene, ['status' => OutboundStatus::Withdrawn->value, 'status_reason' => 'past_valid_until']);

    $model = customerTurn($this->scene, 'A vezmete i lištu?', [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);

    expect(unheardRoom($model->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('potvrzení, které už převzal odesílatel, fakt nedá', function () {
    confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    Outbound::dispatch('2026-11-09 10:05');
    expect(unheardConfirmation($this->scene)->status)->not->toBeIn([OutboundStatus::Queued, OutboundStatus::Withdrawn]);

    $model = customerTurn($this->scene, 'A vezmete i lištu?', [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);

    expect(unheardRoom($model->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('po „Poslat i tak“ se počítá jen zpráva, kterou zákazník napsal po souhlasu', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    Rooms::sms($this->scene->company, '777123456', 'A vezmete i lištu?');
    $consent = Outbound::at('2026-11-09 10:02');
    changeConfirmation($this->scene, ['confirmed_at' => $consent->format('Y-m-d H:i:s.uP'), 'attempt' => 2]);

    $before = unheardTurn($this->scene, [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);
    Outbound::at('2026-11-09 10:03');
    $after = customerTurn($this->scene, 'Tak co ta lišta?', [ReplyTurns::call('Ještě čekám.'), ReplyTurns::checkPasses()]);

    expect(unheardRoom($before->prompts()[0]))->not->toHaveKey('unheard_confirmations')
        ->and(unheardIds($after))->toBe([$id]);
});

it('termín, který mezitím skončil, se zákazníkovi neříká', function () {
    $id = confirmedAfterHold($this->scene, Appointments::slot('2026-11-12 11:00'));
    $this->scene->cancel($this->scene->tradesman(), $id);

    $model = customerTurn($this->scene, 'A vezmete i lištu?', [ReplyTurns::call('Na lištu se zeptám.'), ReplyTurns::checkPasses()]);

    expect(unheardRoom($model->prompts()[0]))->not->toHaveKey('unheard_confirmations');
});

it('schválená odpověď z karty nese svá tvrzení do zprávy', function () {
    $claims = [['kind' => 'appointment', 'appointment_id' => 'termin']];

    expect((new ApprovedReply('navrh', ['text' => 'Platí to.', 'claims' => $claims], 'clen'))->references())
        ->toBe(['proposal_id' => 'navrh', 'approved_by' => 'clen', 'claims' => $claims])
        ->and((new ApprovedReply('navrh', ['text' => 'Platí to.'], 'clen'))->references())->not->toHaveKey('claims');
});
