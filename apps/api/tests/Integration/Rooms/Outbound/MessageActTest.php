<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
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
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Authorization\Consent;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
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
    $this->queue = function (?string $jobId, ?Consent $consent = null): Result {
        $content = new MessageTemplates([new ReminderTemplate])->render(ReminderTemplate::NAME);

        return app(CustomerOutbox::class)->send(Actor::assistant($this->company->id), $this->customer['room'], $content, InitiatedBy::Assistant, $consent, 'test:'.Str::uuid7(), $this->customer['input'], jobId: $jobId);
    };
    $this->send = fn (?string $jobId, ?Consent $consent = null): RoomMessage => Outbound::queued($this->company, ($this->queue)($jobId, $consent));
    $this->claim = function (RoomMessage $message): array {
        Outbound::at('2026-11-03 10:02');
        $claim = app(Actions::class)->run(Actor::system($this->company->id), new ClaimMessage($message->id));

        return [$claim->data['outcome'] ?? null, $claim->data['reason'] ?? null];
    };
    $this->queued = fn (Company $company, ?string $jobId): ?CustomerStop => CompanyContext::run($company->id, fn () => CustomerStop::queued(
        $this->customer['room'], $origin = app(MessageOrigins::class)->of(InitiatedBy::Assistant), heldAsAssistant: true, allowedWhenSilent: false, replyToId: null,
        act: app(MessageActs::class)->queued($this->customer['room'], $origin, true, false, null, null, null, $jobId === null ? null : Job::ref($jobId), confirmed: true),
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

it('zprávě zařazené před tím, než fronta úkon ukládala, ho převzetí složí z jejích údajů', function (array $was, bool $aboutBanned, array $claimed) {
    $banned = Jobs::create($this->company, $this->novak);
    $message = ($this->send)($aboutBanned ? $banned : Jobs::create($this->company, $this->novak));
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['act' => null, ...$was]);
    Rules::agree($this->company, 'never_initiate', 'job', $banned, Rules::COMPOSED, ['forbids' => true]);

    expect(($this->claim)($message))->toBe($claimed);
})->with([
    'šablona o zakázce se zákazem' => [[], true, ['withdrawn', ClaimMessage::AGREEMENT_FORBIDS]],
    'vlastní text o jiné zakázce' => [['template' => null, 'held_as_assistant' => true], false, ['dispatching', null]],
]);

it('vlastní text bez určené zakázky zařazení nepustí, když ho drží zákaz na otevřené zakázce; text o jiné zakázce odejde', function () {
    $bathroom = Jobs::create($this->company, $this->novak, 'Koupelna');
    $kitchen = Jobs::create($this->company, $this->novak, 'Kuchyň');
    Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    $ban = Rules::agree($this->company, 'never_initiate', 'job', $bathroom, Rules::COMPOSED, ['forbids' => true]);

    $unknownJob = ($this->queued)($this->company, null);

    expect([$unknownJob?->reason, $unknownJob?->personId])->toBe([ClaimMessage::AGREEMENT_FORBIDS, strtolower($this->novak)])
        // Text o Koupelně: zákaz zakázky (užší rozsah, o všem) se střetne s Novákovým povolením zpráv (širší rozsah,
        // užší oblast); zákaz ve střetu zprávu drží dál.
        ->and(($this->queued)($this->company, $bathroom)?->reason)->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and(($this->queued)($this->company, $kitchen))->toBeNull()
        ->and($ban->ok())->toBeTrue();
});

it('zprávu, kterou řemeslník pustil svým „ano“, jeho zákaz nedrží; úkon nese jeho výjimku a zahájila ji dál Bára', function () {
    Rules::agree($this->company, 'never_initiate', 'person', $this->novak, Rules::COMPOSED, ['forbids' => true]);
    $origin = app(MessageOrigins::class)->of(InitiatedBy::Tradesman);
    $queued = fn (bool $released) => CompanyContext::run($this->company->id, fn () => app(MessageActs::class)->queued($this->customer['room'], $origin, true, $released, null, null, null, null));
    $stop = fn (bool $released): ?CustomerStop => CompanyContext::run($this->company->id, fn () => CustomerStop::queued($this->customer['room'], $origin, true, $released, null, $queued($released)));
    $act = $queued(true);

    expect($stop(false)?->reason)->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and($stop(true))->toBeNull()
        ->and([$act?->initiator->value, $act?->consent?->value])->toBe(['assistant', 'member_exception']);
});

it('převzetí zprávy, jejíž příjemce se od zařazení nezměnil, rozhoduje nad uloženými cíli a příjemce určí jednou', function () {
    $message = ($this->send)(Jobs::create($this->company, $this->novak));
    $act = CompanyContext::run($this->company->id, fn () => app(MessageActs::class)->ofMessage($message, app(MessageOrigins::class)->of(InitiatedBy::Assistant), app(StopPeople::class)->ofMessage($message)));
    expect(MessageActs::stored($act))->toEqual($message->act);

    expect(($this->claim)($message))->toBe(['dispatching', null]);
});

/*
 * Fronta není cesta kolem dohod („dohody jsou autorizace pro báru na všechny tooly atd“): zprávu, kterou Bára
 * zahajuje sama, pustí jen rozhodnutí „smí“, nebo souhlas, který na rozhodnutí stačí.
 *
 * | Dohody | Souhlas zprávy | Zařazení a převzetí |
 * |---|---|---|
 * | firma: nikdy nepiš | nikdo | neodejde: zákaz |
 * | k tomu Novák: na zprávy se ptej (přesnější, zákaz přebije) | nikdo | neodejde: řemeslník chce být dotázán |
 * | totéž | člen ji schválil | odejde |
 * | firma: nikdy nepiš | člen ji schválil | neodejde: zákaz |
 * | dohoda, která ji pustila, mezitím skončila | dohoda | neodejde |
 * | žádná | nikdo | odejde |
 */
it('přesnější „zeptej se“ zákaz přebije, ale zprávu nepustí: odejde jen se souhlasem člena', function () {
    Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    $banned = ($this->queue)(null);

    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']);
    $asked = ($this->queue)(null);

    expect([$banned->ok(), $banned->rejectionCode('')])->toBe([false, ClaimMessage::AGREEMENT_FORBIDS])
        ->and([$asked->ok(), $asked->rejectionCode('')])->toBe([false, ClaimMessage::AGREEMENT_ASKS])
        ->and(($this->claim)(($this->send)(null, Consent::Member)))->toBe(['dispatching', null]);
});

it('„zeptej se“ řečené po zařazení zprávu stáhne; zprávu schválenou členem ne, tu stáhne jen zákaz', function (array $agreed, ?Consent $consent, array $claimed) {
    $message = ($this->send)(null, $consent);

    Rules::agree($this->company, ...$agreed);

    expect(($this->claim)($message))->toBe($claimed);
})->with([
    'nikdo ji neschválil, „zeptej se“' => [['autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']], null, ['withdrawn', ClaimMessage::AGREEMENT_ASKS]],
    'schválil ji člen, „zeptej se“' => [['autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']], Consent::Member, ['dispatching', null]],
    'schválil ji člen, zákaz' => [['never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]], Consent::Member, ['withdrawn', ClaimMessage::AGREEMENT_FORBIDS]],
]);

it('zprávu puštěnou dohodou drží i to, že dohoda mezitím skončila; zprávu, o které žádná dohoda nemluví a nikdo ji neschválil, fronta nedrží', function () {
    $allowing = Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']));
    $byAgreement = ($this->send)(null, Consent::Agreement);
    $byNobody = ($this->send)(null);

    Outbound::at('2026-11-03 10:01');
    CompanyActions::run($this->company, new EndRule($allowing), actor: Rules::tradesman($this->company));

    expect(($this->claim)($byAgreement))->toBe(['withdrawn', ClaimMessage::AGREEMENT_ASKS])
        ->and(($this->claim)($byNobody))->toBe(['dispatching', null]);
});
