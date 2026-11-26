<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\BankAccounts\BankAccountsTool;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\ProposeBankAccount\ProposeBankAccountTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Company\BankAccounts\InvalidAccountNumber;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Commands\AddBankAccount\AddBankAccountCommand;
use App\Domain\Proposals\Commands\SetDefaultBankAccount\SetDefaultBankAccountCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;

/*
 * Bankovní účet firmy z rozhovoru (#1557) přes šev tahu s fake modelem: Bára zavolá `propose_bank_account` s číslem,
 * jak ho řekl řemeslník, a účet se přidá nebo stane výchozím až po souhlasu s podpisem zařízení. Že model číslo
 * z věty přepíše správně a doptá se, měří eval (TODO(#1561)).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „účet mám 2000145399/0800“, firma bez účtu | karta s podpisem „Přidat účet … jako výchozí?“ s IBAN; nic se nezapíše, ani s povolenou oblastí |
 * | řemeslník kartu schválí s podpisem | účet je výchozí s IBAN, porada ví o jednom výchozím účtu |
 * | souhlas bez podpisu | nic se nezapíše |
 * | neplatné číslo | karta nevznikne, Bára dostane důvod `invalid_account_number` a má se zeptat znovu |
 * | účet už firma má, není výchozí | karta nevznikne, Bára má nabídnout výchozí; s `make_default` karta „Nastavit … jako výchozí?“ |
 * | účet už firma má a je výchozí | karta nevznikne, není co měnit |
 * | firma má výchozí, řemeslník neřekl, jestli nový má být výchozí | karta nevznikne, Bára se zeptá |
 * | druhý účet jen přidat | karta „Výchozí zůstane …“, po souhlasu má firma dva účty a výchozí původní |
 * | mezitím jiná změna firmy | souhlas skončí konfliktem verze, nic se nezapíše |
 * | „jaký mám účet?“ | `list_bank_accounts`: čísla, IBAN a výchozí; bez účtů věta, že firma účet nemá |
 * | Bára si chce zapamatovat číslo účtu | paměť nevznikne, Bára dostane, že účet je ve firmě |
 * | zákaznický tah | nástroje nejsou (ToolCatalogTest) |
 */

uses(CleanDatabase::class);

const FIRST_ACCOUNT = '2000145399/0800';

const FIRST_IBAN = 'CZ7908000000002000145399';

const SECOND_ACCOUNT = '123/0600';

const SECOND_IBAN = 'CZ9106000000000000000123';

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    // Řemeslník napíše větu a Bára zavolá nástroj; vrátí výsledek nástroje [text, chyba].
    $this->call = function (string $tool, array $input, string $said = 'Účet mám 2000145399/0800.'): array {
        $model = TradesmanTurns::ask($this->scene, $said, [Reply::withToolCall($tool, $input, id: 'call_bank'), Reply::withText('Hotovo.')]);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->propose = fn (array $input): array => ($this->call)(ProposeBankAccountTool::NAME, $input);
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' in (?, ?)", [AddBankAccountCommand::NAME, SetDefaultBankAccountCommand::NAME])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true), 'hash' => $card->payload_hash])->all());
    $this->accounts = fn (): array => CompanyContext::run($this->scene->company->id, fn () => BankAccount::query()->orderBy('iban')->get()
        ->map(fn (BankAccount $account) => [$account->snapshot()['number'], $account->iban, $account->is_default])->all());
    // Řemeslník kartu schválí skutečným klíčem zařízení, nebo bez podpisu.
    $this->approve = function (bool $signed = true): void {
        $card = array_values(array_filter(($this->cards)(), fn (array $card) => $card['outcome'] === null))[0];
        $signature = DeviceKey::registeredFor($this->scene->workerId)->sign(ProposalSignature::message($this->scene->company->id, $card['id'], $card['hash'], ['decision' => 'approve']));
        Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => 'approve'], $signed ? new DeviceSignature($card['hash'], $signature) : null);
        Turns::drainEvents();
    };
    // Účet, který firma už má, zapsaný mimo rozhovor.
    $this->seed = function (string $number, bool $default): void {
        DB::connection(Connections::OWNER)->table('company_bank_accounts')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $this->scene->company->id, ...BankAccount::columns(CzechAccountNumber::parse($number)),
            'is_default' => $default, 'created_at' => now(), 'updated_at' => now(),
        ]);
    };
});

afterEach(fn () => Turns::repairInserts());

it('účet z věty: karta s podpisem, číslem a IBAN; nic se nezapíše, ani s povolenou oblastí', function (bool $granted) {
    GrantedAreas::install($granted);

    $result = ($this->propose)(['account_number' => '2000145399 / 0800', 'make_default' => null]);
    [$card] = ($this->cards)();

    expect($result)->toBe([ProposeDecision::PENDING, false])
        ->and($card['payload']['text'])->toBe('Přidat účet 2000145399/0800 (IBAN CZ79 0800 0000 0020 0014 5399) jako výchozí? Zákazníci na něj budou platit na dalších dokladech.')
        ->and($card['payload']['command']['input'])->toMatchArray(['account_number' => FIRST_ACCOUNT, 'make_default' => true])
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('id', $card['id'])->value('requires_signature')))->toBeTrue()
        ->and(($this->accounts)())->toBe([]);
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('po souhlasu s podpisem je účet výchozí a porada ví, že firma účet má', function () {
    ($this->propose)(['account_number' => FIRST_ACCOUNT]);

    ($this->approve)();
    $known = Dossiers::of($this->scene->company, CueSubject::COMPANY, $this->scene->company->id)['who']['known_so_far'];

    expect(($this->accounts)())->toBe([[FIRST_ACCOUNT, FIRST_IBAN, true]])
        ->and(($this->cards)()[0]['outcome'])->toBe('approved')
        ->and([$known['bank_accounts'], $known['default_bank_account']])->toBe([1, true]);
});

it('souhlas bez podpisu účet nepřidá', function () {
    ($this->propose)(['account_number' => FIRST_ACCOUNT]);

    ($this->approve)(false);

    expect(($this->accounts)())->toBe([]);
});

it('neplatné číslo kartu nezaloží a Bára ví proč', function () {
    $result = ($this->propose)(['account_number' => '2000145398/0800']);

    expect($result)->toBe([ProposeBankAccountTool::NOT_PROPOSED.InvalidAccountNumber::create()->getMessage().ProposeBankAccountTool::INVALID, true])
        ->and(($this->cards)())->toBe([]);
});

it('účet, který firma má: bez výchozího Bára nabídne výchozí, s ním karta změny výchozího a po souhlasu platí', function () {
    ($this->seed)(SECOND_ACCOUNT, true);
    ($this->seed)(FIRST_ACCOUNT, false);

    $offer = ($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => null]);
    $proposed = ($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => true]);
    [$card] = ($this->cards)();
    ($this->approve)();

    expect($offer)->toBe([ProposeBankAccountTool::NOT_PROPOSED.ProposeBankAccountTool::EXISTS, true])
        ->and($proposed)->toBe([ProposeDecision::PENDING, false])
        ->and($card['payload']['text'])->toBe('Nastavit účet 2000145399/0800 (IBAN CZ79 0800 0000 0020 0014 5399) jako výchozí? Zákazníci na něj budou platit na dalších dokladech místo na 123/0600.')
        ->and(($this->accounts)())->toBe([[FIRST_ACCOUNT, FIRST_IBAN, true], [SECOND_ACCOUNT, SECOND_IBAN, false]]);
});

it('výchozí účet znovu: není co měnit', function () {
    ($this->seed)(FIRST_ACCOUNT, true);

    expect(($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => true]))->toBe([ProposeBankAccountTool::NOT_PROPOSED.ProposeBankAccountTool::ALREADY_DEFAULT, true])
        ->and(($this->cards)())->toBe([]);
});

it('druhý účet: bez řečeného výchozího se Bára zeptá, „jen přidat“ nechá výchozí původní', function () {
    ($this->seed)(SECOND_ACCOUNT, true);

    $asked = ($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => null]);
    ($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => false]);
    [$card] = ($this->cards)();
    ($this->approve)();

    expect($asked)->toBe([ProposeBankAccountTool::NOT_PROPOSED.sprintf(ProposeBankAccountTool::ASK_DEFAULT, SECOND_ACCOUNT), true])
        ->and($card['payload']['text'])->toBe('Přidat účet 2000145399/0800 (IBAN CZ79 0800 0000 0020 0014 5399)? Výchozí zůstane 123/0600.')
        ->and(($this->accounts)())->toBe([[FIRST_ACCOUNT, FIRST_IBAN, false], [SECOND_ACCOUNT, SECOND_IBAN, true]]);
});

it('druhý návrh, než řemeslník rozhodne, starou kartu nahradí', function () {
    ($this->propose)(['account_number' => SECOND_ACCOUNT]);

    $result = ($this->propose)(['account_number' => FIRST_ACCOUNT]);

    expect($result)->toBe([ProposeDecision::PENDING.' '.CommandCards::REPLACED, false])
        ->and(array_map(fn (array $card) => [$card['payload']['command']['input']['account_number'], $card['outcome']], ($this->cards)()))
        ->toBe([[SECOND_ACCOUNT, SettlementOutcome::Withdrawn->value], [FIRST_ACCOUNT, null]]);
});

it('karta, kterou předběhla jiná změna firmy, po souhlasu nic nezapíše', function () {
    ($this->propose)(['account_number' => FIRST_ACCOUNT]);
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update(['address_city' => 'Brno', 'version' => DB::raw('version + 1')]);

    ($this->approve)();

    expect(($this->accounts)())->toBe([])
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Failed->value);
});

it('„jaký mám účet?“: účty s IBAN a výchozím, bez účtů věta, že firma žádný nemá', function () {
    $none = ($this->call)(BankAccountsTool::NAME, [], 'Jaký mám účet?');
    ($this->seed)(FIRST_ACCOUNT, true);
    ($this->seed)(SECOND_ACCOUNT, false);

    [$listed, $error] = ($this->call)(BankAccountsTool::NAME, [], 'Jaký mám účet?');

    expect($none)->toBe([BankAccountsTool::NONE, false])
        ->and($error)->toBeFalse()
        ->and($listed)->toContain('"accounts":[{"number":"2000145399/0800","iban":"'.FIRST_IBAN.'","default":true},{"number":"123/0600","iban":"'.SECOND_IBAN.'","default":false}]');
});

it('číslo účtu Bára do paměti nezapíše a rozměr s lomítkem ano', function () {
    $input = ['subject' => 'tradesman', 'kind' => 'fact', 'affects_customer_or_money' => false, 'about_money' => false];

    $account = ($this->call)(RememberTool::NAME, [...$input, 'text' => 'Platí se mu na 2000145399/0800.'], 'Pamatuj si můj účet.');
    $iban = ($this->call)(RememberTool::NAME, [...$input, 'text' => 'IBAN má CZ79 0800 0000 0020 0014 5399.'], 'Pamatuj si můj IBAN.');
    $size = ($this->call)(RememberTool::NAME, [...$input, 'text' => 'Dlaždice 1100/2000 bere jen od Siko.'], 'Pamatuj si to.');

    expect([$account, $iban])->each->toBe([RememberTool::BANK_ACCOUNT, true])
        ->and($size[1])->toBeFalse();
});
