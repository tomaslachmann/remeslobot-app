<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeCompanyDetails\ProposeCompanyDetailsTool;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\Ico;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\Actions\ConfirmSignedCompanyDetails;
use App\Domain\Company\Company;
use App\Domain\Company\Details\CompanyDetails;
use App\Domain\Proposals\Commands\SetCompanyDetails\SetCompanyDetailsCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;

/*
 * Podpis podle obsahu karty údajů firmy (#1498), zakladatel 25. 11. 2026: „Podpis jen DPH a IČO (Doporučeno)“. Karta,
 * která mění plátcovství DPH nebo IČO, chce podpis zařízení; jméno, sídlo, DIČ a údaj o zápisu jen souhlas.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „jsem plátce DPH, DIČ CZ7801011234“ (Bára pošle `vat_payer` a DIČ), i s povolenou oblastí | karta „neplátce → plátce“ s podpisem; nic se nezapíše |
 * | karta plátcovství schválená s podpisem | firma je plátce, zápis `ConfirmSignedCompanyDetails` za řemeslníka |
 * | karta plátcovství schválená bez podpisu | odpověď odmítnuta `signature_required`, nic se nezapíše, karta čeká dál |
 * | změna jen sídla | karta bez podpisu, souhlas bez podpisu zapíše |
 * | změna DIČ u plátce DPH (review #1496, kolo 2: DIČ v rozhodnutí není) | karta bez podpisu |
 * | karta z IČO: firma bez IČO dostane IČO (nic → IČO) | karta s podpisem, po podepsaném souhlasu má firma IČO |
 * | karta z IČO: firma IČO má a mění ho | karta s podpisem |
 * | parťák mimo kartu (i s povolenou oblastí) nebo nepodepsaný příkaz za řemeslníka mění či odebírá IČO nebo mění DPH | `signature_required`, nic se nezapíše |
 * | totéž volání za řemeslníka bez stropu (konzole, job), ne z trasy API | `signature_required` |
 * | karta s jiným nebo žádným IČO po údajích z registru | právní forma a činnosti z registru zmizí |
 * | trasy API (`PUT …/details`, `…/from-register`) | `signature_required`, viz `CompanyDetailsTest` |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->seedCompany = fn (array $columns) => DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update($columns);
    ($this->seedCompany)([
        'name' => 'Jan Hájek', 'ico' => '08812349', 'dic' => null, 'vat_payer' => false, 'address_street' => 'Dlouhá', 'address_building_number' => '12',
        'address_city' => 'Praha', 'address_postal_code' => '11000', 'address_country' => 'CZ', 'details_source' => 'register', 'details_confirmed_at' => now(),
    ]);
    Turns::drainEvents();
    $this->propose = function (array $input): void {
        TradesmanTurns::ask($this->scene, 'Jsem plátce DPH, DIČ CZ7801011234.', [Reply::withToolCall(ProposeCompanyDetailsTool::NAME, $input, id: 'call_company'), Reply::withText('Máš to na kartě.')]);
        Turns::drainEvents();
    };
    $this->card = fn (): array => (array) CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetCompanyDetailsCommand::NAME])
        ->where('status', '!=', 'withdrawn')->orderByDesc('created_at')->first(['id', 'status', 'outcome', 'payload', 'payload_hash', 'requires_signature']));
    $this->company = fn (): Company => CompanyContext::run($this->scene->company->id, fn () => Company::current());
    // Řemeslník kartu schválí skutečným klíčem zařízení, nebo bez podpisu.
    $this->approve = function (bool $signed) {
        $card = ($this->card)();
        $signature = DeviceKey::registeredFor($this->scene->workerId)->sign(ProposalSignature::message($this->scene->company->id, $card['id'], $card['payload_hash'], ['decision' => 'approve']));
        $result = Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => 'approve'], $signed ? new DeviceSignature($card['payload_hash'], $signature) : null);
        Turns::drainEvents();

        return $result;
    };
    $this->invocations = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')
        ->whereIn('command_type', [ConfirmCompanyDetails::class, ConfirmSignedCompanyDetails::class])->get(['command_type', 'actor_kind', 'outcome'])->map(fn (object $row) => (array) $row)->all());
    // Karta s příkazem `set_company_details` založená mimo nástroj (IČO nástroj zatím nenabízí, TODO(#1497)).
    $this->raiseWith = function (?string $ico): void {
        $company = ($this->company)();
        $input = SetCompanyDetailsCommand::input($company->version, 'Jan Hájek', new BusinessAddress('Dlouhá', '12', 'Praha', '11000', 'CZ'), $ico, null, false, null);
        Proposals::approval($this->scene->company, Proposals::room($this->scene->company), ['type' => SetCompanyDetailsCommand::NAME, 'input' => $input], text: null);
    };
});

afterEach(fn () => Turns::repairInserts());

it('karta se změnou plátcovství DPH chce podpis a sama nic nezapíše, ani s povolenou oblastí', function (bool $granted) {
    GrantedAreas::install($granted);

    ($this->propose)(['vat_payer' => true, 'dic' => 'CZ7801011234']);
    $card = ($this->card)();

    expect($card['requires_signature'])->toBeTrue()
        ->and(json_decode($card['payload'], true)['text'])->toBe('Změnit údaje firmy? Mění se DIČ: nic → CZ7801011234; plátcovství DPH: neplátce → plátce.')
        ->and([($this->company)()->vat_payer, ($this->company)()->dic])->toBe([false, null]);
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('podepsaný souhlas zapíše plátcovství podepsanou akcí za řemeslníka', function () {
    ($this->propose)(['vat_payer' => true, 'dic' => 'CZ7801011234']);

    $result = ($this->approve)(true);

    expect($result->ok())->toBeTrue()
        ->and([($this->company)()->vat_payer, ($this->company)()->dic])->toBe([true, 'CZ7801011234'])
        ->and(($this->card)()['outcome'])->toBe('approved')
        ->and(($this->invocations)())->toBe([['command_type' => ConfirmSignedCompanyDetails::class, 'actor_kind' => 'tradesman', 'outcome' => 'ok']]);
});

it('souhlas bez podpisu kartu plátcovství neschválí a nic nezapíše, ani s povolenou oblastí', function (bool $granted) {
    GrantedAreas::install($granted);
    ($this->propose)(['vat_payer' => true, 'dic' => 'CZ7801011234']);

    $result = ($this->approve)(false);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, 'signature_required'])
        ->and(($this->company)()->vat_payer)->toBeFalse()
        ->and(($this->card)()['outcome'])->toBeNull()
        ->and(($this->invocations)())->toBe([]);
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('změna jen sídla nebo DIČ u plátce chce jen souhlas bez podpisu', function (array $seed, array $input, string $field, string $value) {
    ($this->seedCompany)($seed);

    ($this->propose)($input);
    $signature = ($this->card)()['requires_signature'];
    $result = ($this->approve)(false);

    expect($signature)->toBeFalse()
        ->and($result->ok())->toBeTrue()
        ->and(($this->company)()->{$field})->toBe($value)
        ->and(array_column(($this->invocations)(), 'command_type'))->toBe([ConfirmCompanyDetails::class]);
})->with([
    'sídlo' => [['dic' => null], ['address' => ['street' => 'Krátká', 'building_number' => '3', 'city' => 'Brno', 'postal_code' => '60200', 'country' => 'CZ']], 'address_city', 'Brno'],
    // Review #1496, kolo 2: zakladatel řekl „Podpis jen DPH a IČO“, DIČ v tom není.
    'DIČ u plátce DPH' => [['dic' => 'CZ7801011234', 'vat_payer' => true], ['dic' => 'CZ7801011235'], 'dic', 'CZ7801011235'],
]);

it('karta, která firmě dá nebo změní IČO, chce podpis a podepsaný souhlas ho zapíše', function (?string $before) {
    ($this->seedCompany)(['ico' => $before]);

    ($this->raiseWith)('27074358');
    $signature = ($this->card)()['requires_signature'];
    $unsigned = ($this->approve)(false);
    $signed = ($this->approve)(true);

    expect($signature)->toBeTrue()
        ->and($unsigned->data['code'] ?? null)->toBe('signature_required')
        ->and($signed->ok())->toBeTrue()
        ->and(($this->company)()->ico)->toBe('27074358');
})->with(['firma bez IČO' => [null], 'firma s jiným IČO' => ['08812349']]);

it('mimo podepsanou kartu IČO ani plátcovství DPH nezmění parťák ani nepodepsaný příkaz za řemeslníka', function (Closure $actor, array $change) {
    $company = ($this->company)();
    $details = CompanyDetails::told('Jan Hájek', array_key_exists('ico', $change) ? ($change['ico'] === null ? null : Ico::parse($change['ico'])) : Ico::parse('08812349'), $change['dic'] ?? null, $change['vat_payer'] ?? false, null, null);

    // Aktér dřív než `Actions`: povolená oblast se musí nainstalovat, než se sestaví politika rizika.
    $acting = $actor($this->scene->company->id, $this->scene->workerId);
    $result = app(Actions::class)->run($acting, new ConfirmCompanyDetails($details, $company->version), 'outside-card');

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, 'signature_required'])
        ->and([($this->company)()->ico, ($this->company)()->vat_payer])->toBe(['08812349', false]);
})->with([
    'parťák s povolenou oblastí' => [function (string $company, string $user): Actor {
        GrantedAreas::install(true);

        return GateCeiling::under(Actor::assistantFor($company, $user), ConfirmCompanyDetails::class, null);
    }],
    'parťák bez stropu' => [fn (string $company, string $user) => Actor::assistantFor($company, $user)],
    'příkaz za řemeslníka bez podpisu' => [fn (string $company, string $user) => Actor::tradesman($company, $user)->under(VerdictCeiling::explicit())],
    'řemeslník bez stropu' => [fn (string $company, string $user) => Actor::tradesman($company, $user)],
])->with([
    'jiné IČO' => [['ico' => '27074358']],
    'odebrání IČO (mutace #1803)' => [['ico' => null]],
    'plátce DPH' => [['vat_payer' => true, 'dic' => 'CZ7801011234']],
]);

it('karta s jiným nebo žádným IČO zahodí popis subjektu z registru', function (?string $ico) {
    ($this->seedCompany)(['legal_form' => '101', 'legal_form_name' => 'OSVČ', 'economic_activities' => json_encode([['code' => '43330', 'name' => 'Podlahy']])]);

    ($this->raiseWith)($ico);
    $result = ($this->approve)(true);
    $company = ($this->company)();

    expect($result->ok())->toBeTrue()
        ->and([$company->ico, $company->legal_form, $company->legal_form_name, $company->economic_activities])->toBe([$ico, null, null, null]);
})->with(['bez IČO' => [null], 'jiné IČO' => ['27074358']]);
