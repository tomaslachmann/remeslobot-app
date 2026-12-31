<?php

use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Quotes\Actions\DiscardQuoteEdit;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Events\QuoteEditDiscarded;
use App\Domain\Quotes\Messages\Outdated\OutdatedQuoteNotices;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\Rechecks\StillAwaiting\QuoteStillAwaitingRecheck;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Returned\ReturnedChanges;
use App\Domain\Rooms\Outbound\Stops\StopFacts;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Quotes;

/*
 * Vrácená změna u nabídky (ADR 0050, #47; zakladatel 25. 12. 2026: „Ano, jedno pravidlo v jádru zpráv (Doporučeno)“):
 * řemeslník večer podepíše nabídku, zpráva „Posílám nabídku“ čeká na ráno, v noci nabídku upraví a ráno se proto zpráva
 * stáhne. Když úpravu zahodí, původní nabídka zase platí, ale zákazník ji nemá: Bára se jednou zeptá, sama nepošle.
 * Skutečný commit (exekutor návrhů i pravidlo jsou konzumenti logu), skutečná fronta odchozích zpráv. „Dnes“ je pondělí
 * 23. 11. 2026, nabídka z `Quotes::content()` (7 000 Kč) platí do 5. 12. 2026, zákazník Jan Novák píše SMS.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | úprava zahozená po ranním stažení | jedna otázka navázaná na odmítnutou kartu, bez podpisu; nic neodejde samo; po „ano“ odejde tatáž zpráva |
 * | řemeslník zákazníkovi mezitím něco napsal (review #2447 B1) | ptá se stejně: „Posílám nabídku“ není odpověď na dotaz |
 * | na otázku řekl ne a zahodí další úpravu | podruhé se neptá |
 * | otázka čeká a zahodí další úpravu | pořád jedna otázka |
 * | po „ano“ nabídku zase upraví, než zpráva odejde | stará cena neodejde, Bára to řekne; po další zahozené úpravě se zeptá znovu |
 * | otázka čeká, mezitím odešla nová verze, pak „ano“ (S1) | nový pokus nevznikne a karta řekne proč |
 * | otázka čeká, nabídku upraví, řekne „ano“ a úpravu pak zahodí | „ano“ neprojde s důvodem; po zahození se Bára zeptá znovu |
 * | „ano“ v noci: „Poslat“ × „Ráno v …“ | odejde hned po okně na vrácení × počká na 8:00 |
 * | dvě vrácení téže nabídky zpracovaná naráz (S3) | jedna otázka |
 * | událost jedné firmy zpracovaná v kontextu druhé | nic nenajde, otázka vznikne jen ve firmě nabídky |
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    Proposals::registerTestModules();
    InvoiceMessages::realOutbound();
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    Outbound::at('2026-11-23 10:00');
    $this->company = Companies::create('Hájek');
    $this->quote = Quotes::create($this->company);
    $this->room = Proposals::room($this->company);
});

/** Karta „Poslat nabídku?“ k dnešní podobě nabídky. */
function returnedQuoteCard(Company $company, string $quote): string
{
    $input = CompanyContext::run($company->id, function () use ($quote): array {
        $found = Quote::query()->findOrFail($quote);

        return ['quote_id' => $found->id, 'expected_version' => $found->version, ...app(QuoteSentMessage::class)->input($found)];
    });

    return Proposals::id(Proposals::raise($company, 'approval', ['command' => ['type' => SendQuoteCommand::NAME, 'input' => $input]], Quotes::load($company, $quote)->job_id, subjectType: 'job'));
}

/** Řemeslník kartě řekne ano (s podpisem, kde ho chce) nebo ne; konzumenti doběhnou, i pravidlo vrácené změny v dalším průchodu. */
function returnedQuoteAnswer(Company $company, string $card, string $decision, bool $later = false): string
{
    $proposal = Proposals::load($company, $card);
    $signed = $decision === 'approve' && $proposal->requires_signature ? new DeviceSignature($proposal->payload_hash, Quotes::SIGNED) : null;
    Proposals::answer($company, Proposals::tradesman($company), $card, $decision === 'approve' ? SendAt::chosen($company, $card, $later) : ['decision' => $decision], $signed);
    while (app(EventConsumers::class)->run() > 0);

    return $card;
}

/** Neodeslaná úprava nabídky. */
function returnedQuoteEdit(Company $company, string $quote): void
{
    expect(Quotes::run($company, new EditQuote($quote, Quotes::load($company, $quote)->version, Quotes::content('Pokládka dlažby')))->ok())->toBeTrue();
}

/** Podpis ve 22:30, úprava ve 23:00, v 8:00 se zpráva stáhne; je 9:00. Vrátí staženou zprávu. */
function returnedQuoteStopped(Company $company, string $quote): RoomMessage
{
    Outbound::at('2026-11-23 22:30');
    returnedQuoteAnswer($company, returnedQuoteCard($company, $quote), 'approve');
    $queued = collect(InvoiceMessages::sent($company))->last();
    Outbound::at('2026-11-23 23:00');
    returnedQuoteEdit($company, $quote);
    Outbound::dispatch('2026-11-24 08:00');
    Outbound::at('2026-11-24 09:00');
    expect(Outbound::message($company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(QuoteStillAwaitingRecheck::NAME);

    return $queued;
}

/** Otázky, jestli poslat původní nabídku, od nejstarší. @return list<Proposal> */
function returnedQuoteOffers(Company $company): array
{
    return array_values(array_filter(Outbound::proposals($company), fn (Proposal $proposal): bool => ($proposal->payload['command']['type'] ?? null) === ResendMessageCommand::NAME));
}

/** Co Bára řekne po odpovědi na kartu. */
function returnedQuoteSpoken(Company $company, string $card): ?string
{
    return CompanyContext::run($company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($card)));
}

it('zahozená úprava, kvůli které zákazník nabídku nedostal: Bára se zeptá na původní, sama ji nepošle a po „ano“ odejde tatáž zpráva', function () {
    $queued = returnedQuoteStopped($this->company, $this->quote);

    $card = returnedQuoteAnswer($this->company, returnedQuoteCard($this->company, $this->quote), 'decline');
    [$offer] = returnedQuoteOffers($this->company);
    Outbound::dispatch('2026-11-24 09:05');

    expect([$offer->subject_type, $offer->subject_id, $offer->follows_id, $offer->requires_signature, $offer->outcome])->toBe(['room', $this->room, $card, false, null])
        ->and($offer->payload['text'])->toBe('Původní nabídku na 7 000 Kč (Jan Novák, +420 777 123 456) s platností do 5. prosince zákazník nedostal. Mám mu ji poslat?')
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Withdrawn);

    returnedQuoteAnswer($this->company, $offer->id, 'approve');
    Outbound::dispatch('2026-11-24 09:10');
    $sent = Outbound::message($this->company, $queued->id);

    expect($sent->status)->not->toBe(OutboundStatus::Withdrawn)->not->toBe(OutboundStatus::Queued)
        // Odejde totéž znění; Bára se jen na začátku představí, protože je to její první zpráva zákazníkovi.
        ->and($sent->body)->toEndWith($queued->body)
        ->and(returnedQuoteSpoken($this->company, $card))->toEndWith(', kterou už zákazník dostal.')
        ->and(returnedQuoteOffers($this->company))->toHaveCount(1);
});

// Review #2447 B1: „Posílám nabídku“ nese v `reply_to_id` poslední zprávu zákazníka, ale odpověď na ni není.
it('ptá se i u zákazníka, kterému řemeslník mezitím něco napsal: zpráva s nabídkou není odpověď na jeho dotaz', function () {
    $queued = returnedQuoteStopped($this->company, $this->quote);
    expect($queued->reply_to_id)->not->toBeNull();
    expect(app(TradesmanMessages::class)->write(Outbound::tradesman($this->company), $this->room, 'Ozvu se zítra.', null, 'test:own')->ok())->toBeTrue();

    returnedQuoteAnswer($this->company, returnedQuoteCard($this->company, $this->quote), 'decline');

    expect(array_map(fn (Proposal $offer): string => $offer->payload['command']['input']['message_id'], returnedQuoteOffers($this->company)))->toBe([$queued->id]);
});

it('zákazníka, který mezitím řekl „nepište mi“, se otázka netýká', function () {
    returnedQuoteStopped($this->company, $this->quote);
    $customer = CompanyContext::run($this->company->id, fn () => RoomCustomer::of($this->room));
    expect(CompanyActions::run($this->company, new SetContactRefusal($customer, true))->ok())->toBeTrue();

    returnedQuoteAnswer($this->company, returnedQuoteCard($this->company, $this->quote), 'decline');

    expect(returnedQuoteOffers($this->company))->toBe([]);
});

it('ptá se jednou: po „ne“ ani vedle čekající otázky druhá nevznikne, i když řemeslník zahodí další úpravu', function (?string $decision) {
    returnedQuoteStopped($this->company, $this->quote);
    returnedQuoteAnswer($this->company, returnedQuoteCard($this->company, $this->quote), 'decline');
    if ($decision !== null) {
        returnedQuoteAnswer($this->company, returnedQuoteOffers($this->company)[0]->id, $decision);
    }
    returnedQuoteEdit($this->company, $this->quote);

    $card = returnedQuoteAnswer($this->company, returnedQuoteCard($this->company, $this->quote), 'decline');

    expect(returnedQuoteOffers($this->company))->toHaveCount(1)
        ->and(str_ends_with((string) returnedQuoteSpoken($this->company, $card), ' Odkaz na ni zákazníkovi neodešel: zpráva byla před odesláním stažena.'))->toBe($decision !== null);
})->with(['řekl ne' => ['decline'], 'otázka ještě čeká' => [null]]);

it('po „ano“ zase upravená nabídka: stará cena neodejde, Bára to řekne a po další zahozené úpravě se zeptá znovu', function () {
    $queued = returnedQuoteStopped($this->company, $this->quote);
    returnedQuoteAnswer($this->company, returnedQuoteCard($this->company, $this->quote), 'decline');
    returnedQuoteAnswer($this->company, returnedQuoteOffers($this->company)[0]->id, 'approve');
    returnedQuoteEdit($this->company, $this->quote);

    Outbound::dispatch('2026-11-24 09:05');
    while (app(EventConsumers::class)->run() > 0);
    $notices = array_values(array_filter(Outbound::proposals($this->company), fn (Proposal $proposal): bool => $proposal->type === NoticeType::NAME));

    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(QuoteStillAwaitingRecheck::NAME)
        ->and(array_map(fn (Proposal $notice): mixed => $notice->payload['text'] ?? null, $notices))->toBe(array_fill(0, 2, sprintf(OutdatedQuoteNotices::TEXT, '')));

    returnedQuoteAnswer($this->company, returnedQuoteCard($this->company, $this->quote), 'decline');
    expect(array_map(fn (Proposal $offer): ?SettlementOutcome => $offer->outcome, returnedQuoteOffers($this->company)))->toBe([SettlementOutcome::Approved, null]);
});

// Review #2447 S1: před opravou karta řekla „je to hotové“ a zpráva se ve frontě tiše stáhla.
it('otázka, která už neplatí: po „ano“ nový pokus nevznikne a karta řekne proč', function (bool $sendsNew) {
    $queued = returnedQuoteStopped($this->company, $this->quote);
    returnedQuoteAnswer($this->company, returnedQuoteCard($this->company, $this->quote), 'decline');
    [$offer] = returnedQuoteOffers($this->company);
    returnedQuoteEdit($this->company, $this->quote);
    $edit = returnedQuoteCard($this->company, $this->quote);
    if ($sendsNew) {
        returnedQuoteAnswer($this->company, $edit, 'approve');
    }

    returnedQuoteAnswer($this->company, $offer->id, 'approve');

    expect(returnedQuoteSpoken($this->company, $offer->id))->toBe('Schváleno, ale nešlo to: '.StopFacts::why(QuoteStillAwaitingRecheck::NAME))
        ->and(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->attempt->toBe($queued->attempt);

    if (! $sendsNew) {
        // Úpravu nakonec zahodí: původní zase platí a zákazník ji pořád nemá, proto se Bára zeptá znovu.
        returnedQuoteAnswer($this->company, $edit, 'decline');
        expect(array_map(fn (Proposal $again): ?SettlementOutcome => $again->outcome, returnedQuoteOffers($this->company)))->toHaveCount(2)->{1}->toBeNull();
    }
})->with(['mezitím odešla nová verze' => [true], 'úprava čeká na odeslání' => [false]]);

it('„ano“ v noci: „hned“ pustí zprávu hned po okně na vrácení, odklad ji podrží do rána', function (bool $later, OutboundStatus $atNight) {
    $queued = returnedQuoteStopped($this->company, $this->quote);
    returnedQuoteAnswer($this->company, returnedQuoteCard($this->company, $this->quote), 'decline');
    Outbound::at('2026-11-24 22:30');

    returnedQuoteAnswer($this->company, returnedQuoteOffers($this->company)[0]->id, 'approve', $later);
    Outbound::dispatch('2026-11-24 22:40');
    $night = Outbound::message($this->company, $queued->id)->status;
    Outbound::dispatch('2026-11-25 08:00');

    expect($night === OutboundStatus::Queued)->toBe($atNight === OutboundStatus::Queued)
        ->and(Outbound::message($this->company, $queued->id)->status)->not->toBe(OutboundStatus::Queued)->not->toBe(OutboundStatus::Withdrawn);
})->with(['hned' => [false, OutboundStatus::Sent], 'odklad' => [true, OutboundStatus::Queued]]);

// Review #2447 S3: zprávu pravidlo zamkne, než rozhodne, takže druhé vrácení otázku prvního už vidí.
it('dvě vrácení téže nabídky zpracovaná naráz založí jednu otázku', function () {
    $queued = returnedQuoteStopped($this->company, $this->quote);
    // Dvě zahozené úpravy, jejichž události pravidlo ještě nečetlo.
    $events = [];
    foreach (range(1, 2) as $ignored) {
        expect(Quotes::run($this->company, new DiscardQuoteEdit($this->quote, Quotes::load($this->company, $this->quote)->version))->ok())->toBeTrue();
        $events[] = CompanyContext::run($this->company->id, fn () => app(EventLog::class)->latest(QuoteEditDiscarded::class, $this->quote)?->id);
        returnedQuoteEdit($this->company, $this->quote);
    }
    expect(Quotes::run($this->company, new DiscardQuoteEdit($this->quote, Quotes::load($this->company, $this->quote)->version))->ok())->toBeTrue();
    expect($events[0])->not->toBe($events[1]);

    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $owner->select('select id from room_messages where id = ? for update', [$queued->id]);
        $script = <<<'PHP'
            App\Support\Tenancy\CompanyContext::run($argv[1], function () use ($argv) {
                Illuminate\Support\Facades\DB::statement("set application_name = 'returned_change_test'");
                app(App\Domain\Rooms\Outbound\Returned\ReturnedChanges::class)->handle(app(App\Domain\Events\EventLog::class)->findById($argv[2]));
            });
            PHP;
        foreach ($events as $event) {
            $processes[] = AppProcess::start($script, [$this->company->id, $event]);
        }
        AppProcess::waitUntilBlocked('returned_change_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
    }

    expect(returnedQuoteOffers($this->company))->toHaveCount(1);
});

it('firmy se nevidí: událost zpracovaná v kontextu cizí firmy nic nenajde, otázka vznikne jen ve firmě nabídky', function () {
    $other = Companies::create('Dvořák');
    $queued = returnedQuoteStopped($this->company, $this->quote);
    expect(Quotes::run($this->company, new DiscardQuoteEdit($this->quote, Quotes::load($this->company, $this->quote)->version))->ok())->toBeTrue();
    $event = CompanyContext::run($this->company->id, fn () => app(EventLog::class)->latest(QuoteEditDiscarded::class, $this->quote));

    $foreign = CompanyContext::run($other->id, function () use ($event): string {
        app(ReturnedChanges::class)->handle($event);

        return app(ReturnedChanges::class)->note('quote', $this->quote);
    });

    expect($foreign)->toBe('')
        ->and(Outbound::proposals($other))->toBe([])
        ->and(returnedQuoteOffers($this->company))->toBe([]);

    while (app(EventConsumers::class)->run() > 0);

    expect(array_map(fn (Proposal $offer): array => [$offer->company_id, $offer->payload['command']['input']['message_id']], returnedQuoteOffers($this->company)))->toBe([[$this->company->id, $queued->id]])
        ->and(Outbound::proposals($other))->toBe([]);
});
