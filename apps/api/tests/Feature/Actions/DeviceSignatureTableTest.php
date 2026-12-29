<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Calendar\AppointmentState;
use Tests\Support\Appointments;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Risk\RiskActions;
use Tests\Support\Signatures\Commands\ChangePrices;
use Tests\Support\Signatures\Commands\DeleteRecord;
use Tests\Support\Signatures\Commands\GiveDiscount;
use Tests\Support\Signatures\Commands\GrantMoneyArea;
use Tests\Support\Signatures\Commands\IssueCreditNote;
use Tests\Support\Signatures\Commands\IssueCustomerInvoice;
use Tests\Support\Signatures\Commands\IssueInvoice;
use Tests\Support\Signatures\Commands\SendInvoiceReminder;
use Tests\Support\Signatures\DeviceKey;

/*
 * Tabulka testů #275 (schválil zakladatel 5. 11. 2026) přes šev `Actions::run`, se skutečnými klíči
 * a skutečným ověřením podpisu. Prvních sedm řádků platí bez povolení oblasti peníze. Faktura,
 * dobropis, sleva, upomínka a povolení oblasti v aplikaci zatím nejsou a smazání, které by řemeslník
 * potvrzoval, taky ne (`DeleteFile` existuje, běží jen za systém): pravidlo ověřují testovací příkazy
 * téže třídy v `Tests\Support\Signatures\Commands`. Skutečnou změnu ceníku (#25) ověřuje
 * `PriceListDeviceSignatureTest`.
 */

beforeEach(function () {
    RiskActions::$executed = [];
    GrantedAreas::install();
    $this->company = Companies::two()[0];
    $this->user = Proposals::tradesman($this->company);
    $this->tradesman = Actor::tradesman($this->company->id, $this->user);
    $this->key = DeviceKey::registeredFor($this->user);
});

/** Parťák za uživatele pod stropem, který by mu pro typ akce dala brána. */
function assistantThroughGate(mixed $test, RequiresSignature $action): Actor
{
    $actor = Actor::assistantFor($test->company->id, $test->user);
    $decision = app(RiskPolicy::class)->decideFor($actor, $action::class, []);

    return $actor->under(VerdictCeiling::gate($decision->verdict, null, $decision->granted));
}

/** Řádek 8: řemeslník povolí oblast peníze s podpisem. */
function grantMoneyArea(mixed $test): void
{
    $grant = new GrantMoneyArea;
    $result = app(Actions::class)->run($test->tradesman, $grant, signature: $test->key->sign($grant->signedMessage($test->tradesman)));
    expect($result->outcome)->toBe(Outcome::Ok);
}

it('vystavit a odeslat fakturu, platný podpis hashe návrhu: provedeno', function () {
    $invoice = new IssueInvoice;

    $result = app(Actions::class)->run($this->tradesman, $invoice, signature: $this->key->sign($invoice->signedMessage($this->tradesman)));

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and(RiskActions::$executed)->toBe([IssueInvoice::class]);
});

it('vystavit a odeslat fakturu, bez podpisu (jen ťuknutí): odmítnuto', function () {
    $result = app(Actions::class)->run($this->tradesman, new IssueInvoice);

    expect($result->outcome)->toBe(Outcome::RejectedSignature)
        ->and(RiskActions::$executed)->toBe([]);
});

it('vystavit a odeslat fakturu, podpis jiného obsahu: odmítnuto', function () {
    $signature = $this->key->sign((new IssueInvoice('content-b'))->signedMessage($this->tradesman));

    $result = app(Actions::class)->run($this->tradesman, new IssueInvoice('content-a'), signature: $signature);

    expect($result->outcome)->toBe(Outcome::RejectedSignature)
        ->and(RiskActions::$executed)->toBe([]);
});

it('vystavit a odeslat fakturu, klíč zrušeného zařízení: odmítnuto', function () {
    $invoice = new IssueInvoice;
    $signature = $this->key->sign($invoice->signedMessage($this->tradesman));
    $this->key->revoke($this->user);

    $result = app(Actions::class)->run($this->tradesman, $invoice, signature: $signature);

    expect($result->outcome)->toBe(Outcome::RejectedSignature)
        ->and(RiskActions::$executed)->toBe([]);
});

it('potvrdit termín, bez podpisu: provedeno', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    $result = $scene->confirm($scene->tradesman(), $id);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($scene->load($id)->state)->toBe(AppointmentState::Agreed);
});

it('upomínka k vystavené faktuře, bez podpisu: provedeno', function () {
    $result = app(Actions::class)->run($this->tradesman, new SendInvoiceReminder);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and(RiskActions::$executed)->toBe([SendInvoiceReminder::class]);
});

it('dobropis, sleva, změna ceníku, smazání, bez podpisu: odmítnuto', function (RequiresSignature $command) {
    $result = app(Actions::class)->run($this->tradesman, $command);

    expect($result->outcome)->toBe(Outcome::RejectedSignature)
        ->and(RiskActions::$executed)->toBe([]);
})->with([
    'dobropis' => fn () => new IssueCreditNote,
    'sleva' => fn () => new GiveDiscount,
    'změna ceníku' => fn () => new ChangePrices,
    'smazání' => fn () => new DeleteRecord,
]);

it('povolení oblasti peníze: potvrzení s podpisem povolí, bez podpisu odmítnuto', function () {
    $withoutSignature = app(Actions::class)->run($this->tradesman, new GrantMoneyArea);

    expect($withoutSignature->outcome)->toBe(Outcome::RejectedSignature)
        ->and(GrantedAreas::$granted)->toBeFalse();

    grantMoneyArea($this);

    expect(GrantedAreas::$granted)->toBeTrue();
});

it('Bára vystaví fakturu po povolení oblasti peníze, bez podpisu: provedeno', function () {
    $invoice = new IssueInvoice;
    grantMoneyArea($this);

    $result = app(Actions::class)->run(assistantThroughGate($this, $invoice), $invoice);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and(RiskActions::$executed)->toBe([IssueInvoice::class]);
});

it('sleva a dobropis po povolení oblasti peníze: s podpisem provedeno, bez podpisu odmítnuto', function (RequiresSignature $command) {
    grantMoneyArea($this);
    $actions = app(Actions::class);

    $unsigned = $actions->run($this->tradesman, $command);
    $assistant = $actions->run(assistantThroughGate($this, $command), $command);

    expect($unsigned->outcome)->toBe(Outcome::RejectedSignature)
        ->and($assistant->outcome)->toBe(Outcome::Rejected)
        ->and($assistant->data['code'])->toBe(VerdictCeiling::ABOVE_CEILING)
        ->and(RiskActions::$executed)->toBe([]);

    $signed = $actions->run($this->tradesman, $command, signature: $this->key->sign($command->signedMessage($this->tradesman)));

    expect($signed->outcome)->toBe(Outcome::Ok)
        ->and(RiskActions::$executed)->toBe([$command::class]);
})->with([
    'sleva' => fn () => new GiveDiscount,
    'dobropis' => fn () => new IssueCreditNote,
]);

/*
 * Hranice mimo řádky tabulky: co má podpis nahradit, a komu ne.
 */

it('akce dostane podpis, který `Actions::run` skutečně ověřil', function () {
    $invoice = new IssueInvoice;
    $signature = $this->key->sign($invoice->signedMessage($this->tradesman));

    $result = app(Actions::class)->run($this->tradesman, $invoice, signature: $signature);

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data['signature'])->toBe($signature);
});

it('akce bez požadavku na podpis neověřený podpis nedostane', function () {
    $result = app(Actions::class)->run($this->tradesman, new SendInvoiceReminder, signature: 'smeti');

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data['signature'])->toBeNull();
});

it('když podpis nahradí povolení, akce ho nedostane, ani platný', function (Closure $signature) {
    $invoice = new IssueInvoice;
    grantMoneyArea($this);

    $result = app(Actions::class)->run(assistantThroughGate($this, $invoice), $invoice, signature: $signature($this, $invoice));

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data['signature'])->toBeNull();
})->with([
    'smetí' => [fn () => 'smeti'],
    'platný podpis' => [fn (mixed $test, IssueInvoice $invoice) => $test->key->sign($invoice->signedMessage($test->tradesman))],
]);

it('Bára bez povolení oblasti fakturu bez podpisu neprovede ani pod výslovným stropem', function () {
    $actor = Actor::assistantFor($this->company->id, $this->user);

    expect(app(Actions::class)->run($actor, new IssueInvoice)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(app(Actions::class)->run($actor->under(VerdictCeiling::explicit()), new IssueInvoice)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(RiskActions::$executed)->toBe([]);
});

it('povolení oblasti bez stropu brány podpis nenahradí', function () {
    grantMoneyArea($this);

    $result = app(Actions::class)->run(Actor::assistantFor($this->company->id, $this->user), new IssueInvoice);

    expect($result->outcome)->toBe(Outcome::RejectedSignature)
        ->and(RiskActions::$executed)->toBe([]);
});

it('předstíraný strop s povolením bez skutečného povolení oblasti nic neprovede', function () {
    $actor = Actor::assistantFor($this->company->id, $this->user)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, null, true));

    $result = app(Actions::class)->run($actor, new IssueInvoice);

    expect($result->data['code'])->toBe(VerdictCeiling::ABOVE_CEILING)
        ->and(RiskActions::$executed)->toBe([]);
});

it('změna ceníku a smazání po povolení dál vyžadují podpis (zakladatel 25. 11. 2026)', function (RequiresSignature $command) {
    grantMoneyArea($this);

    $throughGate = app(Actions::class)->run(assistantThroughGate($this, $command), $command);
    $approved = app(Actions::class)->run(Actor::assistantFor($this->company->id, $this->user)->under(VerdictCeiling::explicit()), $command);

    // Povolení oblasti se příkazu bez oblasti netýká, takže ho brána jen navrhne; ani schválený se bez podpisu neprovede.
    expect([$throughGate->outcome, $throughGate->data['code'] ?? null])->toBe([Outcome::Rejected, VerdictCeiling::ABOVE_CEILING])
        ->and($approved->outcome)->toBe(Outcome::RejectedSignature)
        ->and(RiskActions::$executed)->toBe([]);
})->with([
    'změna ceníku' => fn () => new ChangePrices,
    'smazání' => fn () => new DeleteRecord,
]);

it('parťák v rozhovoru se zákazníkem povolením podpis nenahradí', function () {
    grantMoneyArea($this);
    $actor = Actor::assistant($this->company->id);
    $decision = app(RiskPolicy::class)->decideFor($actor, IssueInvoice::class, []);

    $result = app(Actions::class)->run($actor->under(VerdictCeiling::gate($decision->verdict, null, $decision->granted)), new IssueInvoice);

    expect($result->outcome)->toBe(Outcome::RejectedSignature)
        ->and(RiskActions::$executed)->toBe([]);
});

it('parťák ani systém podpis zařízení nemají, ani když je platný', function (Closure $actor) {
    $invoice = new IssueInvoice;
    $signature = $this->key->sign($invoice->signedMessage($this->tradesman));

    $result = app(Actions::class)->run($actor($this), $invoice, signature: $signature);

    expect($result->outcome)->toBe(Outcome::RejectedSignature)
        ->and(RiskActions::$executed)->toBe([]);
})->with([
    'parťák za uživatele' => fn (mixed $test) => Actor::assistantFor($test->company->id, $test->user),
    'systém' => fn (mixed $test) => Actor::system($test->company->id),
]);

it('podpis cizího uživatele ani nesmysl neprojde; platí klíč kteréhokoli zařízení uživatele', function () {
    $invoice = new IssueInvoice;
    $message = $invoice->signedMessage($this->tradesman);
    $foreign = DeviceKey::registeredFor(Proposals::tradesman($this->company));
    $second = DeviceKey::registeredFor($this->user);
    $actions = app(Actions::class);

    expect($actions->run($this->tradesman, $invoice, signature: $foreign->sign($message))->outcome)->toBe(Outcome::RejectedSignature)
        ->and($actions->run($this->tradesman, $invoice, signature: 'není-base64!')->outcome)->toBe(Outcome::RejectedSignature)
        ->and($actions->run($this->tradesman, $invoice, signature: base64_encode('nesmysl'))->outcome)->toBe(Outcome::RejectedSignature)
        ->and($actions->run($this->tradesman, $invoice, signature: '')->outcome)->toBe(Outcome::RejectedSignature)
        ->and(RiskActions::$executed)->toBe([]);

    $this->key->revoke($this->user);

    expect($actions->run($this->tradesman, $invoice, signature: $this->key->sign($message))->outcome)->toBe(Outcome::RejectedSignature)
        ->and($actions->run($this->tradesman, $invoice, signature: $second->sign($message))->outcome)->toBe(Outcome::Ok);
});

/*
 * Rozsah zákazníka u nahrazeného podpisu: povolení platí pro typ i zákazníka akce, ne pro strop,
 * který brána dala jinému volání.
 */

const SIGNATURE_CUSTOMER_A = '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c01';
const SIGNATURE_CUSTOMER_B = '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c02';

/** Parťák za uživatele pod stropem s povolením v rozsahu zákazníka, bez ohledu na skutečné povolení. */
function assistantGrantedFor(mixed $test, string $customer): Actor
{
    return Actor::assistantFor($test->company->id, $test->user)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, $customer, true));
}

it('zákazník A pod stropem A: povolení nahradí podpis', function () {
    GrantedAreas::install(true, onlyFor: SIGNATURE_CUSTOMER_A);

    $result = app(Actions::class)->run(assistantGrantedFor($this, SIGNATURE_CUSTOMER_A), new IssueCustomerInvoice(SIGNATURE_CUSTOMER_A));

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and(RiskActions::$executed)->toBe([IssueCustomerInvoice::class]);
});

it('povolení podpis nenahradí mimo svůj rozsah', function (Closure $grant, string $ceiling, string $customer, string $code) {
    $grant();

    $result = app(Actions::class)->run(assistantGrantedFor($this, $ceiling), new IssueCustomerInvoice($customer));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe($code)
        ->and(RiskActions::$executed)->toBe([]);
})->with([
    'zákazník B pod stropem A' => [fn () => GrantedAreas::install(true), SIGNATURE_CUSTOMER_A, SIGNATURE_CUSTOMER_B, VerdictCeiling::OUTSIDE_SCOPE],
    'zákazník B s povolením jen pro A' => [fn () => GrantedAreas::install(true, onlyFor: SIGNATURE_CUSTOMER_A), SIGNATURE_CUSTOMER_B, SIGNATURE_CUSTOMER_B, VerdictCeiling::ABOVE_CEILING],
    'povolení jiného typu' => [fn () => GrantedAreas::install(true, onlyType: IssueInvoice::class), SIGNATURE_CUSTOMER_A, SIGNATURE_CUSTOMER_A, VerdictCeiling::ABOVE_CEILING],
]);
