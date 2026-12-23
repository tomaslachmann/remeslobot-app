<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Unsent\UnsentReplyNotice;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Events\EventLog;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as ProposalsPort;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\Outbound\Actions\RecordDispatch;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Pojistka zpráv (#1614): u „proveď a oznam“ dostane řemeslník „Zákazníkovi jsem rovnou odpověděla“ až po přijetí odpovědi
 * odchozími zprávami a jen tehdy. Když přijatá odpověď pak nedojde (kanál ji odmítne, dispečer ji stáhne bez karty), řekne
 * mu druhé oznámení, že nedošla; kde ke stažení vznikla karta (režim „mluvím jen já“), řekne mu to karta sama. Šev 3: tah s fake modelem nad skutečným režimem zákazník, odpověď s potvrzenou cenou
 * v povolené oblasti cen.
 *
 * | Situace | Zákazník | Řemeslník |
 * |---|---|---|
 * | povolená odpověď přijata a odešla | odpověď | „Zákazníkovi jsem rovnou odpověděla: …“, nic dalšího |
 * | odchozí zprávy odpověď odmítnou (strop, odhlášený zákazník…; test přes odmítnutí stropem) | šablona předání | žádné „odpověděla jsem“, otázka (předání) |
 * | stažení „mluvím jen já“ po zařazení | šablona předání | „odpověděla jsem“ a karta s odpovědí, žádné „nedošla“ (řekne to karta) |
 * | kanál odeslanou odpověď odmítne (`failed`) | nic | „odpověděla jsem“ a „Zákazníkovi nakonec nedošla moje odpověď: …“ se stejnou citací |
 * | stažení s kartou, „Poslat i tak?“ a pak `failed` | šablona předání | „odpověděla jsem“, karta a jedno „nedošla“ |
 * | první oznámení Bára stáhla, pak `failed` | nic | žádné „nedošla“ |
 * | tah spadl po zařazení, odpověď mezitím `failed`, obnova | nic | „odpověděla jsem“ z obnovy a hned „nedošla“ |
 * | odpověď člověku, kterého řemeslník mezitím nechal vymazat (#1569) | nic | jen „odpověděla jsem“, žádné „nedošla“ |
 * | řemeslník odpověď sám vrátí | nic | jen „odpověděla jsem“, žádné „nedošla“ |
 * | stažení bez povolení (žádné „odpověděla jsem“) | šablona předání | karta, žádné „nedošla“ |
 *
 * „Teď“ je úterý 3. 11. 2026 10:00. Tah zapisuje vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

const REPLY_NOTICE_SENT = 'Pokládka vinylu na 12 m² vyjde orientačně 4–5 tisíc.';

const REPLY_NOTICE_TOLD = 'Zákazníkovi jsem rovnou odpověděla: „'.REPLY_NOTICE_SENT.'“';

const REPLY_NOTICE_UNSENT = 'Zákazníkovi nakonec nedošla moje odpověď: „'.REPLY_NOTICE_SENT.'“';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    Turns::startAt(Outbound::at('2026-11-03 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->room = ReplyTurns::room($this->company);
    // Konzumenti začínají od nasazení: kurzor se založí dřív, než se cokoli stáhne.
    Turns::drainEvents();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Tah s odpovědí s cenou z ceníku; `$granted` = oblast cen povolená („proveď a oznam“). */
function replyNoticeTurn(mixed $test, bool $granted = true): void
{
    GrantedAreas::install($granted, onlyType: PriceClaim::class);
    $item = PriceList::confirmedItem($test->company);
    FakeModel::swap([ReplyTurns::call('Pokládka vinylu na 12 m² vyjde orientačně {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]]), ReplyTurns::checkPasses()]);
    Turns::run($test->company, $test->room);
}

/** @return list<string> texty oznámení řemeslníkovi od nejstaršího */
function replyNoticeTexts(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', NoticeType::NAME)->orderBy('created_at')->orderBy('id')->pluck('payload')->map(fn (array $payload) => (string) $payload['text'])->all());
}

/** @return list<string> ID karet schválení */
function replyNoticeCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'approval')->pluck('id')->all());
}

/** Řemeslník zapne „mluvím jen já“ a dispečer převezme zralou odpověď, konzumenti doběhnou. */
function replyNoticeSilentDispatch(mixed $test): void
{
    Outbound::silent($test->company, (string) CompanyContext::run($test->company->id, fn () => RoomCustomer::of($test->room)));
    Outbound::dispatch('2026-11-03 10:02');
    Turns::drainEvents();
}

/** Konzument zpracuje stažení odpovědi ještě jednou, jako po pádu workeru, a chyba z něj propadne testu. */
function replyNoticeHandleAgain(Company $company): void
{
    $event = CompanyContext::run($company->id, fn () => app(EventLog::class)->latest(MessageStatusChanged::class, replyNoticeMessage($company)->id));
    CompanyContext::run($company->id, fn () => app(UnsentReplyNotice::class)->handle($event ?? throw new LogicException('Stažení není v logu.')));
}

/** Kanál odeslanou odpověď odmítne (doručenka `failed`), konzumenti doběhnou. */
function replyNoticeFails(Company $company): void
{
    $message = replyNoticeMessage($company);
    $result = CompanyActions::run($company, new RecordDispatch($message->id, $message->attempt, OutboundStatus::Failed, reason: 'rejected'), "test:{$message->id}:failed");

    expect($result->data['applied'] ?? null)->toBeTrue((string) $result->reason);
    Turns::drainEvents();
}

/** Konzument zpracuje ještě jednou založení prvního oznámení: druhá cesta k témuž „nedošla“ ho nezdvojí. */
function replyNoticeHandleToldAgain(Company $company): void
{
    CompanyContext::run($company->id, function () {
        $told = Proposal::query()->where('type', NoticeType::NAME)->orderBy('created_at')->orderBy('id')->firstOrFail();
        app(UnsentReplyNotice::class)->handle(app(EventLog::class)->latest(ProposalRaised::class, $told->id) ?? throw new LogicException('Oznámení není v logu.'));
    });
}

function replyNoticeMessage(Company $company): RoomMessage
{
    return CompanyContext::run($company->id, fn () => RoomMessage::query()->where('body', 'like', '%'.REPLY_NOTICE_SENT)->firstOrFail());
}

it('přijatá odpověď: řemeslník dostane „odpověděla jsem“ s textem a po odeslání nic dalšího', function () {
    replyNoticeTurn($this);
    Outbound::dispatch('2026-11-03 10:02');
    Turns::drainEvents();

    expect(Turns::steps($this->company))->toContain('gate_decision:execute_and_notify')
        ->and(Turns::outbound($this->company, $this->room))->toHaveCount(1)
        ->and(replyNoticeMessage($this->company)->status->value)->toBe('sent')
        ->and(replyNoticeTexts($this->company))->toBe([REPLY_NOTICE_TOLD]);
});

it('odchozí zprávy odpověď odmítnou: žádné „odpověděla jsem“, zákazník šablonu předání a řemeslník otázku', function () {
    RecordingOutbound::reset();
    RecordingOutbound::$rejectWith = 'limit';
    RecordingOutbound::$rejectOnly = CheckedReply::class;

    replyNoticeTurn($this);

    expect(Turns::steps($this->company))->toContain('gate_decision:execute_and_notify')
        ->and(array_column(RecordingOutbound::$sent, 'key'))->toHaveCount(2)
        ->and(Turns::outbound($this->company, $this->room))->toHaveCount(1)
        ->and(replyNoticeTexts($this->company))->toBe([])
        ->and(Turns::handoffs($this->company))->toHaveCount(1);
});

it('odpověď staženou výmazem kontaktní osoby řemeslníkovi neoznámí', function () {
    replyNoticeTurn($this);
    // Na zprávu, na kterou odpověď navazuje, psala kontaktní osoba, ne zákazník místnosti.
    $contact = People::create($this->company, 'Jana Horáková', '+420777000111', roles: []);
    DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', $this->room)->where('direction', 'inbound')->update(['author_person_id' => $contact]);
    $reply = replyNoticeMessage($this->company)->id;

    expect(CompanyActions::run($this->company, new ErasePerson($contact))->ok())->toBeTrue();
    Turns::drainEvents();

    expect(Outbound::message($this->company, $reply)->status)->toBe(OutboundStatus::Withdrawn)
        ->and(replyNoticeTexts($this->company))->toBe([REPLY_NOTICE_TOLD]);
});

it('stažení „mluvím jen já“ po zařazení: řemeslník má kartu s odpovědí, „nedošla“ nedostane', function () {
    replyNoticeTurn($this);

    replyNoticeSilentDispatch($this);
    replyNoticeHandleAgain($this->company);

    expect(replyNoticeMessage($this->company)->status->value)->toBe('withdrawn')
        ->and(Turns::outbound($this->company, $this->room))->toHaveCount(2)
        ->and(replyNoticeCards($this->company))->toHaveCount(1)
        ->and(replyNoticeTexts($this->company))->toBe([REPLY_NOTICE_TOLD]);
});

it('kanál odeslanou odpověď odmítne: „nedošla“ jednou a cituje totéž co „odpověděla jsem“, bez představení AI', function () {
    replyNoticeTurn($this);
    Outbound::dispatch('2026-11-03 10:02');
    Turns::drainEvents();

    replyNoticeFails($this->company);
    replyNoticeHandleAgain($this->company);
    replyNoticeHandleToldAgain($this->company);

    expect(replyNoticeMessage($this->company))->status->value->toBe('failed')->ai_disclosure->toBeTrue()
        ->and(replyNoticeMessage($this->company)->body)->not->toBe(REPLY_NOTICE_SENT)
        ->and(replyNoticeCards($this->company))->toBe([])
        ->and(replyNoticeTexts($this->company))->toBe([REPLY_NOTICE_TOLD, REPLY_NOTICE_UNSENT]);
});

it('stažení s kartou, pak nový pokus a `failed`: „nedošla“ jen jednou, z nedoručení', function () {
    replyNoticeTurn($this);
    replyNoticeSilentDispatch($this);
    // Zkratka za „Poslat i tak?“, nový pokus a odeslání: stav zprávy bez dispečera, ať ji režim „mluvím jen já“ nestáhne znovu.
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', replyNoticeMessage($this->company)->id)->update(['status' => 'sent']);

    replyNoticeFails($this->company);
    replyNoticeHandleAgain($this->company);

    expect(replyNoticeCards($this->company))->toHaveCount(1)
        ->and(replyNoticeTexts($this->company))->toBe([REPLY_NOTICE_TOLD, REPLY_NOTICE_UNSENT]);
});

it('první oznámení Bára stáhla: odpověď, která pak nedojde, „nedošla“ neoznamuje', function () {
    replyNoticeTurn($this);
    $told = CompanyContext::run($this->company->id, fn () => Proposal::query()->where('type', NoticeType::NAME)->sole());
    expect(app(ProposalsPort::class)->withdraw(Actor::assistant($this->company->id), $told->id, 'test:notice:withdraw')->ok())->toBeTrue();
    Outbound::dispatch('2026-11-03 10:02');
    Turns::drainEvents();

    replyNoticeFails($this->company);
    replyNoticeHandleAgain($this->company);

    expect(replyNoticeTexts($this->company))->toBe([REPLY_NOTICE_TOLD]);
});

it('tah spadl po zařazení a odpověď mezitím nedošla: obnova „odpověděla jsem“ založí a hned po něm „nedošla“', function () {
    Turns::breakInserts('proposals');
    expect(fn () => replyNoticeTurn($this))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Outbound::dispatch('2026-11-03 10:02');
    Turns::drainEvents();
    replyNoticeFails($this->company);

    Turns::run($this->company, $this->room);
    Turns::drainEvents();

    expect(Turns::outbound($this->company, $this->room))->toHaveCount(1)
        ->and(replyNoticeTexts($this->company))->toBe(['Zákazníkovi jsem rovnou odpověděla.', REPLY_NOTICE_UNSENT]);
});

it('odpověď, kterou řemeslník sám vrátí, „nedošla“ neoznamuje', function () {
    replyNoticeTurn($this);

    expect(Outbound::undo($this->company, replyNoticeMessage($this->company)->id)->ok())->toBeTrue();
    Turns::drainEvents();

    expect(replyNoticeMessage($this->company)->status->value)->toBe('undone')
        ->and(replyNoticeTexts($this->company))->toBe([REPLY_NOTICE_TOLD]);
});

it('stažená odpověď, o které řemeslník „odpověděla jsem“ nedostal, „nedošla“ neoznamuje', function () {
    // Bez povolení jde odpověď s cenou na kartu; odpověď bez ceny odejde sama („Bez ceny a termínu sama“) bez oznámení.
    GrantedAreas::install(false);
    FakeModel::swap([ReplyTurns::call(REPLY_NOTICE_SENT), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->room);

    replyNoticeSilentDispatch($this);
    replyNoticeHandleAgain($this->company);

    expect(replyNoticeMessage($this->company)->status->value)->toBe('withdrawn')
        ->and(replyNoticeCards($this->company))->toHaveCount(1)
        ->and(replyNoticeTexts($this->company))->toBe([]);
});
