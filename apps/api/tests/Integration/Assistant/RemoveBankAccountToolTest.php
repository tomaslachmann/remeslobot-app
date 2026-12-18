<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\BankAccounts\BankAccountsTool;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\ProposeBankAccount\Operations\Add\AddOperation;
use App\Domain\Assistant\Tools\ProposeBankAccount\Operations\Remove\RemoveOperation;
use App\Domain\Assistant\Tools\ProposeBankAccount\ProposeBankAccountTool;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Company\BankAccounts\InvalidAccountNumber;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Commands\AddBankAccount\AddBankAccountCommand;
use App\Domain\Proposals\Commands\RemoveBankAccount\RemoveBankAccountCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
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
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;

/*
 * Zrušení bankovního účtu firmy z rozhovoru (#1558) přes šev tahu s fake modelem: Bára zavolá `propose_bank_account`
 * s operací `remove` a účet dostane stav zrušený až po souhlasu s podpisem zařízení. Zrušení je stav, ne smazání
 * (akce `RemoveBankAccount`, #82); že vystavené doklady nesou účet ve snímku a nemění se, a že bezhotovostní doklad
 * bez účtu skončí `bank_account_required`, ověřuje `RemoveBankAccountTest`. Že model z věty vybere správný účet, měří
 * eval `tradesman-bank-account-closed-none` (TODO(#1561): případ se zapsaným účtem).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „účet u České spořitelny už nemám“, není výchozí | karta s podpisem „Zrušit účet … (IBAN …)? Na další doklady už nepůjde, vystavené doklady se nemění.“; nic se nezmění, ani s povolenou oblastí |
 * | řemeslník kartu schválí s podpisem | účet je zrušený (řádek zůstává), `list_bank_accounts` ho neukáže, výchozí zůstane, v logu firmy `company.bank_account_removed` |
 * | souhlas bez podpisu (i s povolenou oblastí) | nic se nezmění |
 * | výchozí účet a firma má jiný | karta nevznikne, Bára dostane ostatní účty a má navrhnout jiný výchozí |
 * | jediný účet | karta s větou, že faktura převodem pak bez účtu nepůjde; po souhlasu firma účet nemá a porada to ví |
 * | účet, který firma nemá nebo už zrušila | karta nevznikne, Bára má přečíst účty a zeptat se |
 * | neplatné číslo | karta nevznikne, důvod `invalid_account_number` |
 * | dva účty po sobě | druhá karta nahradí první; Bára dostane, který účet se stáhl |
 * | mezitím jiná změna firmy | souhlas skončí konfliktem verze, nic se nezmění |
 * | týž účet po zrušení přidat znovu | karta přidání jako u nového účtu, po souhlasu je účet zase živý (nový řádek) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    // Řemeslník napíše větu a Bára zavolá nástroj; vrátí výsledek nástroje [text, chyba].
    $this->call = function (string $tool, array $input, string $said = 'Účet u České spořitelny už nemám.'): array {
        $model = TradesmanTurns::ask($this->scene, $said, [Reply::withToolCall($tool, $input, id: 'call_bank'), Reply::withText('Hotovo.')]);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->remove = fn (string $number): array => ($this->call)(ProposeBankAccountTool::NAME, ['operation' => RemoveOperation::NAME, 'account_number' => $number]);
    $this->cards = fn (string $command = RemoveBankAccountCommand::NAME): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [$command])
        ->orderBy('created_at')->orderByRaw('(status = ?) desc', ['withdrawn'])->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'signed' => $card->requires_signature, 'payload' => json_decode($card->payload, true), 'hash' => $card->payload_hash])->all());
    // Účty firmy podle čísla, živý před zrušeným: [číslo, výchozí, zrušený].
    $this->accounts = fn (): array => CompanyContext::run($this->scene->company->id, fn () => BankAccount::query()->orderBy('number')->orderByRaw('removed_at is not null')->get()
        ->map(fn (BankAccount $account) => [$account->snapshot()['number'], $account->is_default, $account->removed_at !== null])->all());
    // Řemeslník čekající kartu schválí skutečným klíčem zařízení, nebo bez podpisu.
    $this->approve = function (string $command = RemoveBankAccountCommand::NAME, bool $signed = true): void {
        $card = array_values(array_filter(($this->cards)($command), fn (array $card) => $card['outcome'] === null))[0];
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
    ($this->seed)('2000145399/0800', true);
});

afterEach(fn () => Turns::repairInserts());

it('vedlejší účet: karta s podpisem, číslem a IBAN; do souhlasu se nic nezmění, ani s povolenou oblastí', function (bool $granted) {
    GrantedAreas::install($granted);
    ($this->seed)('123/0800', false);

    $result = ($this->remove)('123 / 0800');
    [$card] = ($this->cards)();

    expect($result)->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['payload']['text'])->toBe('Zrušit účet 123/0800 (IBAN CZ38 0800 0000 0000 0000 0123)? Na další doklady už nepůjde, vystavené doklady se nemění.')
        ->and($card['signed'])->toBeTrue()
        ->and(($this->accounts)())->toBe([['123/0800', false, false], ['2000145399/0800', true, false]]);
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('po souhlasu s podpisem je účet zrušený, Bára ho mezi účty nevidí, výchozí zůstane a log firmy to ví', function () {
    ($this->seed)('123/0800', false);
    ($this->remove)('123/0800');
    $id = ($this->cards)()[0]['payload']['command']['input']['bank_account_id'];

    ($this->approve)();
    [$listed] = ($this->call)(BankAccountsTool::NAME, [], 'Jaký mám účet?');

    expect(($this->accounts)())->toBe([['123/0800', false, true], ['2000145399/0800', true, false]])
        ->and(($this->cards)()[0]['outcome'])->toBe('approved')
        ->and($listed)->toContain('"accounts":[{"number":"2000145399/0800"')->not->toContain('123/0800')
        ->and(array_column(CompanyActions::events($this->scene->company, 'company.bank_account_removed'), 'payload'))->toBe([['version' => 2, 'bank_account_id' => $id]]);
});

it('souhlas bez podpisu nic nezmění, ani s povolenou oblastí', function (bool $granted) {
    GrantedAreas::install($granted);
    ($this->seed)('123/0800', false);
    $before = ($this->accounts)();

    ($this->remove)('123/0800');
    ($this->approve)(signed: false);

    expect(($this->accounts)())->toBe($before);
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('výchozí účet vedle jiných: karta nevznikne a Bára má napřed navrhnout jiný výchozí', function () {
    ($this->seed)('123/0800', false);
    ($this->seed)('19-123/0800', false);

    $result = ($this->remove)('2000145399/0800');

    expect($result)->toBe([ProposeBankAccountTool::NOT_PROPOSED.sprintf(RemoveOperation::DEFAULT_WITH_OTHERS, '2000145399/0800', '123/0800, 19-123/0800'), true])
        ->and(($this->cards)())->toBe([]);
});

it('jediný účet: karta řekne, že faktura převodem pak bez účtu nepůjde; po souhlasu firma účet nemá', function () {
    $result = ($this->remove)('2000145399/0800');
    [$card] = ($this->cards)();
    ($this->approve)();
    $known = Dossiers::of($this->scene->company, CueSubject::COMPANY, $this->scene->company->id)['who']['known_so_far'];

    expect($result)->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['payload']['text'])->toBe('Zrušit účet 2000145399/0800 (IBAN CZ79 0800 0000 0020 0014 5399)? Na další doklady už nepůjde, vystavené doklady se nemění. '
            .'Je to jediný účet firmy: fakturu převodem pak nepůjde vystavit, dokud nepřidáš jiný účet.')
        ->and(($this->accounts)())->toBe([['2000145399/0800', false, true]])
        ->and([$known['bank_accounts'], $known['default_bank_account']])->toBe([0, false])
        ->and(($this->call)(BankAccountsTool::NAME, [], 'Jaký mám účet?'))->toBe([BankAccountsTool::NONE, false]);
});

it('účet, který firma nemá nebo už zrušila, ani neplatné číslo kartu nezaloží', function () {
    $foreign = ($this->remove)('123/0800');
    ($this->remove)('2000145399/0800');
    ($this->approve)();
    $removed = ($this->remove)('2000145399/0800');
    $invalid = ($this->remove)('2000145398/0800');

    expect([$foreign, $removed])->each->toBe([ProposeBankAccountTool::NOT_PROPOSED.RemoveOperation::NOT_HELD, true])
        ->and($invalid)->toBe([ProposeBankAccountTool::NOT_PROPOSED.InvalidAccountNumber::create()->getMessage().ProposeBankAccountTool::INVALID, true])
        ->and(($this->cards)())->toHaveCount(1);
});

it('dva účty po sobě: druhá karta nahradí první a Bára ví, na který se zeptat', function () {
    ($this->seed)('123/0800', false);
    ($this->seed)('19-123/0800', false);
    ($this->remove)('123/0800');

    $result = ($this->remove)('19-123/0800');
    $cards = ($this->cards)();

    expect($result)->toBe([CardInResults::said($cards[1]['payload']['text'], ProposeDecision::PENDING.' '.CommandCards::REPLACED).' '.sprintf(ProposeBankAccountTool::REPLACED_ACCOUNT, '19-123/0800', '123/0800'), false])
        ->and(array_column($cards, 'outcome'))->toBe([SettlementOutcome::Withdrawn->value, null]);
});

it('karta, kterou předběhla jiná změna firmy, po souhlasu nic nezmění', function () {
    ($this->seed)('123/0800', false);
    $before = ($this->accounts)();
    ($this->remove)('123/0800');
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update(['address_city' => 'Brno', 'version' => DB::raw('version + 1')]);

    ($this->approve)();

    expect(($this->accounts)())->toBe($before)
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Failed->value);
});

it('týž účet po zrušení jde přidat znovu kartou přidání jako nový účet', function () {
    ($this->seed)('123/0800', false);
    ($this->remove)('123/0800');
    ($this->approve)();

    $again = ($this->call)(ProposeBankAccountTool::NAME, ['operation' => AddOperation::NAME, 'account_number' => '123/0800', 'make_default' => false], 'Ten účet 123/0800 zase mám.');
    [$card] = ($this->cards)(AddBankAccountCommand::NAME);
    ($this->approve)(AddBankAccountCommand::NAME);

    expect($again)->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['payload']['text'])->toBe('Přidat účet 123/0800 (IBAN CZ38 0800 0000 0000 0000 0123)? Výchozí zůstane 2000145399/0800.')
        ->and(($this->accounts)())->toBe([['123/0800', false, false], ['123/0800', false, true], ['2000145399/0800', true, false]]);
});
