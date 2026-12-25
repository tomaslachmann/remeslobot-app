<?php

use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\RenameJob;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\Returned\ReturnedQuote;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Commands\WithdrawQuote\WithdrawQuoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\DiscardQuoteEdit;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\JobStatus\DeclineQuotesOfLostJob;
use App\Domain\Quotes\Messages\Outdated\OutdatedQuoteNotices;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\Rechecks\StillAwaiting\QuoteStillAwaitingRecheck;
use App\Domain\Rooms\Channels\Storefront\StorefrontMessages;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Quotes;

/*
 * Zpráva zákazníkovi s odkazem na nabídku (#1530): souhlas s kartou „Poslat nabídku?“ (#1531) verzi odešle
 * a `QuoteSentMessage` pak pošle šablonu `quote_sent` s odkazem do portálu tutéž cestou jako faktura (`PortalMessages`,
 * `InvoiceSendTest`). Exekutor návrhů je konzument logu, proto se skutečným commitem; fronta odchozích zpráv skutečná,
 * bez rozeslání jobem. „Dnes“ je pondělí 23. 11. 2026 10:00, nabídka z `Quotes::content()` (7 000 Kč) platí do
 * soboty 5. 12. 2026; zákazník Jan Novák píše SMS z 777 123 456. Karta vzniká na zakázce nabídky.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník se SMS | karta říká „… zákazníkovi SMS?“; souhlas verzi odešle a pošle SMS šablonou `quote_sent` s částkou nabídky, původ `tradesman`, platnost z verze, odkaz do portálu zakázky pro jejího zákazníka; věta souhlasu „Odkaz na ni odchází zákazníkovi SMS.“ |
 * | zákazník z výlohy | zpráva s odkazem v místnosti výlohy |
 * | zákazník, který ještě nenapsal (jen zapsaný telefon) | zpráva odejde na zapsaný kontakt, místnost se založí |
 * | zákazník odmítl kontakt před kartou / po vzniku karty | verze odeslaná, nic neodejde, odkaz se nevydá; věta souhlasu řekne proč |
 * | zákazník kontakt má, ale teď na něj psát nejde (#2035) | karta bez kanálu s `preview.unsent` `unreachable` („… Odkaz na ni zákazníkovi teď nemám kudy poslat, i když kontakt má.“); verze odeslaná, nic neodejde; věta souhlasu „Odkaz na ni zákazníkovi neodešel: kontakt má, ale teď na něj poslat nejde.“ |
 * | druhé odeslání (nová verze) | nová zpráva s novým odkazem pod klíčem nové verze, starý odkaz platí dál |
 * | odkaz otevře jiná firma | adresu nesloží, nic nevidí |
 * | exekutor odpověď zpracuje znovu | druhou zprávu ani odkaz nevydá |
 * | podpis v noci | verze odeslaná hned, zpráva počká na ráno; věta řekne kdy |
 * | podpis v noci posledního dne platnosti | zpráva platí do konce dne, ráno se stáhne (`past_valid_until`), věta řekne, že odkaz neodešel |
 * | podpis v noci, pak řemeslník nabídku stáhne (#1541) | zpráva čekající na ráno se stáhne (`quote_withdrawn`), ráno zákazníkovi nic neodejde |
 * | podpis v noci, pak řemeslník nabídku upraví a novou verzi nepošle | ráno se zpráva stáhne (`quote_not_awaiting`) a Bára řemeslníkovi u zakázky řekne, že zpráva odejde až s novou verzí |
 * | totéž při opakování zprávy, o které se neví, jestli došla | nic neodejde a Bára řekne, že původní neodešla znovu |
 * | podpis v noci, zákazník do rána nabídku přijme | zpráva neodejde a nic se neříká |
 * | karta k odeslání úpravy odmítnutá | „kterou už zákazník dostal“ jen když zpráva odešla; stažená nebo čekající řekne svůj stav; když se neví, jestli došla, o odkazu se nic netvrdí |
 * | totéž, když se ranní zpráva kvůli úpravě stáhla | Bára se jednou zeptá, jestli poslat původní; sama nic nepošle, po „ano“ odejde tatáž zpráva |
 * | po „ano“ řemeslník nabídku upraví, než zpráva odejde | stará cena neodejde, Bára to řekne a po další zahozené úpravě se zeptá znovu |
 * | totéž u zákazníka, který mezitím řekl „nepište mi“ | nezeptá se |
 * | podpis v noci, úprava, kterou řemeslník do rána zahodil | zpráva ráno odejde |
 * | podpis v noci, pak řemeslník pošle novou verzi | ráno odejde jen zpráva s novou cenou, o staré se nic neříká |
 * | podpis v noci, pak je zakázka ztracená (#1534) | nabídka odmítnutá, zpráva čekající na ráno se stáhne (`quote_job_lost`) |
 * | podpis v noci, pak výmaz zákazníka (#296) | nabídka odmítnutá, zpráva čekající na ráno se stáhne, ráno nic neodejde |
 * | zakázka přejmenovaná mezi kartou a souhlasem (#2004) | zpráva řekne název z karty, který řemeslník schválil, ne nový |
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    Proposals::registerTestModules();
    InvoiceMessages::realOutbound();
    // Exekutor návrhů si ověřovač podpisů vezme při prvním použití, proto falešný hned na začátku.
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    Outbound::at('2026-11-23 10:00');
    $this->company = Companies::create('Hájek');
    $this->quote = Quotes::create($this->company);
    $this->room = Proposals::room($this->company);
    $this->customer = fn (?string $quote = null): string => CompanyContext::run($this->company->id, fn () => JobCustomer::of(Quotes::load($this->company, $quote ?? $this->quote)->job_id));
    // Vstup karty, jak ho skládá založení karty: nabídka, verze a výchozí kanál zákazníka.
    $this->input = fn (?string $quote = null): array => CompanyContext::run($this->company->id, function () use ($quote) {
        $found = Quote::query()->findOrFail($quote ?? $this->quote);

        return ['quote_id' => $found->id, 'expected_version' => $found->version, ...app(QuoteSentMessage::class)->input($found)];
    });
    $this->card = fn (?string $quote = null, ?array $input = null): string => Proposals::id(Proposals::raise($this->company, 'approval', ['command' => ['type' => SendQuoteCommand::NAME, 'input' => $input ?? ($this->input)($quote)]], Quotes::load($this->company, $quote ?? $this->quote)->job_id, subjectType: 'job'));
    $this->approve = function (string $proposal): void {
        $hash = Proposals::load($this->company, $proposal)->payload_hash;
        Proposals::answer($this->company, Proposals::tradesman($this->company), $proposal, ['decision' => 'approve'], new DeviceSignature($hash, Quotes::SIGNED));
        app(EventConsumers::class)->run();
    };
    $this->spoken = fn (string $proposal): ?string => CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($proposal)));
    $this->url = fn (RoomMessage $message, ?Company $company = null): ?string => app(PortalLinks::class)->messageUrl(($company ?? $this->company)->id, (string) $message->link_ref, $message->room_id);
    $this->link = fn (RoomMessage $message) => app(PortalLinks::class)->open(Str::afterLast((string) ($this->url)($message), '/p/'));
    // Podpis ve 22:30, zpráva čeká na ráno; pak se nabídka ve 23:00 upraví (verze agregátu je potom 3).
    $this->editedOvernight = function (): RoomMessage {
        Outbound::at('2026-11-23 22:30');
        ($this->approve)(($this->card)());
        [$queued] = InvoiceMessages::sent($this->company);
        Outbound::at('2026-11-23 23:00');
        expect(Quotes::run($this->company, new EditQuote($this->quote, 2, Quotes::content('Pokládka dlažby')))->ok())->toBeTrue();

        return $queued;
    };
    // Co Bára řekla řemeslníkovi (`notice`): nad čím a s jakým textem.
    $this->notices = function (): array {
        app(EventConsumers::class)->run();

        return array_values(array_map(fn (Proposal $notice): array => [$notice->subject_type, $notice->subject_id, $notice->payload['text'] ?? null],
            array_filter(Outbound::proposals($this->company), fn (Proposal $proposal): bool => $proposal->type === NoticeType::NAME)));
    };
    // Neodeslaná úprava nabídky; `decline` řekne ne kartě (bez ní nové „Poslat nabídku?“) a vrátí ji.
    $this->edit = fn () => expect(Quotes::run($this->company, new EditQuote($this->quote, Quotes::load($this->company, $this->quote)->version, Quotes::content('Pokládka dlažby')))->ok())->toBeTrue();
    $this->decline = function (?string $card = null): string {
        Proposals::answer($this->company, Proposals::tradesman($this->company), $card ??= ($this->card)(), ['decision' => 'decline']);
        app(EventConsumers::class)->run();

        return $card;
    };
    // Otázky, jestli poslat původní nabídku, od nejstarší.
    $this->offers = fn (): array => array_values(array_filter(Outbound::proposals($this->company), fn (Proposal $proposal): bool => ($proposal->payload['command']['type'] ?? null) === ResendMessageCommand::NAME));
    $this->said = 'na 7 000 Kč (Jan Novák, +420 777 123 456)';
    $this->sentAs = "Schváleno, je to hotové. Nabídka {$this->said} je odeslaná s platností do 5. prosince.";
});

it('souhlas verzi odešle a zákazníkovi pošle SMS s platností nabídky a odkazem do portálu zakázky', function () {
    $proposal = ($this->card)();

    expect(Proposals::load($this->company, $proposal)->payload['text'] ?? null)->toBe("Poslat nabídku {$this->said} s platností do 5. prosince zákazníkovi SMS?");

    ($this->approve)($proposal);
    [$message] = InvoiceMessages::sent($this->company);
    $link = ($this->link)($message);
    $revision = Quotes::revision($this->company, $this->quote);

    expect($revision->sent_at)->not->toBeNull()
        ->and([$message->room_id, $message->channel, $message->initiated_by, $message->template, $message->link_kind])->toBe([$this->room, 'sms', InitiatedBy::Tradesman, QuoteSentTemplate::NAME, PortalMessageLink::NAME])
        ->and($message->body)->toBe('Posílám vám nabídku k zakázce „Koupelna Nováková“ na 7 000 Kč, platí do 5. prosince. Najdete ji tady a můžete ji tam rovnou přijmout: [odkaz do portálu]')
        ->and($message->idempotency_key)->toBe("quote:{$revision->id}:sent_message")
        // Platnost zprávy: konec posledního dne platnosti v pásmu firmy (půlnoc na 6. 12. SEČ).
        ->and(Outbound::zulu($message->valid_until))->toBe('2026-12-05 23:00')
        ->and([$link?->job_id, $link?->person_id])->toBe([Quotes::load($this->company, $this->quote)->job_id, ($this->customer)()])
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(($this->spoken)($proposal))->toBe($this->sentAs.' Odkaz na ni odchází zákazníkovi SMS.');
});

it('zákazník z výlohy dostane zprávu s odkazem v místnosti výlohy', function () {
    $room = (string) app(StorefrontMessages::class)->receive($this->company->id, 'relace-1', 'Dobrý den, pošlete mi nabídku na podlahu.')->roomId;
    $person = (string) CompanyContext::run($this->company->id, fn () => RoomCustomer::of($room));
    $quote = (string) CompanyActions::run($this->company, new CreateQuote(Jobs::create($this->company, $person), Quotes::content()))->data['quote_id'];

    ($this->approve)(($this->card)($quote));
    [$message] = InvoiceMessages::sent($this->company);

    expect([$message->room_id, $message->channel, $message->template])->toBe([$room, 'storefront', QuoteSentTemplate::NAME])
        ->and(($this->url)($message))->toBeString();
});

it('zákazník, který ještě nenapsal, dostane zprávu na zapsaný kontakt', function () {
    $quote = Quotes::create($this->company, '777123457');

    ($this->approve)(($this->card)($quote));
    [$message] = InvoiceMessages::sent($this->company);

    expect($message->channel)->toBe('sms')
        ->and($message->room_id)->not->toBe($this->room)
        ->and(CompanyContext::run($this->company->id, fn () => RoomCustomer::of($message->room_id)))->toBe(($this->customer)($quote))
        ->and(($this->link)($message)?->person_id)->toBe(($this->customer)($quote));
});

it('zákazník řekl „nepište mi“: verze je odeslaná, odkaz neodejde a věta souhlasu řekne proč', function (bool $beforeCard, ?string $text) {
    $refuse = fn () => expect(CompanyActions::run($this->company, new SetContactRefusal(($this->customer)(), true))->ok())->toBeTrue();
    if ($beforeCard) {
        $refuse();
    }
    $proposal = ($this->card)();
    if (! $beforeCard) {
        $refuse();
    }

    ($this->approve)($proposal);

    expect(Proposals::load($this->company, $proposal)->payload['text'] ?? null)->toBe($text ?? "Poslat nabídku {$this->said} s platností do 5. prosince zákazníkovi SMS?")
        ->and(Quotes::revision($this->company, $this->quote)->sent_at)->not->toBeNull()
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe($this->sentAs.' Odkaz na ni zákazníkovi neodešel: řekl, ať mu nepíšeme.');
})->with([
    'před kartou' => [true, 'Poslat nabídku na 7 000 Kč (Jan Novák, +420 777 123 456) s platností do 5. prosince? Zákazník řekl, ať mu nepíšeme, takže mu odkaz na ni nepošlu.'],
    'po vzniku karty' => [false, null],
]);

it('zákazník kontakt má, ale teď na něj psát nejde: karta ani věta souhlasu neřeknou „nemá kontakt“ (#2035)', function () {
    $quote = Quotes::create($this->company, '777123457');
    $customer = ($this->customer)($quote);
    CompanyActions::run($this->company, new RunStatement('delete from person_identifiers where person_id = ?', [$customer]));
    // Kontakt, který o sobě zákazník uvedl sám: zapsaný je, ale nic na něj nechodí.
    CompanyActions::run($this->company, new RunStatement('update persons set unverified_contacts = ? where id = ?', ['{"phone":"+420777000111"}', $customer]));
    $proposal = ($this->card)($quote);
    $raised = Proposals::load($this->company, $proposal);

    ($this->approve)($proposal);

    expect([$raised->payload['command']['input']['channel'], $raised->payload['command']['input']['preview']['unsent']])->toBe([null, 'unreachable'])
        ->and($raised->payload['text'] ?? null)->toEndWith(' s platností do 5. prosince? Odkaz na ni zákazníkovi teď nemám kudy poslat, i když kontakt má.')
        ->and(Quotes::revision($this->company, $quote)->sent_at)->not->toBeNull()
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toEndWith(' je odeslaná s platností do 5. prosince. Odkaz na ni zákazníkovi neodešel: kontakt má, ale teď na něj poslat nejde.');
});

it('druhé odeslání nové verze vydá nový odkaz pod klíčem nové verze a starý platí dál', function () {
    ($this->approve)(($this->card)());
    $first = Quotes::revision($this->company, $this->quote)->id;
    expect(Quotes::run($this->company, new EditQuote($this->quote, 2, Quotes::content('Pokládka dlažby')))->ok())->toBeTrue();

    ($this->approve)(($this->card)());
    $messages = InvoiceMessages::sent($this->company);
    $second = Quotes::revision($this->company, $this->quote)->id;

    expect(count($messages))->toBe(2)
        ->and(array_map(fn (RoomMessage $message) => $message->idempotency_key, $messages))->toBe(["quote:{$first}:sent_message", "quote:{$second}:sent_message"])
        ->and(InvoiceMessages::portalLinks($this->company))->toBe(2)
        ->and($messages[0]->link_ref)->not->toBe($messages[1]->link_ref)
        ->and(array_map(fn (RoomMessage $message) => ($this->link)($message)?->job_id, $messages))
        ->toBe(array_fill(0, 2, Quotes::load($this->company, $this->quote)->job_id));
});

it('odkaz jiná firma nesloží', function () {
    ($this->approve)(($this->card)());
    [$message] = InvoiceMessages::sent($this->company);

    expect(($this->url)($message, Companies::create('Cizí')))->toBeNull();
});

it('exekutor odpověď zpracuje znovu: druhou zprávu ani odkaz nevydá', function () {
    ($this->approve)(($this->card)());

    InvoiceMessages::reexecute($this->company);

    expect([count(InvoiceMessages::sent($this->company)), InvoiceMessages::portalLinks($this->company)])->toBe([1, 1]);
});

it('podpis v noci verzi odešle hned a zpráva s odkazem počká na ráno', function () {
    Outbound::at('2026-11-23 23:00');
    $proposal = ($this->card)();

    ($this->approve)($proposal);
    [$message] = InvoiceMessages::sent($this->company);

    expect(Quotes::revision($this->company, $this->quote)->sent_at)->not->toBeNull()
        ->and($message->held_until?->setTimezone('Europe/Prague')->format('Y-m-d H:i'))->toBe('2026-11-24 08:00')
        ->and(($this->spoken)($proposal))->toBe($this->sentAs.' Odkaz na ni odejde zákazníkovi SMS v úterý 24. listopadu v 8:00.');
});

it('podpis v noci posledního dne platnosti: zpráva po konci platnosti neodejde a věta to řekne', function () {
    Outbound::at('2026-12-05 22:30');
    $proposal = ($this->card)();
    ($this->approve)($proposal);
    [$queued] = InvoiceMessages::sent($this->company);

    Outbound::dispatch('2026-12-07 08:00');

    expect(Outbound::zulu($queued->valid_until))->toBe('2026-12-05 23:00')
        ->and(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::PAST_VALID_UNTIL)
        ->and(($this->spoken)($proposal))->toBe($this->sentAs.' Odkaz na ni zákazníkovi neodešel: zpráva byla před odesláním stažena.');
});

it('zpráva řekne název zakázky z karty, i když se zakázka mezi kartou a souhlasem přejmenovala', function () {
    $proposal = ($this->card)();
    $job = CompanyContext::run($this->company->id, fn () => Job::query()->findOrFail(Quotes::load($this->company, $this->quote)->job_id));
    CompanyActions::run($this->company, new RenameJob($job->id, 'Podlaha v obýváku', $job->version));

    ($this->approve)($proposal);
    [$message] = InvoiceMessages::sent($this->company);

    expect(Proposals::load($this->company, $proposal)->payload['command']['input']['preview']['job_title'] ?? null)->toBe('Koupelna Nováková')
        ->and($message->body)->toStartWith('Posílám vám nabídku k zakázce „Koupelna Nováková“ na 7 000 Kč, platí do 5. prosince.');
});

it('podpis v noci a pak stažení nabídky: zpráva čekající na ráno se stáhne a zákazníkovi nic neodejde', function () {
    Outbound::at('2026-11-23 22:30');
    ($this->approve)(($this->card)());
    [$queued] = InvoiceMessages::sent($this->company);
    Outbound::at('2026-11-23 23:00');
    $input = ['quote_id' => $this->quote, 'expected_version' => Quotes::load($this->company, $this->quote)->version];
    $withdraw = Proposals::id(Proposals::raise($this->company, 'approval', ['command' => ['type' => WithdrawQuoteCommand::NAME, 'input' => $input]], Quotes::load($this->company, $this->quote)->job_id, subjectType: 'job'));
    Proposals::answer($this->company, Proposals::tradesman($this->company), $withdraw, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    Outbound::dispatch('2026-11-24 08:00');

    expect(Quotes::load($this->company, $this->quote)->state)->toBe(Quote::WITHDRAWN)
        ->and(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(WithdrawQuote::MESSAGE_WITHDRAWN);
});

// Zakladatel 25. 12. 2026: „Stáhnout, Bára řemeslníkovi řekne (Doporučeno)“.
it('podpis v noci a pak neodeslaná úprava: ráno stará cena neodejde a Bára to řemeslníkovi řekne jednou', function () {
    $queued = ($this->editedOvernight)();
    expect(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Queued);

    Outbound::dispatch('2026-11-24 08:00');

    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(QuoteStillAwaitingRecheck::NAME)
        ->and(($this->notices)())->toBe($told = [['job', Quotes::load($this->company, $this->quote)->job_id, sprintf(OutdatedQuoteNotices::TEXT, '')]])
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1);

    // Konzument tutéž událost zpracuje znovu, jako po pádu před posunem.
    CompanyContext::run($this->company->id, function () use ($queued) {
        $id = DB::table('domain_events')->where('type', 'room.message_status_changed')->where('aggregate_id', $queued->id)->orderByDesc('seq')->value('id');
        app(OutdatedQuoteNotices::class)->handle(app(EventLog::class)->findById((string) $id) ?? throw new LogicException('Stažení v logu není.'));
    });
    expect(($this->notices)())->toBe($told);
});

it('opakování zprávy, o které se neví, jestli došla: stará cena neodejde a Bára netvrdí, že nedošla ani poprvé', function () {
    $queued = ($this->editedOvernight)();
    CompanyActions::run($this->company, new RunStatement('update room_messages set attempt = 2, retries_unknown = true where id = ?', [$queued->id]));

    Outbound::dispatch('2026-11-24 08:00');

    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(QuoteStillAwaitingRecheck::NAME)
        ->and(array_column(($this->notices)(), 2))->toBe([sprintf(OutdatedQuoteNotices::TEXT, OutdatedQuoteNotices::AGAIN)]);
});

it('podpis v noci a do rána přijatá nabídka: zpráva neodejde a řemeslníkovi se nic neříká', function () {
    Outbound::at('2026-11-23 22:30');
    ($this->approve)(($this->card)());
    [$queued] = InvoiceMessages::sent($this->company);
    Quotes::setState($this->company, $this->quote, Quote::ACCEPTED);

    Outbound::dispatch('2026-11-24 08:00');

    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(QuoteStillAwaitingRecheck::NAME)
        ->and(($this->notices)())->toBe([]);
});

it('odmítnutá karta s úpravou: Bára řekne, že zákazník původní nabídku dostal, jen když mu zpráva odešla', function (Closure $before, string $ending, int $offers = 0) {
    $before($this);
    $card = ($this->decline)();

    expect(($this->spoken)($card))->toBe("Nechci to. Úprava nabídky, která ještě neodešla, je zahozená. Zůstává nabídka {$this->said} s platností do 5. prosince{$ending}")
        // Poslat původní Bára nabídne, jen když ji zákazník určitě nemá a sama už neodejde.
        ->and(($this->offers)())->toHaveCount($offers);
})->with([
    'zpráva odešla' => [function (object $test) {
        ($test->approve)(($test->card)());
        Outbound::dispatch('2026-11-23 10:05');
        expect(Quotes::run($test->company, new EditQuote($test->quote, 2, Quotes::content('Pokládka dlažby')))->ok())->toBeTrue();
    }, ', kterou už zákazník dostal.'],
    'ranní zpráva se stáhla' => [function (object $test) {
        ($test->editedOvernight)();
        Outbound::dispatch('2026-11-24 08:00');
    }, '. Odkaz na ni zákazníkovi neodešel: zpráva byla před odesláním stažena.'.ReturnedQuote::NOTE, 1],
    'ranní zpráva se stáhla a zákazník řekl „nepište mi“' => [function (object $test) {
        ($test->editedOvernight)();
        Outbound::dispatch('2026-11-24 08:00');
        expect(CompanyActions::run($test->company, new SetContactRefusal(($test->customer)(), true))->ok())->toBeTrue();
    }, '. Odkaz na ni zákazníkovi neodešel: zpráva byla před odesláním stažena.'],
    'zpráva ještě čeká na ráno' => [fn (object $test) => ($test->editedOvernight)(), '. Odkaz na ni odejde zákazníkovi SMS v úterý 24. listopadu v 8:00.'],
    'neví se, jestli zpráva došla' => [function (object $test) {
        $queued = ($test->editedOvernight)();
        CompanyActions::run($test->company, new RunStatement("update room_messages set status = 'unknown' where id = ?", [$queued->id]));
    }, '.'],
    'stáhl se opakovaný pokus, o prvním se neví, jestli došel' => [function (object $test) {
        $queued = ($test->editedOvernight)();
        CompanyActions::run($test->company, new RunStatement('update room_messages set attempt = 2, retries_unknown = true where id = ?', [$queued->id]));
        Outbound::dispatch('2026-11-24 08:00');
    }, '.'],
]);

// Zakladatel 25. 12. 2026: „Nabídnout poslat původní (Doporučeno)“.
it('zahozená úprava, kvůli které zákazník nabídku nedostal: Bára se zeptá na původní, sama ji nepošle a po „ano“ odejde tatáž zpráva', function () {
    $queued = ($this->editedOvernight)();
    Outbound::dispatch('2026-11-24 08:00');
    Outbound::at('2026-11-24 09:00');

    $card = ($this->decline)();
    [$offer] = ($this->offers)();
    Outbound::dispatch('2026-11-24 09:05');

    expect([$offer->subject_type, $offer->subject_id, $offer->follows_id, $offer->requires_signature, $offer->outcome])->toBe(['room', $this->room, $card, false, null])
        ->and($offer->payload['text'])->toBe("Původní nabídku {$this->said} s platností do 5. prosince zákazník nedostal. Mám mu ji poslat?")
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Withdrawn);

    Proposals::answer($this->company, Proposals::tradesman($this->company), $offer->id, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-24 09:10');
    $messages = InvoiceMessages::sent($this->company);

    expect($messages)->toHaveCount(1)
        ->and($messages[0]->id)->toBe($queued->id)
        ->and($messages[0]->status)->not->toBe(OutboundStatus::Withdrawn)->not->toBe(OutboundStatus::Queued)
        // Odejde totéž znění; Bára se jen na začátku představí, protože je to její první zpráva zákazníkovi.
        ->and($messages[0]->body)->toEndWith($queued->body)
        ->and(($this->spoken)($card))->toEndWith(', kterou už zákazník dostal.')
        ->and(($this->offers)())->toHaveCount(1);
});

it('na původní nabídku se Bára po „ne“ neptá znovu, ani když řemeslník zahodí další úpravu', function () {
    ($this->editedOvernight)();
    Outbound::dispatch('2026-11-24 08:00');
    ($this->decline)();
    ($this->decline)(($this->offers)()[0]->id);
    ($this->edit)();

    $card = ($this->decline)();

    expect(($this->offers)())->toHaveCount(1)
        ->and(($this->spoken)($card))->toEndWith(' s platností do 5. prosince. Odkaz na ni zákazníkovi neodešel: zpráva byla před odesláním stažena.');
});

it('po „ano“ zase upravená nabídka: stará cena neodejde, Bára to řekne a po další zahozené úpravě se zeptá znovu', function () {
    $queued = ($this->editedOvernight)();
    Outbound::dispatch('2026-11-24 08:00');
    expect(($this->notices)())->toHaveCount(1);
    Outbound::at('2026-11-24 09:00');
    ($this->decline)();
    Proposals::answer($this->company, Proposals::tradesman($this->company), ($this->offers)()[0]->id, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    ($this->edit)();

    Outbound::dispatch('2026-11-24 09:05');

    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(QuoteStillAwaitingRecheck::NAME)
        ->and(array_column(($this->notices)(), 2))->toBe(array_fill(0, 2, sprintf(OutdatedQuoteNotices::TEXT, '')));

    ($this->decline)();
    expect(array_map(fn (Proposal $offer): ?SettlementOutcome => $offer->outcome, ($this->offers)()))->toBe([SettlementOutcome::Approved, null]);
});

it('podpis v noci a úprava, kterou řemeslník do rána zahodil: zpráva ráno odejde a nic se neoznamuje', function () {
    $queued = ($this->editedOvernight)();
    expect(Quotes::run($this->company, new DiscardQuoteEdit($this->quote, 3))->ok())->toBeTrue();

    Outbound::dispatch('2026-11-24 08:00');

    expect(Outbound::message($this->company, $queued->id)->status)->not->toBe(OutboundStatus::Withdrawn)->not->toBe(OutboundStatus::Queued)
        ->and(($this->notices)())->toBe([]);
});

it('podpis v noci a pak odeslaná nová verze: ráno odejde jen zpráva s ní, stará tiše ne', function () {
    $queued = ($this->editedOvernight)();
    ($this->approve)(($this->card)());
    [, $second] = InvoiceMessages::sent($this->company);

    Outbound::dispatch('2026-11-24 08:00');

    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(QuoteStillAwaitingRecheck::NAME)
        ->and(Outbound::message($this->company, $second->id)->status)->not->toBe(OutboundStatus::Withdrawn)->not->toBe(OutboundStatus::Queued)
        ->and(($this->notices)())->toBe([]);
});

it('podpis v noci a pak ztracená zakázka: nabídka je odmítnutá a zpráva čekající na ráno se stáhne', function () {
    Outbound::at('2026-11-23 22:30');
    ($this->approve)(($this->card)());
    [$queued] = InvoiceMessages::sent($this->company);
    $job = Quotes::load($this->company, $this->quote)->job_id;
    Outbound::at('2026-11-23 23:00');

    expect(Jobs::run($this->company, new OverrideJobStatus($job, JobStatus::Lost, Jobs::load($this->company, $job)->version, CloseReason::CustomerRejected))->ok())->toBeTrue();
    Outbound::dispatch('2026-11-24 08:00');

    expect(Quotes::load($this->company, $this->quote)->state)->toBe(Quote::DECLINED)
        ->and(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(DeclineQuotesOfLostJob::MESSAGE_WITHDRAWN);
});

it('podpis v noci a pak výmaz zákazníka: nabídka i zpráva čekající na ráno zmizí', function () {
    Outbound::at('2026-11-23 22:30');
    ($this->approve)(($this->card)());
    expect(InvoiceMessages::sent($this->company))->toHaveCount(1);
    Outbound::at('2026-11-23 23:00');

    expect(CompanyActions::run($this->company, new ErasePerson(($this->customer)()))->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-24 08:00');

    expect(CompanyActions::count($this->company, 'quotes'))->toBe(0)
        ->and(InvoiceMessages::sent($this->company))->toBe([]);
});
