<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\Stops\StopPeople;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Rules;

uses(CleanDatabase::class);

/*
 * Odchozí zpráva nese úkon, o kterém rozhodují dohody (#2537): komu jde, čeho se týká, téma, oblast a kdo ji zahájil,
 * jak to řeklo zařazení. Pojistka nástroje, zařazení i převzetí k odeslání rozhodují nad úkonem složeným na jednom
 * místě; kam jeho lidé a zakázka patří a které dohody platí, čte každé z nich znovu.
 */
beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at('2026-11-03 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->customer = Outbound::customer($this->company, 'sms');
    $this->novak = $this->customer['person'];
    $this->send = function (?string $jobId): RoomMessage {
        $content = new MessageTemplates([new ReminderTemplate])->render(ReminderTemplate::NAME);

        return Outbound::queued($this->company, app(CustomerOutbox::class)->send(Actor::assistant($this->company->id), $this->customer['room'], $content, InitiatedBy::Assistant, 'test:'.Str::uuid7(), $this->customer['input'], jobId: $jobId));
    };
    $this->claim = function (RoomMessage $message): array {
        Outbound::at('2026-11-03 10:02');
        $claim = app(Actions::class)->run(Actor::system($this->company->id), new ClaimMessage($message->id));

        return [$claim->data['outcome'] ?? null, $claim->data['reason'] ?? null];
    };
    $this->queued = fn (Company $company, ?string $jobId): ?CustomerStop => CompanyContext::run($company->id, fn () => CustomerStop::queued(
        $this->customer['room'], app(MessageOrigins::class)->of(InitiatedBy::Assistant), heldAsAssistant: true, allowedWhenSilent: false, template: null, topic: null, replyToId: null, jobId: $jobId,
    ));
});

afterEach(fn () => Outbound::resetClock());

it('zařazení uloží se zprávou její úkon: příjemce, zakázku, oblast šablony a že ji zahájila Bára', function () {
    $job = Jobs::create($this->company, $this->novak);

    $message = ($this->send)($job);

    expect($message->act)->toEqual([
        'initiator' => 'assistant',
        'area' => 'messages',
        'topics' => [['name' => 'messages', 'trusted' => true]],
        'targets' => [
            ['type' => 'person', 'id' => strtolower($this->novak), 'relation' => 'recipient', 'certainty' => 'exact'],
            ['type' => 'job', 'id' => strtolower($job), 'relation' => 'subject', 'certainty' => 'exact'],
        ],
        'requires_signed_agreement' => false,
        'consent' => null,
    ]);
});

it('převzetí rozhoduje nad uloženým úkonem a dohody čte znovu: zákaz u zákazníka zakázky přišel až po zařazení', function (Closure $ban, ?string $reason) {
    $job = Jobs::create($this->company, $this->novak);
    $message = ($this->send)($job);

    $ban($this, $job);

    expect(($this->claim)($message))->toBe([$reason === null ? 'dispatching' : 'withdrawn', $reason]);
})->with([
    'zákaz na zakázce zprávy' => [fn ($test, string $job) => Rules::agree($test->company, 'never_initiate', 'job', $job, Rules::COMPOSED, ['forbids' => true]), ClaimMessage::AGREEMENT_FORBIDS],
    'zákaz u zákazníka zakázky' => [fn ($test) => Rules::agree($test->company, 'never_initiate', 'person', $test->novak, Rules::COMPOSED, ['forbids' => true]), ClaimMessage::AGREEMENT_FORBIDS],
    'zákaz na jiné zakázce zákazníka' => [fn ($test) => Rules::agree($test->company, 'never_initiate', 'job', Jobs::create($test->company, $test->novak, 'Kuchyň'), Rules::COMPOSED, ['forbids' => true]), null],
    'zákaz firmy a přesnější povolení u zákazníka' => [function ($test) {
        Rules::agree($test->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
        Rules::agree($test->company, 'autonomy', 'person', $test->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    }, null],
    'zákaz firmy' => [fn ($test) => Rules::agree($test->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]), ClaimMessage::AGREEMENT_FORBIDS],
]);

it('o čem zpráva je, se po zařazení nemění: zakázka přepsaná v řádku zprávy rozhodnutí nezmění', function () {
    $banned = Jobs::create($this->company, $this->novak);
    $message = ($this->send)(null);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['job_id' => $banned]);
    Rules::agree($this->company, 'never_initiate', 'job', $banned, Rules::COMPOSED, ['forbids' => true]);

    expect(($this->claim)($message))->toBe(['dispatching', null]);
});

it('zprávě zařazené před tím, než fronta úkon ukládala, ho převzetí složí z jejích údajů', function () {
    $banned = Jobs::create($this->company, $this->novak);
    $message = ($this->send)($banned);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['act' => null]);
    Rules::agree($this->company, 'never_initiate', 'job', $banned, Rules::COMPOSED, ['forbids' => true]);

    expect(($this->claim)($message))->toBe(['withdrawn', ClaimMessage::AGREEMENT_FORBIDS]);
});

it('vlastní text bez určené zakázky zařazení nepustí, když ho drží zákaz na otevřené zakázce; text o jiné zakázce odejde', function () {
    $bathroom = Jobs::create($this->company, $this->novak, 'Koupelna');
    $kitchen = Jobs::create($this->company, $this->novak, 'Kuchyň');
    Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    $ban = Rules::agree($this->company, 'never_initiate', 'job', $bathroom, Rules::COMPOSED, ['forbids' => true]);

    $unknownJob = ($this->queued)($this->company, null);

    expect([$unknownJob?->reason, $unknownJob?->personId])->toBe([ClaimMessage::AGREEMENT_FORBIDS, strtolower($this->novak)])
        ->and(($this->queued)($this->company, $bathroom)?->reason)->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and(($this->queued)($this->company, $kitchen))->toBeNull()
        ->and($ban->ok())->toBeTrue();
});

it('zprávu, kterou řemeslník pustil svým „ano“, jeho zákaz nedrží; úkon nese jeho výjimku a zahájila ji dál Bára', function () {
    Rules::agree($this->company, 'never_initiate', 'person', $this->novak, Rules::COMPOSED, ['forbids' => true]);
    $stop = fn (bool $released): ?CustomerStop => CompanyContext::run($this->company->id, fn () => CustomerStop::queued(
        $this->customer['room'], app(MessageOrigins::class)->of(InitiatedBy::Tradesman), heldAsAssistant: true, allowedWhenSilent: $released, template: null, topic: null, replyToId: null,
    ));
    $act = CompanyContext::run($this->company->id, fn () => app(MessageActs::class)->queued($this->customer['room'], app(MessageOrigins::class)->of(InitiatedBy::Tradesman), true, true, null, null, null, null));

    expect($stop(false)?->reason)->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and($stop(true))->toBeNull()
        ->and([$act?->initiator->value, $act?->consent?->value])->toBe(['assistant', 'member_exception']);
});

it('převzetí zprávy, jejíž příjemce se od zařazení nezměnil, rozhoduje nad uloženými cíli a příjemce určí jednou', function () {
    $message = ($this->send)(Jobs::create($this->company, $this->novak));
    $act = CompanyContext::run($this->company->id, fn () => app(MessageActs::class)->ofMessage($message, app(MessageOrigins::class)->of(InitiatedBy::Assistant), app(StopPeople::class)->ofMessage($message)));
    expect(MessageActs::stored($act))->toEqual($message->act);
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });

    expect(($this->claim)($message))->toBe(['dispatching', null]);
    fwrite(STDERR, "\n[dotazy převzetí zprávy s nezměněným příjemcem] {$count}\n");
});
