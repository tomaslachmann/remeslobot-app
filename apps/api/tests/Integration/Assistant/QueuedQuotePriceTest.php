<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\Outdated\OutdatedPriceNotices;
use App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport\LostSupportRecheck;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\Returned\ReturnedQuote;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Quotes\Actions\DiscardQuoteEdit;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Events\QuoteEdited;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpTemplate;
use App\Domain\Quotes\Messages\Outdated\OutdatedQuoteNotices;
use App\Domain\Quotes\Messages\Sent\QuoteSentKey;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\Rechecks\StillAwaiting\QuoteStillAwaitingRecheck;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Rechecks\HoldsAgain;
use App\Domain\Rooms\Outbound\Returned\ReturnedChange;
use App\Domain\Rooms\Outbound\Returned\ReturnedChanges;
use App\Domain\Rooms\Outbound\Returned\ReturnedMatter;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;
use Tests\Support\Proposals\SendAt;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Quotes;
use Tests\Support\Rooms;

/*
 * Schválená odpověď s cenou nabídky čeká na odeslání a cena se mezitím změní (#47, #1819). Zakladatel 25. 12. 2026:
 * „Neposlat a říct Vám to (Doporučeno)“, stejně u „Poslat znovu?“ a „Poslat i tak?“. Podklad je cena uložená
 * u tvrzení zprávy a dnešní stav nabídky, ne text. Zákazník se ptal SMS, nabídka je na 7 000 Kč do 5. 12. 2026; řemeslník odpověď schválil
 * v pondělí 23. 11. ve 22:30 na „Ráno v 8:00“.
 *
 * | Co se do rána stane s nabídkou | Zpráva | Řemeslník |
 * |---|---|---|
 * | nic, nebo úprava, kterou zahodil, nebo ji zákazník přijal | odejde | nic |
 * | úprava čeká na odeslání, nebo už nová verze odešla | neodejde | dozví se, že se nabídka změnila |
 * | nová verze má stejnou cenu i platnost | odejde | nic |
 * | zákazník ji odmítl | neodejde | dozví se, že nabídka neplatí |
 * | úprava čekala a ráno ji zahodí | neodešla; po „ano“ odejde | Bára se zeptá, jestli ji poslat; když mu mezitím odpověděl sám, neptá se; na připomenutí z myšlení a neschválenou odpověď taky ne; přednost má „Posílám nabídku“ |
 * | totéž u věci, jejíž modul se neptá (termín, #2447) | rozhodne modul | jádro kartu nezaloží |
 * | úprava čeká a jde o opakovaný pokus | neodejde, na „Poslat i tak?“ se neptá | „znovu“ jen když se neví, jestli došel první |
 */

uses(CleanDatabase::class);

const QUEUED_PRICE_TEXT = 'Nabídka vychází na 7 000 Kč s platností do 5. prosince.';

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    InvoiceMessages::realOutbound();
    Outbound::at('2026-11-23 10:00');
    $this->company = Companies::create('Hájek');
    $this->quote = Quotes::create($this->company);
    expect(Quotes::run($this->company, SendQuote::direct($this->quote, 1))->ok())->toBeTrue();
    $asked = Rooms::sms($this->company, '+420777123456', 'Dobrý den, na kolik ta nabídka vychází?');
    [$this->room, $this->asked] = [(string) $asked->roomId, (string) $asked->messageId];
});

/** 20 m² za `$unitPrice` haléřů, platnost do 5. 12. 2026: 85000 je 17 000 Kč, 35000 je 7 000 Kč. */
function queuedPriceContent(int $unitPrice): QuoteContent
{
    return new QuoteContent([new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, $unitPrice, 'non_payer', null, 'said')], 'net', '2026-11-05', '2026-12-05');
}

/** Řemeslník ve 22:30 schválí odpověď s cenou na „Ráno v 8:00“; vrátí ji ve frontě, je 23:00. */
function queuedPriceApproved(mixed $test): RoomMessage
{
    FixedTurnOrigins::allow(InitiatedBy::Reply);
    Outbound::at('2026-11-23 22:30');
    $card = Proposals::approval($test->company, $test->room, ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply_to_input_id' => $test->asked,
        'reply' => ['text' => QUEUED_PRICE_TEXT, 'draft' => 'Nabídka vychází na {claim:1}.', 'claims' => [['kind' => 'quote', 'quote_id' => $test->quote, 'stated' => ['total' => '7 000 Kč', 'valid_until' => '2026-12-05']]]],
    ]]);
    expect(Proposals::answer($test->company, Proposals::tradesman($test->company), $card, SendAt::later($test->company, $card))->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    [$queued] = Outbound::outgoing($test->company, $test->room);
    expect($queued)->body->toBe(QUEUED_PRICE_TEXT)->status->toBe(OutboundStatus::Queued);
    Outbound::at('2026-11-23 23:00');

    return $queued;
}

/** Ráno v 8:00: zpráva po převzetí a co Bára řekla řemeslníkovi (nad čím, text). @return array{RoomMessage, list<array{string, string, mixed}>} */
function queuedPriceMorning(Company $company, RoomMessage $queued): array
{
    Outbound::dispatch('2026-11-24 08:00');
    app(EventConsumers::class)->run();
    $notices = array_filter(Outbound::proposals($company), fn (Proposal $proposal): bool => $proposal->type === NoticeType::NAME);

    return [Outbound::message($company, $queued->id), array_values(array_map(fn (Proposal $notice): array => [$notice->subject_type, $notice->subject_id, $notice->payload['text'] ?? null], $notices))];
}

it('cena, která ráno pořád platí: schválená odpověď odejde a řemeslníkovi se nic neříká', function (Closure $overnight) {
    $queued = queuedPriceApproved($this);
    $overnight($this->company, $this->quote);

    [$message, $notices] = queuedPriceMorning($this->company, $queued);

    expect($message->status)->toBe(OutboundStatus::Sent)
        ->and($notices)->toBe([]);
})->with([
    'nabídka beze změny' => [fn () => null],
    'úprava, kterou do rána zahodil' => [function (Company $company, string $quote) {
        QuoteFollowUps::unsentRevision($company, $quote);
        expect(Quotes::run($company, new DiscardQuoteEdit($quote, 3))->ok())->toBeTrue();
    }],
    'zákazník ji přijal' => [fn (Company $company, string $quote) => Quotes::setState($company, $quote, Quote::ACCEPTED)],
]);

it('cena, která už neplatí: ráno neodejde a Bára to řemeslníkovi řekne u zákazníka jednou', function (Closure $overnight, string $text) {
    $queued = queuedPriceApproved($this);
    $overnight($this->company, $this->quote);

    [$message, $notices] = queuedPriceMorning($this->company, $queued);

    expect($message)->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(LostSupportRecheck::NAME)
        ->and($notices)->toBe($told = [['room', $this->room, sprintf($text, '')]])
        ->and(Outbound::outgoing($this->company, $this->room))->toHaveCount(1);

    // Konzument tutéž událost zpracuje znovu, jako po pádu před posunem, a nabídka mezitím skončila: text by byl jiný.
    Quotes::setState($this->company, $this->quote, Quote::DECLINED);
    CompanyContext::run($this->company->id, function () use ($queued) {
        $id = DB::table('domain_events')->where('type', 'room.message_status_changed')->where('aggregate_id', $queued->id)->orderByDesc('seq')->value('id');
        app(OutdatedPriceNotices::class)->handle(app(EventLog::class)->findById((string) $id) ?? throw new LogicException('Stažení v logu není.'));
    });
    expect(queuedPriceMorning($this->company, $queued)[1])->toBe($told);
})->with([
    'řemeslník ji upravuje' => [fn (Company $company, string $quote) => QuoteFollowUps::unsentRevision($company, $quote), OutdatedPriceNotices::CHANGED],
    'odešla nová verze' => [function (Company $company, string $quote) {
        QuoteFollowUps::unsentRevision($company, $quote);
        expect(Quotes::run($company, SendQuote::direct($quote, 3))->ok())->toBeTrue();
    }, OutdatedPriceNotices::CHANGED],
    'zákazník ji odmítl' => [fn (Company $company, string $quote) => Quotes::setState($company, $quote, Quote::DECLINED), OutdatedPriceNotices::ENDED],
]);

it('schválené opakování se starou cenou neodejde a Bára se na něj neptá znovu', function (string $attempt, string $again) {
    $queued = queuedPriceApproved($this);
    CompanyActions::run($this->company, new RunStatement("update room_messages set attempt = 2, {$attempt} where id = ?", [$queued->id]));
    QuoteFollowUps::unsentRevision($this->company, $this->quote);
    $before = count(Outbound::proposals($this->company));

    [$message, $notices] = queuedPriceMorning($this->company, $queued);

    expect($message)->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(LostSupportRecheck::NAME)
        ->and($notices)->toBe([['room', $this->room, sprintf(OutdatedPriceNotices::CHANGED, $again)]])
        ->and(Outbound::proposals($this->company))->toHaveCount($before + 1);
})->with([
    'Poslat znovu?' => ['retries_unknown = true', OutdatedQuoteNotices::AGAIN],
    'Poslat i tak?' => ['confirmed_at = created_at', ''],
]);

it('odpověď z tahu si pamatuje, jakou cenu řekla: 17 000 Kč neodejde, když nová verze je za 7 000 Kč, stejná cena v nové verzi odejde', function (int $unitPrice, OutboundStatus $status, ?string $reason) {
    $send = fn (QuoteContent $content, int $version) => expect(CompanyActions::run($this->company, new EditQuote($this->quote, $version, $content))->ok())->toBeTrue()
        ->and(Quotes::run($this->company, SendQuote::direct($this->quote, $version + 1))->ok())->toBeTrue();
    $send(queuedPriceContent(85000), 2);
    Turns::startAt(Outbound::at('2026-11-23 10:05'));
    BlindFake::knows($this->quote, 'nabídka z přípravy testu; v rozhovoru je z výsledku get_job_details');
    FakeModel::swap([ReplyTurns::call('Nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => $this->quote]]), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->room);
    [$reply] = Outbound::outgoing($this->company, $this->room);
    expect($reply->body)->toContain('Nabídka vychází na 17 000 Kč s platností do 5. prosince.');

    $send(queuedPriceContent($unitPrice), 4);
    Outbound::dispatch('2026-11-23 10:07');

    expect(Outbound::message($this->company, $reply->id))->status->toBe($status)->status_reason->toBe($reason);
})->with([
    'nová verze je levnější' => [35000, OutboundStatus::Withdrawn, LostSupportRecheck::NAME],
    'nová verze má stejnou cenu i platnost' => [85000, OutboundStatus::Sent, null],
]);

/** Stažená odpověď `$reply` podruhé jako starší zpráva „Posílám nabídku“ s odeslanou verzí nabídky `$quote`; vrátí její ID. */
function queuedPriceSentMessage(Company $company, string $quote, RoomMessage $reply): string
{
    $key = CompanyContext::run($company->id, fn (): string => QuoteSentKey::of((string) SentQuotes::latest($quote)?->id));
    $copied = implode(', ', array_diff(Schema::getColumnListing('room_messages'), ['id', 'idempotency_key', 'template', 'status_reason', 'created_at', 'provider_message_id']));
    // Čas zprávy dává databáze: zpráva s odkazem vznikla dřív než odpověď, přednost má i tak.
    Outbound::at('2026-11-23 22:00');
    CompanyActions::run($company, new RunStatement(
        "insert into room_messages (id, idempotency_key, template, status_reason, created_at, {$copied}) select gen_random_uuid(), ?, ?, ?, created_at, {$copied} from room_messages where id = ?",
        [$key, QuoteSentTemplate::NAME, QuoteStillAwaitingRecheck::NAME, $reply->id],
    ));
    Outbound::at('2026-11-24 08:05');
    $sent = CompanyContext::run($company->id, fn (): RoomMessage => RoomMessage::query()->where('idempotency_key', $key)->firstOrFail());
    expect($sent->created_at?->lt($reply->created_at))->toBeTrue();

    return $sent->id;
}

// Zakladatel 25. 12. 2026: „Nabídnout poslat původní (Doporučeno)“.
it('úprava zahozená až ráno: Bára se zeptá, jestli poslat schválenou odpověď s původní cenou, kterou zákazník nemá', function (?Closure $arrange, ?string $asks) {
    $queued = queuedPriceApproved($this);
    QuoteFollowUps::unsentRevision($this->company, $this->quote);
    queuedPriceMorning($this->company, $queued);
    $about = $arrange === null ? $queued->id : ($arrange($this, $queued) ?? $queued->id);
    $input = CompanyContext::run($this->company->id, fn (): array => app(QuoteSentMessage::class)->input(Quote::query()->findOrFail($this->quote)));
    $card = Proposals::id(Proposals::raise($this->company, 'approval', ['command' => ['type' => SendQuoteCommand::NAME, 'input' => ['quote_id' => $this->quote, 'expected_version' => 3, ...$input]]], Quotes::load($this->company, $this->quote)->job_id, subjectType: 'job'));

    Proposals::answer($this->company, Proposals::tradesman($this->company), $card, ['decision' => 'decline']);
    // Odmítnutí zahodí úpravu v jednom průchodu konzumentů, pravidlo vrácené změny čte její událost v dalším.
    while (app(EventConsumers::class)->run() > 0);
    $offers = array_values(array_filter(Outbound::proposals($this->company), fn (Proposal $proposal): bool => ($proposal->payload['command']['type'] ?? null) === ResendMessageCommand::NAME));

    if ($asks === null) {
        expect($offers)->toBe([]);

        return;
    }
    expect($offers)->toHaveCount(1)
        ->and([$offers[0]->subject_id, $offers[0]->follows_id, $offers[0]->payload['command']['input']['message_id']])->toBe([$this->room, $card, $about])
        ->and($offers[0]->payload['text'])->toBe(sprintf($asks, '7 000 Kč', 'Jan Novák, +420 777 123 456', ' s platností do 5. prosince', QUEUED_PRICE_TEXT));

    Proposals::answer($this->company, Proposals::tradesman($this->company), $offers[0]->id, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-24 08:10');

    expect(Outbound::message($this->company, $about)->status)->toBe(OutboundStatus::Sent);
})->with([
    'zákazník odpověď nemá' => [null, ReturnedQuote::REPLY],
    'řemeslník mu mezitím odpověděl sám' => [function (object $test) {
        expect(app(TradesmanMessages::class)->write(Outbound::tradesman($test->company), $test->room, 'Vyjde to na 7 000 Kč.', null, 'test:own')->ok())->toBeTrue();
    }, null],
    // Review #2447 S4: pravidlo mluví o schválené zprávě; připomenutí nabídky zahajuje Bára sama.
    'připomenutí nabídky z myšlení' => [function (object $test, RoomMessage $queued) {
        CompanyActions::run($test->company, new RunStatement('update room_messages set template = ? where id = ?', [QuoteFollowUpTemplate::NAME, $queued->id]));
    }, null],
    'odpověď, kterou řemeslník neschvaloval' => [function (object $test, RoomMessage $queued) {
        CompanyActions::run($test->company, new RunStatement('update room_messages set proposal_id = null, approved_by = null where id = ?', [$queued->id]));
    }, null],
    // Okraj: stáhla se zpráva s odkazem i odpověď s cenou; Bára se zeptá jen na zprávu s odkazem, i když je starší.
    'stáhla se i zpráva „Posílám nabídku“' => [fn (object $test, RoomMessage $queued): string => queuedPriceSentMessage($test->company, $test->quote, $queued), ReturnedQuote::QUOTE],
]);

// Zakladatel 25. 12. 2026: „Ano, jedno pravidlo v jádru zpráv (Doporučeno)“; u termínu „Potvrdit čtvrtek rovnou (Doporučeno)“.
it('co se zprávou po vrácené změně, rozhoduje modul věci: dostane ji, až zase platí, a jádro samo kartu nezakládá', function (array $columns, bool $tradesmanWrote, bool $settles, bool $answers = true) {
    $module = new class implements ReturnedMatter
    {
        /** @var list<array{string, string, string|null}> */
        public array $settled = [];

        /** Věc, jejíž změnu vrací každá událost, dokud je nastavená. */
        public ?string $returns = null;

        public bool $answers = true;

        public function name(): string
        {
            return 'settles_itself';
        }

        public function returnedBy(StoredEvent $event): ?string
        {
            return $this->returns;
        }

        public function messages(Builder $stopped, string $matterId): Builder
        {
            return $stopped->where('id', $matterId);
        }

        public function answers(RoomMessage $message): bool
        {
            return $this->answers;
        }

        public function settle(RoomMessage $message, ReturnedChange $change): void
        {
            $this->settled[] = [$message->id, $change->key, $change->followsId];
        }

        public function note(RoomMessage $message): string
        {
            return 'Odejde sama.';
        }
    };
    // Přeověření, které po vrácené změně odpovídá samo: před odesláním by zprávu drželo dál.
    $recheck = new class implements HoldsAgain
    {
        public function name(): string
        {
            return 'holds_by_itself';
        }

        public function askOnRetry(): bool
        {
            return false;
        }

        public function stillValid(RoomMessage $message): bool
        {
            return false;
        }

        public function whyNotAgain(RoomMessage $message): ?string
        {
            return null;
        }
    };
    $module->answers = $answers;
    app()->instance($module::class, $module);
    app()->tag([$module::class], RoomsServiceProvider::RETURNED_MATTERS);
    app()->instance($recheck::class, $recheck);
    app()->tag([$recheck::class], RoomsServiceProvider::RECHECKS);
    $queued = queuedPriceApproved($this);
    expect($queued->reply_to_id)->toBe($this->asked);
    // Vrácení změny přijde jako událost; `$event` je kterákoli událost firmy, modul říká, že změnu vrací.
    $returned = fn (): array => CompanyContext::run($this->company->id, function () use ($queued, $module): array {
        $event = app(EventLog::class)->latest(QuoteEdited::class, $this->quote) ?? throw new LogicException('Nabídka nemá událost úpravy.');
        $module->returns = $queued->id;
        app(ReturnedChanges::class)->handle($event);
        $module->returns = null;

        return [$event->id, app(ReturnedChanges::class)->note('settles_itself', $queued->id)];
    });
    QuoteFollowUps::unsentRevision($this->company, $this->quote);
    [, $waiting] = $returned();
    queuedPriceMorning($this->company, $queued);
    if ($tradesmanWrote) {
        expect(app(TradesmanMessages::class)->write(Outbound::tradesman($this->company), $this->room, 'Šlo by to v pátek?', null, 'test:own')->ok())->toBeTrue();
    }
    $before = count(Outbound::proposals($this->company));
    [, $changed] = $returned();
    expect(Quotes::run($this->company, new DiscardQuoteEdit($this->quote, 3))->ok())->toBeTrue();
    foreach ($columns as $column => $value) {
        CompanyActions::run($this->company, new RunStatement("update room_messages set {$column} = ? where id = ?", [$value instanceof Closure ? $value($this) : $value, $queued->id]));
    }

    [$event, $after] = $returned();

    expect([$waiting, $changed, $after])->toBe(['', '', $settles ? 'Odejde sama.' : ''])
        ->and($module->settled)->toBe($settles ? [[$queued->id, $event, null]] : [])
        ->and(Outbound::proposals($this->company))->toHaveCount($before);
})->with([
    'odpověď na dotaz' => [[], false, true],
    'odpověď na dotaz, na který mezitím odpověděl řemeslník' => [[], true, false],
    // Review #2447 B1: „Posílám nabídku“, připomínka platby i potvrzení termínu nesou `reply_to_id`, ale na dotaz neodpovídají.
    'zpráva, která na dotaz neodpovídá a po které psal řemeslník' => [[], true, true, false],
    'zpráva, o které se neví, jestli došla' => [['retries_unknown' => true], false, false],
    'zpráva stažená s otázkou „Poslat i tak?“ druhou otázku nedostane' => [['status_reason' => 'customer_wrote'], false, false],
    'dotaz, na který odpovídala, se mezitím odstěhoval do jiné místnosti' => [['reply_to_id' => fn (object $test): string => (string) Rooms::sms($test->company, '+420777999888', 'Dobrý den.')->messageId], false, false],
    'přeověření, které po vrácené změně odpovídá samo' => [['status_reason' => 'holds_by_itself'], false, true],
]);
