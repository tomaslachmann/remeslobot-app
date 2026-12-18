<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\BankAccounts\BankAccountsTool;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\ProposeBankAccount\Operations\Add\AddOperation;
use App\Domain\Assistant\Tools\ProposeBankAccount\ProposeBankAccountTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Company\BankAccounts\AccountNumberMentions;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Company\BankAccounts\InvalidAccountNumber;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Commands\AddBankAccount\AddBankAccountCommand;
use App\Domain\Proposals\Commands\SetDefaultBankAccount\SetDefaultBankAccountCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardInResults;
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
 * | první účet s `make_default: false` | karta i zápis jako výchozí (první účet je výchozí vždy) |
 * | souhlas bez podpisu (i s povolenou oblastí), u přidání i změny výchozího | nic se nezapíše |
 * | řečený český IBAN | karta s číslem účtu i IBAN jako u čísla |
 * | IBAN jiné země | karta nevznikne, důvod `foreign_account` |
 * | neplatné číslo | karta nevznikne, Bára dostane důvod `invalid_account_number` a má se zeptat znovu |
 * | účet už firma má, není výchozí | karta nevznikne, Bára má nabídnout výchozí; s `make_default` karta „Nastavit … jako výchozí?“ |
 * | karta přidání účtu, který firma má, založená mimo nástroj | ověření příkazu ji odmítne (`bank_account_exists`) |
 * | účet už firma má a je výchozí | karta nevznikne, není co měnit |
 * | firma má výchozí, řemeslník neřekl, jestli nový má být výchozí | karta nevznikne, Bára se zeptá |
 * | druhý účet jen přidat | karta „Výchozí zůstane …“, po souhlasu má firma dva účty a výchozí původní |
 * | dva účty v jedné větě (dvě volání) | druhá karta nahradí první; Bára dostane, že na kartě je jen jeden účet a na druhý se má zeptat |
 * | mezitím jiná změna firmy, u přidání i změny výchozího | souhlas skončí konfliktem verze, nic se nezapíše |
 * | karta přidání výchozího a karta změny výchozího schválené po sobě | první projde, druhá skončí konfliktem verze; výchozí je právě jeden |
 * | „jaký mám účet?“ | `list_bank_accounts`: čísla, IBAN a výchozí; bez účtů věta, že firma účet nemá |
 * | Bára si chce zapamatovat číslo účtu nebo IBAN (i jako dohodu) | paměť nevznikne, Bára dostane, kde účty jsou; „faktury číslujeme 123/2025“ se uloží |
 * | zákaznický tah | nástroje nejsou (ToolCatalogTest) |
 */

uses(CleanDatabase::class);

const FIRST_ACCOUNT = '2000145399/0800';

const FIRST_IBAN = 'CZ7908000000002000145399';

const SECOND_ACCOUNT = '123/0600';

const SECOND_IBAN = 'CZ9106000000000000000123';

const THIRD_ACCOUNT = '19-2000145399/0800';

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
    $this->propose = fn (array $input): array => ($this->call)(ProposeBankAccountTool::NAME, ['operation' => AddOperation::NAME, ...$input]);
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' in (?, ?)", [AddBankAccountCommand::NAME, SetDefaultBankAccountCommand::NAME])
        // Karty vznikají ve stejném čase, `created_at` pořadí neurčí: stažená první, pak přidání před změnou výchozího.
        ->orderBy('created_at')->orderByRaw('(status = ?) desc', ['withdrawn'])->orderByRaw("payload->'command'->>'type'")->get()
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

    expect($result)->toBe([CardInResults::said($card['payload']['text']), false])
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

it('první účet s „jen přidat“ je stejně výchozí', function () {
    ($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => false]);
    [$card] = ($this->cards)();
    ($this->approve)();

    expect($card['payload']['command']['input']['make_default'])->toBeTrue()
        ->and($card['payload']['text'])->toEndWith('jako výchozí? Zákazníci na něj budou platit na dalších dokladech.')
        ->and(($this->accounts)())->toBe([[FIRST_ACCOUNT, FIRST_IBAN, true]]);
});

it('souhlas bez podpisu nic nezapíše, ani s povolenou oblastí: přidání ani změna výchozího', function (bool $existing, bool $granted) {
    GrantedAreas::install($granted);
    if ($existing) {
        ($this->seed)(SECOND_ACCOUNT, true);
        ($this->seed)(FIRST_ACCOUNT, false);
    }
    $before = ($this->accounts)();

    ($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => true]);
    ($this->approve)(false);

    expect(($this->accounts)())->toBe($before)
        ->and(($this->cards)()[0]['payload']['command']['type'])->toBe($existing ? SetDefaultBankAccountCommand::NAME : AddBankAccountCommand::NAME);
})->with(['přidání' => [false], 'změna výchozího' => [true]])->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('řečený český IBAN dá kartu s číslem i IBAN, cizí IBAN kartu nezaloží', function () {
    $czech = ($this->propose)(['account_number' => 'CZ79 0800 0000 0020 0014 5399']);
    [$card] = ($this->cards)();
    $foreign = ($this->propose)(['account_number' => 'DE89 3704 0044 0532 0130 00']);

    expect($czech)->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['payload']['text'])->toBe('Přidat účet 2000145399/0800 (IBAN CZ79 0800 0000 0020 0014 5399) jako výchozí? Zákazníci na něj budou platit na dalších dokladech.')
        ->and($card['payload']['command']['input']['account_number'])->toBe(FIRST_ACCOUNT)
        ->and($foreign[1])->toBeTrue()
        ->and($foreign[0])->toStartWith(ProposeBankAccountTool::NOT_PROPOSED.'Účet v jiné zemi')
        ->and(count(($this->cards)()))->toBe(1);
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
    $signed = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('id', $card['id'])->value('requires_signature'));
    ($this->approve)();

    expect($offer)->toBe([ProposeBankAccountTool::NOT_PROPOSED.AddOperation::EXISTS, true])
        ->and($proposed)->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($signed)->toBeTrue()
        ->and($card['payload']['text'])->toBe('Nastavit účet 2000145399/0800 (IBAN CZ79 0800 0000 0020 0014 5399) jako výchozí? Zákazníci na něj budou platit na dalších dokladech místo na 123/0600.')
        ->and(($this->accounts)())->toBe([[FIRST_ACCOUNT, FIRST_IBAN, true], [SECOND_ACCOUNT, SECOND_IBAN, false]]);
});

// Duplikát hlídá i příkaz sám, nejen nástroj: návrh se ověřuje při každém založení karty (RaiseProposal).
it('karta přidání účtu, který firma má, neprojde ověřením příkazu', function () {
    ($this->seed)(FIRST_ACCOUNT, true);

    expect(fn () => CompanyContext::run($this->scene->company->id, fn () => app(AddBankAccountCommand::class)
        ->validate(AddBankAccountCommand::input(1, FIRST_ACCOUNT, false), new SubjectRef(ConversationTurnSubject::NAME, (string) Str::uuid7()))))
        ->toThrow(Rejection::class, 'Tenhle účet už firma má.');
});

it('výchozí účet znovu: není co měnit', function () {
    ($this->seed)(FIRST_ACCOUNT, true);

    expect(($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => true]))->toBe([ProposeBankAccountTool::NOT_PROPOSED.AddOperation::ALREADY_DEFAULT, true])
        ->and(($this->cards)())->toBe([]);
});

it('druhý účet: bez řečeného výchozího se Bára zeptá, „jen přidat“ nechá výchozí původní', function () {
    ($this->seed)(SECOND_ACCOUNT, true);

    $asked = ($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => null]);
    ($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => false]);
    [$card] = ($this->cards)();
    ($this->approve)();

    expect($asked)->toBe([ProposeBankAccountTool::NOT_PROPOSED.sprintf(AddOperation::ASK_DEFAULT, SECOND_ACCOUNT), true])
        ->and($card['payload']['text'])->toBe('Přidat účet 2000145399/0800 (IBAN CZ79 0800 0000 0020 0014 5399)? Výchozí zůstane 123/0600.')
        ->and(($this->accounts)())->toBe([[FIRST_ACCOUNT, FIRST_IBAN, false], [SECOND_ACCOUNT, SECOND_IBAN, true]]);
});

it('dva účty po sobě: druhá karta nahradí první a Bára ví, na který se zeptat', function () {
    ($this->propose)(['account_number' => SECOND_ACCOUNT]);

    $result = ($this->propose)(['account_number' => FIRST_ACCOUNT]);

    // Text nové karty (jen první účet), pak věta o stažené kartě druhého účtu.
    expect($result)->toBe([CardInResults::said(($this->cards)()[1]['payload']['text'], ProposeDecision::PENDING.' '.CommandCards::REPLACED).' '.sprintf(ProposeBankAccountTool::REPLACED_ACCOUNT, FIRST_ACCOUNT, SECOND_ACCOUNT), false])
        ->and(array_map(fn (array $card) => [$card['payload']['command']['input']['account_number'], $card['outcome']], ($this->cards)()))
        ->toBe([[SECOND_ACCOUNT, SettlementOutcome::Withdrawn->value], [FIRST_ACCOUNT, null]]);
});

it('karta, kterou předběhla jiná změna firmy, po souhlasu nic nezapíše: přidání ani změna výchozího', function (bool $existing) {
    if ($existing) {
        ($this->seed)(SECOND_ACCOUNT, true);
        ($this->seed)(FIRST_ACCOUNT, false);
    }
    $before = ($this->accounts)();
    ($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => true]);
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update(['address_city' => 'Brno', 'version' => DB::raw('version + 1')]);

    ($this->approve)();

    expect(($this->accounts)())->toBe($before)
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Failed->value);
})->with(['přidání' => [false], 'změna výchozího' => [true]]);

it('přidání výchozího a změna výchozího schválené po sobě: druhá skončí konfliktem, výchozí je jeden', function () {
    ($this->seed)(SECOND_ACCOUNT, true);
    ($this->seed)(FIRST_ACCOUNT, false);
    ($this->propose)(['account_number' => THIRD_ACCOUNT, 'make_default' => true]);
    ($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => true]);

    ($this->approve)();
    ($this->approve)();
    $defaults = array_values(array_filter(($this->accounts)(), fn (array $account) => $account[2]));

    expect(array_map(fn (array $card) => [$card['payload']['command']['type'], $card['outcome']], ($this->cards)()))
        ->toBe([[AddBankAccountCommand::NAME, 'approved'], [SetDefaultBankAccountCommand::NAME, SettlementOutcome::Failed->value]])
        ->and(array_column($defaults, 0))->toBe([THIRD_ACCOUNT]);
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

it('číslo účtu Bára do paměti nezapíše, ani jako dohodu, a číslování faktur ano', function () {
    $input = ['subject' => 'tradesman', 'kind' => 'fact', 'affects_customer_or_money' => false, 'about_money' => false];

    $account = ($this->call)(RememberTool::NAME, [...$input, 'text' => 'Platí se mu na 2000145399 / 0800.'], 'Pamatuj si můj účet.');
    $iban = ($this->call)(RememberTool::NAME, [...$input, 'text' => 'IBAN má CZ79 0800 0000 0020 0014 5399.'], 'Pamatuj si můj IBAN.');
    $agreement = ($this->call)(RememberTool::NAME, [...$input, 'affects_customer_or_money' => true, 'text' => 'Zákazníci mají platit na 2000145399/0800.'], 'Ať mi platí na můj účet.');
    $invoices = ($this->call)(RememberTool::NAME, [...$input, 'text' => 'Faktury číslujeme 123/2025.'], 'Pamatuj si to.');

    expect([$account, $iban, $agreement])->each->toBe([AccountNumberMentions::REFUSAL, true])
        ->and($invoices[1])->toBeFalse();
});

it('stejný účet podruhé druhou kartu nezaloží a výsledek nese text té první, ne jiné (#1696)', function () {
    ($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => null]);

    $again = ($this->propose)(['account_number' => FIRST_ACCOUNT, 'make_default' => null]);
    $cards = ($this->cards)();

    expect($cards)->toHaveCount(1)
        ->and($again)->toBe([CardInResults::said($cards[0]['payload']['text']), false]);
});
