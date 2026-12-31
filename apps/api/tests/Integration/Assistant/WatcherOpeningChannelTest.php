<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\SetPreferredChannel;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rooms\WriteOutbound;
use Tests\Support\Rules;

/*
 * Věta o představení u Hlídače platí pro kanál, kterým jeho zpráva opravdu odejde (#2033, review S1): zahajovaná zpráva
 * jde kanálem přání zákazníka (#1996), ne kanálem jeho poslední zprávy. Jedno pravidlo (`InitiatedChannel`) pro větu,
 * kontrolu zprávy i odeslání. Jana napsala SMS, přeje si e-mail, oba kontakty má zapsané; skutečná fronta a dispečer,
 * model je fake a větu poslechne (že ji poslechne skutečný model, měří eval).
 *
 * | Bára už psala | věta v kontextu | e-mail zákaznici |
 * |---|---|---|
 * | SMS (představení v e-mailu dlužné) | ano | představení a text bez pozdravu: jediný pozdrav |
 * | e-mailem (v SMS dlužné, v e-mailu ne) | ne | jen text modelu s jeho pozdravem: žádná zpráva bez pozdravu |
 */

uses(CleanDatabase::class);

const OPENING_CHANNEL_SENTENCE = 'Před tvoji odpověď se v této zprávě sama přidá věta „Dobrý den, jsem Bára, AI asistentka řemeslníka.“';

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-09 10:00');
    GrantedAreas::install();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Jana s telefonem i e-mailem, která napsala SMS a přeje si e-mail, a předchozí zpráva Báry kanálem `$wrote`; vrátí [firma, místnost]. */
function openingChannelJana(string $wrote): array
{
    $company = Companies::create('Hájek podlahy');
    Rules::messagesDefault($company);
    $jana = (string) People::run($company, new CreatePerson('Jana Nováková', roles: [PersonRole::Customer], identifiers: [['type' => 'phone', 'value' => '+420777123456'], ['type' => 'email', 'value' => 'jana@example.cz']]))->data['person_id'];
    $room = (string) Rooms::sms($company, '+420777123456', 'Dobrý den, kdy přijdete?')->roomId;
    app(Actions::class)->run(Actor::assistant($company->id), new WriteOutbound($room, $wrote, 'Dobrý den, jsem Bára, AI asistentka řemeslníka. Zjistím to.', 'reply'), 'test:outbound:'.Str::uuid7());
    expect(People::run($company, new SetPreferredChannel($jana, 'email'))->ok())->toBeTrue();

    return [$company, $room];
}

/** Myšlení nad místností: Bára napíše `$text` a kontrola projde; vrátí systémový prompt a odeslaný e-mail. @return array{string, RoomMessage} */
function openingChannelThought(Company $company, string $room, string $text): array
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(WriteCustomerTool::NAME, ['text' => $text, 'topic' => 'messages'], id: 'call_write'), ReplyTurns::checkPasses()]);
    app(AssistantTurns::class)->run($company->id, 'room', $room, AssistantMode::Watcher);
    $queued = array_values(array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message) => $message->initiated_by === InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-09 10:05');

    return [$model->prompts()[0]->system, Outbound::message($company, $queued[0]->id)];
}

it('Bára psala SMS, zákaznice chce e-mail: věta o představení v kontextu, e-mail s jediným pozdravem', function () {
    [$company, $room] = openingChannelJana('sms');
    $text = 'Pan Hájek přijde ve středu v devět.';

    [$system, $sent] = openingChannelThought($company, $room, $text);

    expect($system)->toContain(OPENING_CHANNEL_SENTENCE)
        ->and($sent)->status->toBe(OutboundStatus::Sent)->channel->toBe('email')
        ->body->toBe('Dobrý den, jsem Bára, AI asistentka řemeslníka. '.$text);
});

it('Bára psala e-mailem, zákaznice naposledy SMS: věta chybí, e-mail nese pozdrav modelu', function () {
    [$company, $room] = openingChannelJana('email');
    $text = 'Dobrý den, paní Nováková, pan Hájek přijde ve středu v devět.';

    [$system, $sent] = openingChannelThought($company, $room, $text);

    expect($system)->not->toContain('Před tvoji odpověď')
        ->and($sent)->status->toBe(OutboundStatus::Sent)->channel->toBe('email')->ai_disclosure->toBeFalse()
        ->body->toBe($text);
});
