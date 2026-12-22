<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Document;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;
use Tests\Support\Signatures\DeviceKey;

/*
 * „Novákovi faktury vystavuj sama“ (#1617): fakturu z pokynu řemeslníka vystaví a pošle Bára sama, když na to má dohodu,
 * kterou řemeslník podepsal; dohoda nahradí podpis karty (zakladatel 5. 11. 2026, #275) a karta se nečeká (8. 12. 2026:
 * „Kartu schválí dohoda (Doporučeno)“). Přes šev tahu řemeslníka s fake modelem a se skutečným podpisem.
 *
 * | situace | výsledek |
 * |---|---|
 * | „Novákovi faktury vystavuj sama“ | karta s podpisem řekne, co se povolí; po podpisu další faktura odejde bez podpisu |
 * | dohoda pro Nováka nebo pro firmu, „vystav Novákovi fakturu“ | faktura vystavená a poslaná, vystavil ji parťák, žádost o podpis nevznikne, výsledek dostane tentýž tah |
 * | bez dohody; dohoda jen pro jiného zákazníka; firma sama, ale u Nováka „zeptej se“; Novák „mluvím jen já“ | karta čeká na podpis jako dnes, nic se nevystaví |
 * | dohoda bez podpisu (zapsaná mimo akci) | karta čeká na podpis |
 * | dohoda odvolaná mezi souhlasem a vystavením | nic se nevystaví, výsledek „nešlo to“ |
 * | karta čekala už před dohodou, Bára ji založí znovu | tutéž kartu vyřídí dohoda |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    InvoiceMessages::realOutbound();
    Outbound::at('2026-11-26 10:00');
    $this->scene = Appointments::scene();
    $company = $this->company = $this->scene->company;
    DocumentDrafts::withDocumentDetails($company);
    CompanyActions::run($company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$company->id]));
    Issuing::bankAccount($company);
    $this->job = DocumentDrafts::job($company);
    $this->novak = Jobs::load($company, $this->job)->customer_person_id;
    BlindFake::knows($this->job, 'zakázka z přípravy testu; Bára ji má z hledání, test ten krok vynechává');
    // Dohoda o vystavení faktur; vrátí ID verze. Další tah je o minutu později, ať ji jde i nahradit.
    $this->agree = function (string $scope, ?string $id, string $level = AutonomyKind::DO_AND_TELL, ?string $supersedes = null) use ($company): string {
        $version = Rules::id(Rules::agree($company, AutonomyKind::NAME, $scope, $id, Rules::COMPOSED, ['level' => $level, 'area' => 'money'], supersedes: $supersedes));
        $this->travel(1)->minutes();

        return $version;
    };
    $this->card = fn (): Proposal => CompanyContext::run($company->id, fn () => Proposal::query()->where('payload->command->type', IssueInvoiceCommand::NAME)->sole());
    $this->invoices = fn (): array => CompanyContext::run($company->id, fn () => Document::query()->orderBy('created_at')->pluck('state')->all());
    Turns::drainEvents();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** „Vystav Novákovi fakturu“ v tahu řemeslníka; vrátí model tahu. */
function invoiceByAgreementTurn(mixed $test): FakeModel
{
    $input = ['invoice_id' => null, 'version' => null, 'job_id' => $test->job, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false,
        'lines' => [['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 12000, 'price_list_item_id' => null, 'vat_code' => null]],
        'due_days' => null, 'payment_method' => null, 'bank_account_id' => null];
    $model = TradesmanTurns::ask($test->scene, 'Vystav Novákovi fakturu za práci 12 000.', [Reply::withToolCall(ProposeInvoiceTool::NAME, $input, id: 'call_invoice'), Reply::withText('Hotovo.')]);
    Turns::drainEvents();

    return $model;
}

/** Text výsledku nástroje faktury. */
function invoiceByAgreementResult(FakeModel $model): string
{
    return ReplyTurns::results($model)[0][0];
}

it('podepsaná dohoda: fakturu Bára vystaví a pošle sama, bez podpisu a bez žádosti o něj', function (string $scope) {
    ($this->agree)($scope, $scope === 'person' ? $this->novak : null);

    $model = invoiceByAgreementTurn($this);
    $card = ($this->card)();
    $issued = CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', IssueDocument::class)->sole());
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));

    expect(invoiceByAgreementResult($model))->toStartWith(CardByAgreement::REPORTED)
        ->and(($this->invoices)())->toBe([Document::ISSUED])
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1)
        ->and([$card->status, $card->outcome, $card->requires_signature, $card->signature, $card->signature_request])->toBe([ProposalStatus::Answered, SettlementOutcome::Approved, true, null, null])
        ->and($card->answer)->toMatchArray(['decision' => 'approve', 'by_agreement' => true])
        ->and([$issued->actor_kind, $issued->outcome])->toBe(['assistant', 'ok'])
        // Výsledek s číslem a částkou dostane tentýž tah.
        ->and(json_encode(end($turn)->messages, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->toContain('je vystavená na 12 000 Kč');
})->with(['pro Nováka' => 'person', 'pro celou firmu' => 'company']);

it('bez dohody, která na zákazníka platí, karta čeká na podpis jako dnes', function (Closure $before) {
    $before($this);

    $model = invoiceByAgreementTurn($this);
    $card = ($this->card)();

    expect(invoiceByAgreementResult($model))->not->toContain('podle vaší dohody')
        ->and(($this->invoices)())->toBe([Document::DRAFT])
        ->and(InvoiceMessages::sent($this->company))->toBe([])
        ->and([$card->status, $card->requires_signature, $card->signature_request === null])->toBe([ProposalStatus::Pending, true, false]);
})->with([
    'žádná dohoda' => [fn () => null],
    'jen pro jiného zákazníka' => [fn (mixed $test) => ($test->agree)('person', $test->scene->customerId)],
    'firma sama, u Nováka „zeptej se“' => [function (mixed $test): void {
        ($test->agree)('company', null);
        ($test->agree)('person', $test->novak, AutonomyKind::ASK);
    }],
    'Novák „mluvím jen já“' => [function (mixed $test): void {
        ($test->agree)('person', $test->novak);
        Outbound::silent($test->company, $test->novak);
    }],
    'dohoda bez podpisu' => [function (mixed $test): void {
        // Akce ji nezapíše; vzor je podepsaná dohoda pro jiného zákazníka.
        $signed = ($test->agree)('person', $test->scene->customerId);
        CompanyContext::run($test->company->id, function () use ($signed, $test): void {
            $version = (array) DB::table('rule_versions')->where('id', $signed)->sole();
            $rule = (array) DB::table('rules')->where('id', $version['rule_id'])->sole();
            $ruleId = (string) Str::uuid7();
            DB::table('rules')->insert([...$rule, 'id' => $ruleId]);
            DB::table('rule_versions')->insert([...$version, 'id' => (string) Str::uuid7(), 'rule_id' => $ruleId, 'scope_id' => $test->novak, 'signed_key_fingerprint' => null]);
        });
    }],
]);

it('dohoda odvolaná mezi souhlasem a vystavením fakturu nevystaví', function () {
    $agreed = ($this->agree)('person', $this->novak);
    CardOutcomeWaits::worker(fn () => ($this->agree)('person', $this->novak, AutonomyKind::ASK, $agreed));

    invoiceByAgreementTurn($this);
    $card = ($this->card)();

    expect(($this->invoices)())->toBe([Document::DRAFT])
        ->and(InvoiceMessages::sent($this->company))->toBe([])
        ->and([$card->status, $card->outcome])->toBe([ProposalStatus::Answered, SettlementOutcome::Failed]);
});

it('karta, která čekala už před dohodou: po dohodě ji vyřídí dohoda, druhá nevznikne', function () {
    invoiceByAgreementTurn($this);
    expect(($this->invoices)())->toBe([Document::DRAFT]);
    ($this->agree)('person', $this->novak);

    $model = invoiceByAgreementTurn($this);

    expect(invoiceByAgreementResult($model))->toStartWith(CardByAgreement::REPORTED)
        ->and(($this->invoices)())->toBe([Document::ISSUED])
        ->and(($this->card)()->status)->toBe(ProposalStatus::Answered);
});

it('„Novákovi faktury vystavuj sama“: karta řekne, co se povolí, a po podpisu odejde další faktura bez něj', function () {
    TradesmanTurns::ask($this->scene, 'Novákovi faktury vystavuj sama.', [
        Reply::withToolCall('propose_rule', [
            'about_price_or_discount' => false, 'kind' => AutonomyKind::NAME, 'sentence' => 'Novákovi faktury vystavuj sama.',
            'scope' => 'person', 'scope_id' => Rules::knownPerson($this->novak), 'params' => ['level' => 'do_and_tell', 'area' => 'money'],
        ], id: 'call_rule'),
        Reply::withText('Potvrď mi to.'),
    ]);
    Turns::drainEvents();
    $card = CompanyContext::run($this->company->id, fn () => Proposal::query()->where('payload->command->type', AgreeRuleCommand::NAME)->sole());
    $signature = DeviceKey::registeredFor($this->scene->workerId)->sign(ProposalSignature::message($this->company->id, $card->id, $card->payload_hash, ['decision' => 'approve']));
    Proposals::answer($this->company, $this->scene->workerId, $card->id, ['decision' => 'approve'], new DeviceSignature($card->payload_hash, $signature));
    Turns::drainEvents();
    $this->travel(1)->minutes();

    invoiceByAgreementTurn($this);

    expect($card->requires_signature)->toBeTrue()
        ->and($card->payload['text'])->toContain('„Ve věcech o vystavení faktur a jejich odeslání zákazníkovi jednej sama a dej vědět.“ Platí pro: ')
        ->and(($this->invoices)())->toBe([Document::ISSUED])
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1);
});
