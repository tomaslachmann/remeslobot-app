<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\SendQuote\Card\QuoteSentCardPreview;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Quotes\Actions\DeleteQuoteDraft;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Quotes;

/*
 * Karta „Poslat nabídku?“ (#1531): verze nabídky odejde až po souhlasu řemeslníka s podpisem zařízení, povolení oblasti
 * ho nenahradí. Exekutor návrhů je konzument logu, proto se skutečným commitem. Nabídka z `Quotes::create()`: Jan Novák,
 * 20 m² vinylu po 350 Kč u neplátce (7 000 Kč), platnost za 30 dní.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | karta nad konceptem | text „Poslat nabídku na 7 000 Kč (Jan Novák, …) s platností do … zákazníkovi SMS?“, s podpisem; do souhlasu nic neodejde |
 * | souhlas s podpisem | verze odeslaná, nabídka `sent`, deník „odesláno“ (`quote.sent`); podpis ověřen nad zprávou souhlasu; věta souhlasu řekne částku, platnost a kudy odkaz odchází (zpráva s odkazem: `QuoteMessageTest`) |
 * | souhlas bez podpisu / s neplatným podpisem | nic neodejde |
 * | úprava konceptu mezi kartou a souhlasem (podpis k jiné verzi) | nic neodejde, návrh `failed` |
 * | koncept smazaný mezi kartou a souhlasem | nic neodejde, Bára dostane „Nabídka neexistuje.“ |
 * | platnost uplyne mezi kartou a souhlasem | nic neodejde, návrh `failed`, Bára dostane „Platnost nabídky už uplynula.“ |
 * | verze s odhadem sazby, uplynulá platnost, odeslaná verze, přijatá nabídka, jiná verze, cizí nabídka, pole navíc, neznámý kanál, kanál i důvod neodeslání, preview navíc, místnost jiného zákazníka | karta nevznikne s kódem odmítnutí |
 * | text, který neříká vstup | karta nevznikne |
 * | karta nese položky a součty verze (jméno, množství, cena, částka položky, k úhradě) ze snímku nabídky, nic se nepočítá (#1532) | ano |
 * | položky na kartě, které nesedí se snímkem nabídky | karta nevznikne s `invalid_payload` |
 * | karta nese znění zprávy, která zákazníkovi odejde (#2011), a název zakázky (#2004) | po souhlasu je text odeslané zprávy týž; znění nebo název, které nesedí, karta nevznikne |
 * | karta bez kanálu (zákazník si nepřeje psát), nic neodejde | `preview.message` je `null`, karta vznikne a důvod je v `preview.unsent` |
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    Proposals::registerTestModules();
    InvoiceMessages::realOutbound();
    // Ve dne: zpráva s odkazem odejde hned, v noci by čekala na ráno (`QuoteMessageTest`).
    Outbound::at('2026-11-23 10:00');
    // Exekutor návrhů si ověřovač podpisů vezme při prvním použití, proto falešný hned na začátku.
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    AcceptSignatures::$messages = [];
    $this->company = Companies::create('Hájek');
    $this->quote = Quotes::create($this->company);
    // Platnost za 30 dní: s uplynulou platností karta nevznikne.
    $this->until = Companies::find($this->company->id)->today()->plusDays(30);
    CompanyActions::run($this->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $this->until, $this->quote]));
    $this->said = 'na 7 000 Kč (Jan Novák, +420 777 123 456) s platností do '.SpokenTime::date($this->until);
    $this->room = Proposals::room($this->company);
    // Položky a součty poslední verze, jak je karta nese (#1532); počítá se při volání, takže sedí i po úpravě v testu.
    $this->preview = fn (): array => CompanyContext::run($this->company->id, fn (): array => app(QuoteSentCardPreview::class)->of(Quote::query()->findOrFail($this->quote), 'sms'));
    $this->input = fn (array $input = []): array => ['type' => SendQuoteCommand::NAME, 'input' => ['quote_id' => $this->quote, 'expected_version' => 1, 'channel' => 'sms', 'preview' => ['unsent' => null, ...($this->preview)()], ...$input]];
    $this->card = fn (): string => Proposals::approval($this->company, $this->room, ($this->input)(), text: null);
    $this->approve = function (string $proposal, ?string $signature = Quotes::SIGNED): void {
        $hash = Proposals::load($this->company, $proposal)->payload_hash;
        Proposals::answer($this->company, Proposals::tradesman($this->company), $proposal, ['decision' => 'approve'], $signature === null ? null : new DeviceSignature($hash, $signature));
        app(EventConsumers::class)->run();
    };
    $this->spoken = fn (string $proposal): ?string => CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($proposal)));
    $this->sent = fn (): bool => Quotes::revision($this->company, $this->quote)->sent_at !== null;
});

it('karta nic neodešle; souhlas s podpisem verzi odešle a podpis se ověřuje nad souhlasem', function () {
    $company = $this->company;
    $proposal = ($this->card)();
    $raised = Proposals::load($company, $proposal);

    expect($raised->requires_signature)->toBeTrue()
        ->and($raised->payload['text'] ?? null)->toBe("Poslat nabídku {$this->said} zákazníkovi SMS?")
        ->and(($this->sent)())->toBeFalse();

    ($this->approve)($proposal);

    expect(($this->sent)())->toBeTrue()
        ->and(Quotes::load($company, $this->quote)->state)->toBe(Quote::SENT)
        ->and(CompanyActions::events($company, 'quote.sent'))->toHaveCount(1)
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, je to hotové. Nabídka '.str_replace(' s platností', ' je odeslaná s platností', $this->said).'. Odkaz na ni odchází zákazníkovi SMS.')
        // Souhlas i odeslání ověří podpis nad touž zprávou souhlasu, ne nad obsahem akce.
        ->and(AcceptSignatures::$messages)->toBe(array_fill(0, 2, ProposalSignature::message($company->id, $proposal, $raised->payload_hash, ['decision' => 'approve', 'send_at' => 'now'])));
});

it('souhlas bez podpisu nebo s neplatným podpisem nabídku neodešle', function (?string $signature) {
    $proposal = ($this->card)();

    ($this->approve)($proposal, $signature);

    expect(($this->sent)())->toBeFalse()
        ->and(Quotes::load($this->company, $this->quote)->state)->toBe(Quote::DRAFT);
})->with(['bez podpisu' => [null], 'neplatný podpis' => ['forged']]);

it('scénář 22 (ADR 0051): úprava konceptu mezi kartou a souhlasem: souhlas ke staré verzi nic neodešle a nová chce nový podepsaný souhlas', function () {
    $proposal = ($this->card)();
    Quotes::run($this->company, new EditQuote($this->quote, 1, Quotes::content('Pokládka dlažby')));

    ($this->approve)($proposal);

    expect(($this->sent)())->toBeFalse()
        ->and(Quotes::load($this->company, $this->quote)->version)->toBe(2)
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Failed);

    // Nová verze chce nový podepsaný souhlas.
    $again = Proposals::approval($this->company, $this->room, ($this->input)(['expected_version' => 2]), text: null);
    expect(Proposals::load($this->company, $again)->requires_signature)->toBeTrue()
        ->and(($this->sent)())->toBeFalse();
});

it('koncept smazaný mezi kartou a souhlasem: nic neodejde a Bára dostane důvod', function () {
    $proposal = ($this->card)();
    $deleted = Quotes::run($this->company, new DeleteQuoteDraft($this->quote, 1));

    ($this->approve)($proposal);

    expect($deleted->ok())->toBeTrue()
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, ale nešlo to: Nabídka neexistuje.');
});

it('Č17: nabídka platí jen dnes, takže ve 23:00 jde odeslat jen hned a karta ví proč; platí-li dál, nabídne i odklad', function (int $days, bool $later) {
    CompanyActions::run($this->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) Companies::find($this->company->id)->today()->plusDays($days), $this->quote]));
    Outbound::at('2026-11-23 23:00');
    $card = Proposals::load($this->company, ($this->card)());

    $offer = CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->answerOptions($card));

    expect($offer->sendTime?->tooLate)->toBe(! $later)
        ->and(array_column($offer->choices, 'send_at'))->toBe($later ? ['2026-11-24T07:00:00Z', 'now'] : ['now']);
})->with(['poslední den platnosti' => [0, false], 'platí i zítra' => [1, true]]);

it('odklad z tlačítka neplatí, když by na začátku doby zpráv nabídka mezitím už neplatila: neodejde nic', function () {
    Outbound::at('2026-11-23 23:00');
    $proposal = ($this->card)();
    $button = SendAt::later($this->company, $proposal);
    CompanyActions::run($this->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', ['2026-11-23', $this->quote]));

    $answered = Proposals::answer($this->company, Proposals::tradesman($this->company), $proposal, $button, new DeviceSignature(Proposals::load($this->company, $proposal)->payload_hash, Quotes::SIGNED));
    app(EventConsumers::class)->run();

    expect($answered->data['code'] ?? $answered->rejectionCode(''))->toBe('send_time_changed')
        ->and(($this->sent)())->toBeFalse();
});

it('souhlas po konci platnosti nabídku neodešle a řemeslník dostane důvod', function () {
    $proposal = ($this->card)();
    // Platnost uplyne mezi kartou a souhlasem.
    CompanyActions::run($this->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) Companies::find($this->company->id)->today()->plusDays(-1), $this->quote]));

    ($this->approve)($proposal);

    expect(($this->sent)())->toBeFalse()
        ->and(Quotes::load($this->company, $this->quote)->state)->toBe(Quote::DRAFT)
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, ale nešlo to: Platnost nabídky už uplynula.');
});

it('neproveditelná karta nevznikne', function (Closure $prepare, string $code) {
    $company = $this->company;
    $command = ($this->input)($prepare($company, $this->quote));

    $result = Proposals::raise($company, 'approval', ['command' => $command], $this->room);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe($code)
        ->and(CompanyContext::run($company->id, fn () => Proposal::query()->count()))->toBe(0);
})->with([
    'pole navíc' => [fn () => ['note' => 'x'], 'invalid_payload'],
    'neznámý kanál' => [fn () => ['channel' => 'pigeon'], 'invalid_payload'],
    'kanál i důvod neodeslání' => [fn () => ['preview' => ['unsent' => 'no_contact']], 'invalid_payload'],
    'preview navíc' => [fn () => ['preview' => ['unsent' => null, 'note' => 'x']], 'invalid_payload'],
    'položky, které nesedí s nabídkou' => [fn () => ['preview' => ['unsent' => null, 'lines' => [], 'payable' => 1, 'recipient' => 'x']], 'invalid_payload'],
    'verze textem' => [fn () => ['expected_version' => '1'], 'invalid_payload'],
    'cizí nabídka' => [fn () => ['quote_id' => Quotes::create(Companies::create('Svoboda'))], 'invalid_payload'],
    'jiná verze' => [fn () => ['expected_version' => 2], 'stale_version'],
    'odeslaná verze' => [function ($company, string $quote) {
        Quotes::run($company, SendQuote::direct($quote, 1));

        return ['expected_version' => 2];
    }, 'quote_already_sent'],
    'přijatá nabídka' => [function ($company, string $quote) {
        Quotes::run($company, SendQuote::direct($quote, 1));
        Quotes::setState($company, $quote, Quote::ACCEPTED);

        return ['expected_version' => 2];
    }, 'quote_closed'],
    'odhad sazby DPH' => [function ($company, string $quote) {
        PriceList::vatPayer($company, true);
        $line = new QuoteLine('Práce', '1.000', Unit::LumpSum, 1200000, 'standard', 'standard', 'said', vatEstimated: true);
        Quotes::run($company, new EditQuote($quote, 1, new QuoteContent([$line], 'net', '2026-11-05', (string) $company->today()->plusDays(30))));

        return ['expected_version' => 2];
    }, 'quote_incomplete'],
    'uplynulá platnost' => [function ($company, string $quote) {
        CompanyActions::run($company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $company->today()->plusDays(-1), $quote]));

        return [];
    }, 'quote_validity_lapsed'],
    'nabídka jiného zákazníka, než je místnost karty' => [fn ($company) => ['quote_id' => Quotes::create($company, '777123457')], 'invalid_payload'],
]);

it('karta nese položky a součty verze ze snímku nabídky', function () {
    $totals = Quotes::revision($this->company, $this->quote)->totals;
    $preview = Proposals::load($this->company, ($this->card)())->payload['command']['input']['preview'];

    expect($preview['unsent'])->toBeNull()
        ->and($preview['payable'])->toBe($totals['payable'])
        ->and($preview['recipient'])->toBe('Jan Novák, +420 777 123 456')
        ->and($preview['job_title'])->toBe('Koupelna Nováková')
        ->and($preview['total'])->toBe($totals['total'])
        ->and($preview['lines'])->toHaveCount(1)
        ->and($preview['lines'][0])->toMatchArray(['name' => 'Pokládka vinylu', 'vat_estimated' => false, 'total' => $totals['lines'][0]['total']]);
});

it('karta nese znění zprávy, které po souhlasu odejde, a znění nebo název zakázky, které nesedí, karta nevznikne', function () {
    $input = ($this->input)();
    $input['input']['preview']['message'] = 'Posílám vám nabídku na 1 Kč.';
    $wrong = Proposals::raise($this->company, 'approval', ['command' => $input], $this->room);
    $title = ($this->input)();
    $title['input']['preview']['job_title'] = 'Jiná zakázka';
    $wrongTitle = Proposals::raise($this->company, 'approval', ['command' => $title], $this->room);
    $proposal = ($this->card)();
    $shown = Proposals::load($this->company, $proposal)->payload['command']['input']['preview']['message'];
    $waiting = array_column(Dossiers::of($this->company, CueSubject::ROOM, $this->room)['open_items']['waiting_for_tradesman'], 'message_if_approved', 'id');
    ($this->approve)($proposal);
    [$message] = InvoiceMessages::sent($this->company);

    expect($shown)->toContain('Posílám vám nabídku k zakázce „Koupelna Nováková“ na 7 000 Kč')->toContain('[odkaz do portálu]')
        ->and($message->body)->toBe($shown)
        ->and($waiting[$proposal])->toBe($shown) // Bára má znění jako data čekající karty ve složce (#1978).
        ->and([$wrong->ok(), $wrong->data['code'] ?? null])->toBe([false, 'invalid_payload'])
        ->and([$wrongTitle->ok(), $wrongTitle->data['code'] ?? null])->toBe([false, 'invalid_payload']);
});

it('karta bez kanálu nese message null a vznikne s důvodem neodeslání', function () {
    CompanyActions::run($this->company, new SetContactRefusal(CompanyContext::run($this->company->id, fn () => JobCustomer::of(Quotes::load($this->company, $this->quote)->job_id)), true));
    $input = CompanyContext::run($this->company->id, fn () => app(QuoteSentMessage::class)->input(Quote::query()->findOrFail($this->quote)));
    $card = Proposals::approval($this->company, $this->room, ['type' => SendQuoteCommand::NAME, 'input' => ['quote_id' => $this->quote, 'expected_version' => 1, ...$input]], text: null);
    $preview = Proposals::load($this->company, $card)->payload['command']['input']['preview'];

    expect($input['channel'])->toBeNull()
        ->and($preview['unsent'])->toBe('customer_refused')
        ->and($preview)->toHaveKey('message')
        ->and($preview['message'])->toBeNull();
});

it('karta s textem, který neodpovídá vstupu, nevznikne', function () {
    $result = Proposals::raise($this->company, 'approval', ['text' => str_replace('7 000 Kč', '700 Kč', "Poslat nabídku {$this->said} zákazníkovi SMS?"), 'command' => ($this->input)()], $this->room);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe('invalid_payload');
});

it('příkaz karty je v registru pod svým jménem a vždy žádá podpis', function () {
    expect(app(SendQuoteCommand::class)->name())->toBe('send_quote')
        ->and(app(SendQuoteCommand::class)->requiresSignature())->toBeTrue();
});

it('čekající karta schválení, jejíž příkaz znění zprávy nenese: složka se sestaví a klíč message_if_approved nemá', function () {
    $proposal = Proposals::approval($this->company, $this->room);

    $waiting = Dossiers::of($this->company, CueSubject::ROOM, $this->room)['open_items']['waiting_for_tradesman'];
    $card = array_values(array_filter($waiting, fn (array $item) => $item['id'] === $proposal));

    expect($card)->toHaveCount(1)
        ->and($card[0])->not->toHaveKey('message_if_approved');
});

it('příkaz v obsahu schválení s klíčem navíc karta nevznikne (invalid_payload)', function () {
    $extra = Proposals::raise($this->company, 'approval', ['command' => ['type' => 'test_command', 'input' => [], 'unknown_field' => 1]], $this->room);

    expect([$extra->ok(), $extra->data['code'] ?? null])->toBe([false, 'invalid_payload']);
});
