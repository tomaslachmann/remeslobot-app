<?php

use App\Domain\Actions\Actor;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Pdf\RenderQuotePdf;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Quotes;

/*
 * Šev 1 (#296 díl C, review #2268 S2): karty v rozhovoru řemeslníka, které na zákazníka odkazují jen ID jeho nabídky,
 * dokladu nebo platby. Text karty jeho jméno nese, vstup příkazu ne.
 *
 * | Karta v rozhovoru řemeslníka | Po výmazu zákazníka |
 * |---|---|
 * | zapsat platbu jeho faktury (`document_id`) | stažená, bez textu |
 * | stornovat jeho platbu (`payment_id`) | stažená, bez textu |
 * | stáhnout jeho nabídku (`quote_id`) | stažená, bez textu |
 * | karta nad jeho přijatou nabídkou, která po výmazu zůstane | stažená, bez textu |
 * | tytéž karty jiného zákazníka | beze změny |
 * | koncept jeho nabídky, který se zakázkou přešel na jiného zákazníka a ten ho má přepsaný | karta beze změny |
 * | faktura a platba samy | zůstávají, nepřijatá nabídka zmizí (#1569) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    $this->company = Companies::create('Hájek');
    $this->tradesman = Proposals::tradesman($this->company);
    $this->customerOf = fn (string $job): string => CompanyContext::run($this->company->id, fn () => (string) DB::table('jobs')->where('id', $job)->value('customer_person_id'));
    $this->card = fn (string $command, array $input): string => Proposals::id(Proposals::raise($this->company, 'approval', ['command' => ['type' => $command, 'input' => $input]], $this->tradesman, subjectType: 'conversation'));
    $this->invoice = function (string $phone): array {
        $job = DocumentDrafts::job($this->company, $phone);
        $document = DocumentDrafts::create($this->company, job: $job);
        CompanyActions::run($this->company, new IssueDocumentContent($document, lumpSum: 237500));

        return [$job, $document];
    };
    $this->pay = fn (string $document): string => ($this->card)('record_payment', ['document_id' => $document, 'amount' => 100000, 'told_at' => now()->subMinute()->utc()->toAtomString(), 'message_id' => (string) Str::uuid7()]);
    $this->state = fn (string $id): array => Proposals::load($this->company, $id)->only(['status', 'erased_at']);
    $this->texts = fn (string $id): string => (string) Proposals::load($this->company, $id)->payload['text'];
});

it('karty platby, storna platby a nabídky v rozhovoru řemeslníka se podle ID věci zákazníka stáhnou a vyprázdní', function () {
    [$job, $document] = ($this->invoice)('777000111');
    [, $other] = ($this->invoice)('777000222');
    $paid = ($this->pay)($document);
    expect(Proposals::answer($this->company, $this->tradesman, $paid, ['decision' => 'approve'])->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    $payment = (string) DB::connection(Connections::OWNER)->table('payment_allocations')->where('document_id', $document)->value('payment_id');
    $cards = [
        'payment' => ($this->pay)($document),
        'reversal' => ($this->card)('reverse_payment', ['payment_id' => $payment]),
        'kept' => ($this->pay)($other),
    ];
    expect(($this->texts)($cards['payment']))->not->toBe('');

    $erased = CompanyActions::run($this->company, new ErasePerson(($this->customerOf)($job)), actor: Actor::tradesman($this->company->id, $this->tradesman));

    expect($erased->ok())->toBeTrue($erased->reason ?? '')
        ->and(($this->state)($cards['payment'])['status'])->toBe(ProposalStatus::Withdrawn)
        ->and(($this->texts)($cards['payment']))->toBe('')
        ->and(($this->state)($cards['reversal'])['status'])->toBe(ProposalStatus::Withdrawn)
        ->and(($this->texts)($cards['reversal']))->toBe('')
        ->and(($this->texts)($paid))->toBe('')
        ->and(($this->state)($cards['kept']))->toBe(['status' => ProposalStatus::Pending, 'erased_at' => null])
        ->and(CompanyActions::count($this->company, 'documents'))->toBe(2)
        ->and(CompanyActions::count($this->company, 'payments'))->toBe(1);
});

it('karta nabídky v rozhovoru řemeslníka se podle ID nabídky zákazníka stáhne a vyprázdní, i když nabídku výmaz už smazal', function () {
    $quote = Quotes::create($this->company, '777000333');
    $other = Quotes::create($this->company, '777000444');
    $jobOf = fn (string $id): string => Quotes::load($this->company, $id)->job_id;
    // Stáhnout jde jen odeslanou nabídku.
    Quotes::setState($this->company, $quote, 'sent');
    Quotes::setState($this->company, $other, 'sent');
    $send = fn (string $id): string => ($this->card)('withdraw_quote', ['quote_id' => $id, 'expected_version' => Quotes::load($this->company, $id)->version]);
    [$card, $kept] = [$send($quote), $send($other)];
    expect(($this->texts)($card))->not->toBe('');
    // Stav „odesláno“ je jen nastavený v databázi; krok nabídek by u něj hledal odeslanou verzi.
    Quotes::setState($this->company, $quote, 'draft');

    $erased = CompanyActions::run($this->company, new ErasePerson(($this->customerOf)($jobOf($quote))), actor: Actor::tradesman($this->company->id, $this->tradesman));

    expect($erased->ok())->toBeTrue($erased->reason ?? '')
        ->and(($this->state)($card)['status'])->toBe(ProposalStatus::Withdrawn)
        ->and(($this->texts)($card))->toBe('')
        ->and(Proposals::load($this->company, $card)->payload['command']['input']['quote_id'])->toBe($quote)
        ->and(($this->state)($kept))->toBe(['status' => ProposalStatus::Pending, 'erased_at' => null])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('quotes')->pluck('id')->all()))->toBe([$other]);
});

it('karta nad přijatou nabídkou se stáhne a vyprázdní, i když nabídka sama zůstane', function () {
    Queue::fake([RenderQuotePdf::class]);
    $quote = Quotes::create($this->company, '777000777');
    expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $card = ($this->card)('withdraw_quote', ['quote_id' => $quote, 'expected_version' => Quotes::load($this->company, $quote)->version]);
    Quotes::setState($this->company, $quote, 'accepted');

    $erased = CompanyActions::run($this->company, new ErasePerson(($this->customerOf)(Quotes::load($this->company, $quote)->job_id)), actor: Actor::tradesman($this->company->id, $this->tradesman));

    expect($erased->ok())->toBeTrue($erased->reason ?? '')
        ->and(CompanyActions::count($this->company, 'quotes'))->toBe(1)
        ->and(($this->state)($card)['status'])->toBe(ProposalStatus::Withdrawn)
        ->and(($this->texts)($card))->toBe('');
});

it('koncept přepsané zakázky: smazaný vezme svou kartu s sebou, přepsaný pro nového zákazníka ji nechá', function () {
    $owner = Actor::tradesman($this->company->id, $this->tradesman);
    $cards = [];
    foreach (['777000555' => false, '777000666' => true] as $phone => $rewritten) {
        $quote = Quotes::create($this->company, (string) $phone);
        $job = Quotes::load($this->company, $quote)->job_id;
        $erased[] = ($this->customerOf)($job);
        $next = People::create($this->company, 'Petr Malý', '+42060600'.substr((string) $phone, -4));
        expect(CompanyActions::run($this->company, new ChangeJobCustomer($job, $next, Jobs::load($this->company, $job)->version), actor: $owner)->ok())->toBeTrue();
        if ($rewritten) {
            expect(CompanyActions::run($this->company, new EditQuote($quote, 1, Quotes::content('Pokládka u Malého')), actor: $owner)->ok())->toBeTrue();
        }
        $version = Quotes::load($this->company, $quote)->version;
        // Karta stažení chce odeslanou nabídku; koncept ji má jen při založení karty.
        Quotes::setState($this->company, $quote, 'sent');
        $cards[] = ($this->card)('withdraw_quote', ['quote_id' => $quote, 'expected_version' => $version]);
        Quotes::setState($this->company, $quote, 'draft');
    }

    foreach ($erased as $person) {
        expect(CompanyActions::run($this->company, new ErasePerson($person), actor: $owner)->ok())->toBeTrue();
    }

    expect(($this->state)($cards[0])['status'])->toBe(ProposalStatus::Withdrawn)
        ->and(($this->texts)($cards[0]))->toBe('')
        ->and(($this->state)($cards[1]))->toBe(['status' => ProposalStatus::Pending, 'erased_at' => null]);
});
