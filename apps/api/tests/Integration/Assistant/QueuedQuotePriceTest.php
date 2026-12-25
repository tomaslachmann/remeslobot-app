<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\Outdated\OutdatedPriceNotices;
use App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport\LostSupportRecheck;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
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
use App\Domain\Quotes\Messages\Outdated\OutdatedQuoteNotices;
use App\Domain\Quotes\Quote;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Returned\ReturnedMatter;
use App\Domain\Rooms\Outbound\Returned\ReturnedMessages;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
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
 * | úprava čekala a ráno ji zahodí | neodešla; po „ano“ odejde | Bára se zeptá, jestli ji poslat; když mu mezitím odpověděl sám, neptá se |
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
    expect(Proposals::answer($test->company, Proposals::tradesman($test->company), $card, ['decision' => 'approve', 'morning' => true])->ok())->toBeTrue();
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

// Zakladatel 25. 12. 2026: „Nabídnout poslat původní (Doporučeno)“.
it('úprava zahozená až ráno: Bára se zeptá, jestli poslat odpověď s původní cenou; když zákazníkovi mezitím odpověděl řemeslník sám, neptá se', function (bool $answered) {
    $queued = queuedPriceApproved($this);
    QuoteFollowUps::unsentRevision($this->company, $this->quote);
    queuedPriceMorning($this->company, $queued);
    if ($answered) {
        expect(app(TradesmanMessages::class)->write(Outbound::tradesman($this->company), $this->room, 'Vyjde to na 7 000 Kč.', null, 'test:own')->ok())->toBeTrue();
    }
    $input = CompanyContext::run($this->company->id, fn (): array => app(QuoteSentMessage::class)->input(Quote::query()->findOrFail($this->quote)));
    $card = Proposals::id(Proposals::raise($this->company, 'approval', ['command' => ['type' => SendQuoteCommand::NAME, 'input' => ['quote_id' => $this->quote, 'expected_version' => 3, ...$input]]], Quotes::load($this->company, $this->quote)->job_id, subjectType: 'job'));

    Proposals::answer($this->company, Proposals::tradesman($this->company), $card, ['decision' => 'decline']);
    app(EventConsumers::class)->run();
    $offers = array_values(array_filter(Outbound::proposals($this->company), fn (Proposal $proposal): bool => ($proposal->payload['command']['type'] ?? null) === ResendMessageCommand::NAME));

    if ($answered) {
        expect($offers)->toBe([]);

        return;
    }
    expect($offers)->toHaveCount(1)
        ->and([$offers[0]->subject_id, $offers[0]->follows_id])->toBe([$this->room, $card])
        ->and($offers[0]->payload['text'])->toBe(sprintf(ReturnedQuote::REPLY, '', 'Jan Novák, +420 777 123 456', '', QUEUED_PRICE_TEXT));

    Proposals::answer($this->company, Proposals::tradesman($this->company), $offers[0]->id, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-24 08:10');

    expect(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Sent);
})->with(['zákazník odpověď nemá' => [false], 'řemeslník mu mezitím odpověděl sám' => [true]]);

// Zakladatel 25. 12. 2026: „Ano, jedno pravidlo v jádru zpráv (Doporučeno)“; u termínu „Potvrdit čtvrtek rovnou (Doporučeno)“.
it('co se zprávou po vrácené změně, rozhoduje modul věci: dostane ji, až zase platí, a jádro samo kartu nezakládá', function (InitiatedBy $origin, bool $tradesmanWrote, bool $settles) {
    $module = new class implements ReturnedMatter
    {
        /** @var list<array{string, string}> */
        public array $settled = [];

        public function name(): string
        {
            return 'settles_itself';
        }

        public function messages(Builder $stopped, string $matterId): Builder
        {
            return $stopped->where('id', $matterId);
        }

        public function settle(RoomMessage $message, string $matterId, Actor $actor, string $key, ?string $followsId): void
        {
            $this->settled[] = [$message->id, $key];
        }

        public function note(RoomMessage $message): string
        {
            return ' Odejde sama.';
        }
    };
    app()->instance($module::class, $module);
    app()->tag([$module::class], RoomsServiceProvider::RETURNED_MATTERS);
    $queued = queuedPriceApproved($this);
    // I zahajovaná zpráva (potvrzení termínu) nese v `reply_to_id` poslední zprávu zákazníka.
    expect($queued->reply_to_id)->toBe($this->asked);
    CompanyActions::run($this->company, new RunStatement('update room_messages set initiated_by = ? where id = ?', [$origin->value, $queued->id]));
    $returned = fn (string $key): string => CompanyContext::run($this->company->id, function () use ($queued, $key): string {
        $messages = app(ReturnedMessages::class);
        $messages->settle('settles_itself', $queued->id, Actor::assistant($this->company->id), $key);

        return $messages->note('settles_itself', $queued->id);
    });
    QuoteFollowUps::unsentRevision($this->company, $this->quote);
    $waiting = $returned('čeká ve frontě');
    queuedPriceMorning($this->company, $queued);
    if ($tradesmanWrote) {
        expect(app(TradesmanMessages::class)->write(Outbound::tradesman($this->company), $this->room, 'Šlo by to v pátek?', null, 'test:own')->ok())->toBeTrue();
    }
    $before = count(Outbound::proposals($this->company));
    $changed = $returned('změna pořád platí');
    expect(Quotes::run($this->company, new DiscardQuoteEdit($this->quote, 3))->ok())->toBeTrue();

    expect([$waiting, $changed, $returned('změna se vrátila')])->toBe(['', '', $settles ? ' Odejde sama.' : ''])
        ->and($module->settled)->toBe($settles ? [[$queued->id, 'změna se vrátila']] : [])
        ->and(Outbound::proposals($this->company))->toHaveCount($before);
})->with([
    'odpověď na dotaz' => [InitiatedBy::Reply, false, true],
    'odpověď na dotaz, na který mezitím odpověděl řemeslník' => [InitiatedBy::Reply, true, false],
    'zahajovaná zpráva, po které psal řemeslník' => [InitiatedBy::Assistant, true, true],
]);
