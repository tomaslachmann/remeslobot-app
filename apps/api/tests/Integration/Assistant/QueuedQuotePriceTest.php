<?php

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\Outdated\OutdatedPriceNotices;
use App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport\LostSupportRecheck;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Quotes\Actions\DiscardQuoteEdit;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Messages\Outdated\OutdatedQuoteNotices;
use App\Domain\Quotes\Quote;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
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
 * „Neposlat a říct Vám to (Doporučeno)“, stejně u „Poslat znovu?“ a „Poslat i tak?“. Podklad je tvrzení uložené u zprávy
 * a dnešní stav nabídky, ne text. Zákazník se ptal SMS, nabídka je na 7 000 Kč do 5. 12. 2026; řemeslník odpověď schválil
 * v pondělí 23. 11. ve 22:30 na „Ráno v 8:00“.
 *
 * | Co se do rána stane s nabídkou | Zpráva | Řemeslník |
 * |---|---|---|
 * | nic, nebo úprava, kterou zahodil, nebo ji zákazník přijal | odejde | nic |
 * | úprava čeká na odeslání, nebo už nová verze odešla | neodejde | dozví se, že se nabídka změnila |
 * | zákazník ji odmítl | neodejde | dozví se, že nabídka neplatí |
 * | úprava čeká a jde o opakovaný pokus | neodejde, na „Poslat i tak?“ se neptá | „znovu“ jen když se neví, jestli došel první |
 */

uses(CleanDatabase::class);

const QUEUED_PRICE_TEXT = 'Nabídka vychází na 7 000 Kč s platností do 5. prosince.';

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    Proposals::registerTestModules();
    InvoiceMessages::realOutbound();
    FixedTurnOrigins::allow(InitiatedBy::Reply);
    Outbound::at('2026-11-23 10:00');
    $this->company = Companies::create('Hájek');
    $this->quote = Quotes::create($this->company);
    expect(Quotes::run($this->company, SendQuote::direct($this->quote, 1))->ok())->toBeTrue();
    $asked = Rooms::sms($this->company, '+420777123456', 'Dobrý den, na kolik ta nabídka vychází?');
    $this->room = (string) $asked->roomId;

    Outbound::at('2026-11-23 22:30');
    $card = Proposals::approval($this->company, $this->room, ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply_to_input_id' => $asked->messageId,
        'reply' => ['text' => QUEUED_PRICE_TEXT, 'draft' => 'Nabídka vychází na {claim:1}.', 'claims' => [['kind' => 'quote', 'quote_id' => $this->quote]]],
    ]]);
    expect(Proposals::answer($this->company, Proposals::tradesman($this->company), $card, ['decision' => 'approve', 'morning' => true])->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    [$this->queued] = Outbound::outgoing($this->company, $this->room);
    expect($this->queued)->body->toBe(QUEUED_PRICE_TEXT)->status->toBe(OutboundStatus::Queued);
    Outbound::at('2026-11-23 23:00');
});

/** Ráno v 8:00: zpráva po převzetí a co Bára řekla řemeslníkovi (nad čím, text). @return array{RoomMessage, list<array{string, string, mixed}>} */
function queuedPriceMorning(Company $company, RoomMessage $queued): array
{
    Outbound::dispatch('2026-11-24 08:00');
    app(EventConsumers::class)->run();
    $notices = array_filter(Outbound::proposals($company), fn (Proposal $proposal): bool => $proposal->type === NoticeType::NAME);

    return [Outbound::message($company, $queued->id), array_values(array_map(fn (Proposal $notice): array => [$notice->subject_type, $notice->subject_id, $notice->payload['text'] ?? null], $notices))];
}

it('cena, která ráno pořád platí: schválená odpověď odejde a řemeslníkovi se nic neříká', function (Closure $overnight) {
    $overnight($this->company, $this->quote);

    [$message, $notices] = queuedPriceMorning($this->company, $this->queued);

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
    $overnight($this->company, $this->quote);

    [$message, $notices] = queuedPriceMorning($this->company, $this->queued);

    expect($message)->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(LostSupportRecheck::NAME)
        ->and($notices)->toBe($told = [['room', $this->room, sprintf($text, '')]])
        ->and(Outbound::outgoing($this->company, $this->room))->toHaveCount(1);

    // Konzument tutéž událost zpracuje znovu, jako po pádu před posunem, a nabídka mezitím skončila: text by byl jiný.
    Quotes::setState($this->company, $this->quote, Quote::DECLINED);
    CompanyContext::run($this->company->id, function () {
        $id = DB::table('domain_events')->where('type', 'room.message_status_changed')->where('aggregate_id', $this->queued->id)->orderByDesc('seq')->value('id');
        app(OutdatedPriceNotices::class)->handle(app(EventLog::class)->findById((string) $id) ?? throw new LogicException('Stažení v logu není.'));
    });
    expect(queuedPriceMorning($this->company, $this->queued)[1])->toBe($told);
})->with([
    'řemeslník ji upravuje' => [fn (Company $company, string $quote) => QuoteFollowUps::unsentRevision($company, $quote), OutdatedPriceNotices::CHANGED],
    'odešla nová verze' => [function (Company $company, string $quote) {
        QuoteFollowUps::unsentRevision($company, $quote);
        expect(Quotes::run($company, SendQuote::direct($quote, 3))->ok())->toBeTrue();
    }, OutdatedPriceNotices::CHANGED],
    'zákazník ji odmítl' => [fn (Company $company, string $quote) => Quotes::setState($company, $quote, Quote::DECLINED), OutdatedPriceNotices::ENDED],
]);

it('schválené opakování se starou cenou neodejde a Bára se na něj neptá znovu', function (string $attempt, string $again) {
    CompanyActions::run($this->company, new RunStatement("update room_messages set attempt = 2, {$attempt} where id = ?", [$this->queued->id]));
    QuoteFollowUps::unsentRevision($this->company, $this->quote);
    $before = count(Outbound::proposals($this->company));

    [$message, $notices] = queuedPriceMorning($this->company, $this->queued);

    expect($message)->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(LostSupportRecheck::NAME)
        ->and($notices)->toBe([['room', $this->room, sprintf(OutdatedPriceNotices::CHANGED, $again)]])
        ->and(Outbound::proposals($this->company))->toHaveCount($before + 1);
})->with([
    'Poslat znovu?' => ['retries_unknown = true', OutdatedQuoteNotices::AGAIN],
    'Poslat i tak?' => ['confirmed_at = created_at', ''],
]);
