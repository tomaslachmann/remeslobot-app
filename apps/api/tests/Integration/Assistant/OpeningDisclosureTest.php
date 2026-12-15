<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
use App\Domain\Company\Company;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\ReceivedMessage;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Bára ví, že ji u první zprávy v kanálu představí věta před jejím textem, a sama proto nezdraví
 * (#720, zakladatel: „Model ví a nezdraví“). Věta v kontextu je jen u odpovědi, kterou představení
 * opravdu začne, podle stejného pravidla jako při převzetí zprávy k odeslání. Model je fake: že
 * Bára větu poslechne, měří eval.
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

const OPENING_BRIEF = 'Před tvoji odpověď se v této zprávě sama přidá věta „Dobrý den, jsem Bára, AI asistentka řemeslníka.“';

const OPENING_MARK = 'Před tvoji odpověď';

const OPENING_PHONE = '+420777123456';

/** Prompt prvního volání modelu v tahu nad místností; model skončí textem, zákazník dostane šablonu. Vynucenou odpověď (#1070) dostane jen vynucovaný režim. */
function openingPrompt(Company $company, string $roomId, AssistantMode $mode = AssistantMode::Customer): Prompt
{
    $model = FakeModel::swap([Reply::withText('Zeptám se.'), ...ReplyTurns::forcedFailsFor($mode)]);
    Turns::run($company, $roomId, $mode);

    return $model->prompts()[0];
}

function openingSms(Company $company, string $body = 'Děláte i podlahy?'): ReceivedMessage
{
    return Rooms::sms($company, OPENING_PHONE, $body);
}

describe('zákaznický tah', function () {
    beforeEach(fn () => Turns::registerTestModules());

    it('první zpráva v kanálu ví, že ji začne představení, věta stojí před daty místnosti a mimo sdílené vrstvy', function () {
        $company = Companies::create('Hájek podlahy');

        $prompt = openingPrompt($company, (string) openingSms($company)->roomId);

        expect($prompt->system)->toContain(OPENING_BRIEF)
            ->and((int) strpos($prompt->system, OPENING_MARK))->toBeLessThan((int) strpos($prompt->system, 'Místnost, ve které odpovídáš'))
            ->and(Turns::sharedLayers($prompt))->not->toContain('nepředstavuj')
            ->and($prompt->stablePrefix[2]->text)->not->toContain(OPENING_MARK);
    });

    it('věta říká přesné představení persony firmy', function () {
        $company = Companies::create('Hájek podlahy');
        DB::connection(Connections::OWNER)->table('companies')->where('id', $company->id)->update(['assistant_name' => 'Zdena']);

        expect(openingPrompt($company, (string) openingSms($company)->roomId)->system)->toContain('„Dobrý den, jsem Zdena, AI asistentka řemeslníka.“');
    });

    it('další zpráva v témže kanálu větu nedostane', function () {
        $company = Companies::create('Hájek podlahy');
        $room = (string) openingSms($company)->roomId;
        expect(openingPrompt($company, $room)->system)->toContain(OPENING_MARK);

        openingSms($company, 'A kolik to stojí?');

        expect(openingPrompt($company, $room)->system)->not->toContain(OPENING_MARK);
    });

    it('první e-mail po doručené SMS větu dostane: představení patří každému kanálu', function () {
        $company = Companies::create('Hájek podlahy');
        $sms = openingSms($company);
        openingPrompt($company, (string) $sms->roomId);

        Rooms::receive($company, new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Posílám to i mailem.', senderPersonId: $sms->senderPersonId));

        expect(openingPrompt($company, (string) $sms->roomId)->system)->toContain(OPENING_MARK);
    });

    it('zpráva, která zákazníkovi nedošla, představení nenahradí', function (OutboundStatus $status) {
        $company = Companies::create('Hájek podlahy');
        $room = (string) openingSms($company)->roomId;
        $earlier = RecordingOutbound::write($company, $room);
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', $earlier)->update(['status' => $status->value]);

        expect(openingPrompt($company, $room)->system)->toContain(OPENING_MARK);
    })->with([
        'čeká ve frontě' => OutboundStatus::Queued,
        'stažená' => OutboundStatus::Withdrawn,
    ]);

    it('zpráva parťáka, která zákazníkovi došla, větu vypne', function () {
        $company = Companies::create('Hájek podlahy');
        $room = (string) openingSms($company)->roomId;
        RecordingOutbound::write($company, $room);

        expect(openingPrompt($company, $room)->system)->not->toContain(OPENING_MARK);
    });

    it('o větě rozhoduje kanál posledního vstupu tahu, tím odpověď odejde', function (string $first, string $last, bool $briefed) {
        $company = Companies::create('Hájek podlahy');
        $customer = Outbound::customer($company, $first, OPENING_PHONE);
        // Bára už zákazníkovi napsala SMS, e-mailem ještě ne.
        RecordingOutbound::write($company, $customer['room']);
        Outbound::write($company, $customer, $last);

        $prompt = openingPrompt($company, $customer['room']);

        expect(Turns::inputsOf($prompt))->toContain('Kolik stojí podlaha?')->toContain('A ještě jedna věc.')
            ->and(str_contains($prompt->system, OPENING_MARK))->toBe($briefed);
    })->with([
        'poslední vstup z kanálu, kde ještě nepsala' => ['sms', 'email', true],
        'poslední vstup z kanálu, kde už psala' => ['email', 'sms', false],
    ]);

    it('přes skutečné odchozí zprávy: první odpověď začne představením, další nemá větu ani představení', function () {
        app()->bind(OutboundMessages::class, OutboundQueue::class);
        $company = Companies::create('Hájek podlahy');
        Outbound::at('2026-11-03 10:00');
        $room = (string) openingSms($company)->roomId;

        expect(openingPrompt($company, $room)->system)->toContain(OPENING_MARK);
        Outbound::dispatch('2026-11-03 10:02');
        // Předání odejde podruhé až po odpovědi zákazníkovi (#1182): odpověď parťáka mimo tah čeká ve frontě až do zítřka,
        // zákazníkovi nedošla, takže představení dál vypíná jen první šablona.
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', RecordingOutbound::write($company, $room))
            ->update(['status' => OutboundStatus::Queued->value, 'dispatch_after' => '2026-11-04 10:00:00+01']);

        openingSms($company, 'A kolik to stojí?');
        expect(openingPrompt($company, $room)->system)->not->toContain(OPENING_MARK);
        Outbound::dispatch('2026-11-03 10:04');

        expect(array_map(fn (RoomMessage $message) => [$message->status, $message->ai_disclosure, $message->body], Outbound::outgoing($company, $room)))->toBe([
            [OutboundStatus::Sent, true, 'Dobrý den, jsem Bára, AI asistentka řemeslníka. Tohle vám řekne řemeslník sám, napíšu mu to.'],
            [OutboundStatus::Queued, false, 'Ozvu se.'],
            [OutboundStatus::Sent, false, 'Tohle vám řekne řemeslník sám, napíšu mu to.'],
        ]);
    });

    it('odpověď na hovor představení nezačne, říká se v hovoru', function () {
        $company = Companies::create('Hájek podlahy');
        $call = Rooms::hiddenCall($company, 'call-1');

        expect(CompanyContext::run($company->id, fn () => app(CustomerOutbox::class)->openingDisclosure((string) $call->roomId, (string) $call->messageId)))->toBeNull();
    });

    it('po přesměrování místnosti se věta najde podle původní místnosti', function () {
        $company = Companies::create('Hájek podlahy');
        $source = openingSms($company);
        $target = (string) Rooms::sms($company, '+420777654321', 'Druhý zákazník.')->roomId;
        $owner = DB::connection(Connections::OWNER);
        $owner->table('room_messages')->where('id', $source->messageId)->update(['origin_room_id' => $source->roomId, 'room_id' => $target, 'excluded_from_turn' => true]);
        $owner->table('rooms')->where('id', $source->roomId)->update(['assigned_room_id' => $target]);

        expect(CompanyContext::run($company->id, fn () => app(CustomerOutbox::class)->openingDisclosure((string) $source->roomId, (string) $source->messageId)))
            ->toBe('Dobrý den, jsem Bára, AI asistentka řemeslníka.');
    });

    it('řemeslnický tah nad místností větu nedostane, i když zákazníkovi ještě nic neodešlo', function () {
        $company = Companies::create('Hájek podlahy');
        $room = (string) Rooms::hiddenCall($company, 'call-1')->roomId;

        expect(openingPrompt($company, $room, AssistantMode::Tradesman)->system)->not->toContain(OPENING_MARK);
    });
});

/** Prompt myslícího tahu (Hlídač) nad místností `$roomId`, probuzeného podnětem místnosti. */
function openingWatcherPrompt(Company $company, string $roomId): Prompt
{
    CompanyActions::run($company, new RecordCue('room', $roomId, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));

    $model = FakeModel::swap([Reply::withToolCall(StaySilentTool::NAME, ['reason' => 'nothing_new'], id: 'call_silent')]);
    Turns::run($company, $roomId, AssistantMode::Watcher);

    return $model->prompts()[0];
}

/*
 * Hlídač píše vlastní text (`write_customer`) celý i s pozdravem; o představení, které kód přidá před jeho zprávu, ví
 * stejnou větou jako odpověď v rozhovoru (#2033).
 */
describe('myslící tah (Hlídač)', function () {
    beforeEach(fn () => Turns::registerTestModules());

    it('zákazník, kterému Bára ještě nepsala: věta o představení', function () {
        $company = Companies::create('Hájek podlahy');

        expect(openingWatcherPrompt($company, (string) openingSms($company)->roomId)->system)->toContain(OPENING_BRIEF);
    });

    it('zpráva parťáka, která zákazníkovi došla, větu vypne', function () {
        $company = Companies::create('Hájek podlahy');
        $room = (string) openingSms($company)->roomId;
        RecordingOutbound::write($company, $room);

        expect(openingWatcherPrompt($company, $room)->system)->not->toContain(OPENING_MARK);
    });

    it('člověk, který nikdy nepsal: věta s představením i s firmou, jak ho přidá převzetí', function () {
        $company = Companies::create('Hájek podlahy');
        $room = CompanyActions::string(CompanyActions::run($company, new OpenPersonRoom(People::create($company, 'Jan Novák', OPENING_PHONE)))->data['room_id'] ?? null, 'Místnost nevznikla.');

        expect(openingWatcherPrompt($company, $room)->system)->toContain('Před tvoji odpověď se v této zprávě sama přidá věta „Dobrý den, jsem Bára, AI asistentka řemeslníka z firmy Hájek podlahy.“');
    });
});

it('skutečný režim řemeslníka v rozhovoru větu nedostane', function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));

    $model = TradesmanTurns::ask(Appointments::scene(), 'Co mám zítra?', [Reply::withText('Nic.')]);

    expect($model->prompts()[0]->system)->not->toContain(OPENING_MARK);
});
