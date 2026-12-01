<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\ProposeCompanyDetails\ProposeCompanyDetailsTool;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\SetCompanyDetails\SetCompanyDetailsCommand;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Údaje firmy v rozhovoru (#1474): Bára je navrhne nástrojem `propose_company_details` a zapíše je až souhlas
 * řemeslníka na kartě (`set_company_details` → `ConfirmCompanyDetails`). Co Bára nepošle, zůstane, jak to firma má.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | údaj o zápisu chybí, řemeslník ho Báře řekne | karta jen se změnou „zápis v rejstříku: nic → …“; po souhlasu je údaj u firmy, právní forma z registru zůstane |
 * | řemeslník kartu odmítne | nic se nezapíše, karta je odmítnutá |
 * | údaje se mezitím změnily jinde (jiná verze) | příkaz se neprovede, karta je neprovedená a Bára uslyší proč |
 * | Bára pošle celé nové sídlo a DIČ jako null | karta ukáže staré → nové u sídla i DIČ, jméno na ní není |
 * | neúplné sídlo, změna IČO či plátcovství DPH, plátce bez DIČ, neplatné DIČ, nic se nemění | karta nevznikne a model ví proč |
 * | druhý návrh, než řemeslník rozhodne | starou kartu nahradí |
 *
 * Karty se řadí stažená první, pak podle vzniku: dva návrhy vznikají ve stejném čase, `created_at` pořadí neurčí.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update([
        'name' => 'Jan Hájek', 'ico' => '08812349', 'dic' => null, 'vat_payer' => false, 'legal_form' => '101',
        'legal_form_name' => 'Fyzická osoba podnikající dle živnostenského zákona', 'address_street' => 'Dlouhá', 'address_building_number' => '12',
        'address_city' => 'Praha', 'address_postal_code' => '11000', 'address_country' => 'CZ', 'details_source' => 'register', 'details_confirmed_at' => now(),
    ]);
    Turns::drainEvents();
    $this->entry = 'Fyzická osoba zapsaná v živnostenském rejstříku, ÚMČ Praha 1';
    $this->propose = function (array $input) {
        $model = TradesmanTurns::ask($this->scene, 'Na fakturu patří i zápis v rejstříku.', [Reply::withToolCall(ProposeCompanyDetailsTool::NAME, $input, id: 'call_company'), Reply::withText('Máš to na kartě.')]);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetCompanyDetailsCommand::NAME])->orderByRaw('(status = ?) desc', [ProposalStatus::Withdrawn->value])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());
    $this->company = fn (): Company => CompanyContext::run($this->scene->company->id, fn () => Company::current());
    $this->answer = function (string $decision, int $card = 0): void {
        Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[$card]['id'], ['decision' => $decision]);
        Turns::drainEvents();
    };
});

afterEach(fn () => Turns::repairInserts());

it('údaj o zápisu řečený Báře: karta jen se změnou, nic se nezapíše, ani s povolenou oblastí', function (bool $granted) {
    GrantedAreas::install($granted);
    $version = ($this->company)()->version;

    $result = ($this->propose)(['registry_entry' => $this->entry]);
    [$card] = ($this->cards)();

    expect($result)->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['payload']['text'])->toBe('Změnit údaje firmy? Mění se zápis v rejstříku: nic → '.$this->entry.'.')
        ->and($card['payload']['command'])->toEqual(['type' => SetCompanyDetailsCommand::NAME, 'input' => [
            'expected_version' => $version, 'name' => 'Jan Hájek', 'street' => 'Dlouhá', 'building_number' => '12', 'city' => 'Praha', 'postal_code' => '11000',
            'country' => 'CZ', 'ico' => '08812349', 'dic' => null, 'vat_payer' => false, 'registry_entry' => $this->entry,
        ]])
        ->and(($this->company)()->registry_entry)->toBeNull();
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('po souhlasu je údaj u firmy jako řečený řemeslníkem a popis subjektu z registru zůstane', function () {
    ($this->propose)(['registry_entry' => $this->entry]);

    ($this->answer)('approve');
    $company = ($this->company)();
    [$invocation] = CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('command_type', ConfirmCompanyDetails::class)->get()->all());

    expect([$invocation->actor_kind, $invocation->actor_id, $invocation->outcome])->toBe(['tradesman', $this->scene->workerId, 'ok'])
        ->and([$company->registry_entry, $company->registry_entry_source?->value, $company->details_source?->value])->toBe([$this->entry, 'manual', 'manual'])
        ->and([$company->name, $company->ico, $company->address_city, $company->legal_form, $company->legal_form_name])
        ->toBe(['Jan Hájek', '08812349', 'Praha', '101', 'Fyzická osoba podnikající dle živnostenského zákona'])
        ->and(($this->cards)()[0]['outcome'])->toBe('approved');
});

it('odmítnutá karta nic nezapíše', function () {
    ($this->propose)(['registry_entry' => $this->entry]);

    ($this->answer)('decline');

    expect(($this->company)()->registry_entry)->toBeNull()
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Declined->value);
});

it('karta, kterou předběhla změna údajů jinde, po souhlasu nic nepřepíše', function () {
    ($this->propose)(['registry_entry' => $this->entry]);
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update(['address_city' => 'Brno', 'version' => DB::raw('version + 1')]);

    ($this->answer)('approve');

    $said = array_values(array_filter(TradesmanTurns::entries($this->scene), fn (array $entry) => $entry[0] === 'text_user'));

    expect([($this->company)()->registry_entry, ($this->company)()->address_city])->toBe([null, 'Brno'])
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Failed->value)
        ->and(end($said)[1]['text'])->toBe('Schváleno, ale nešlo to: mezitím se to změnilo.');
});

it('karta ukáže u nového sídla a smazaného DIČ staré → nové, nezměněné jméno ne', function () {
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update(['dic' => 'CZ7801011234']);

    ($this->propose)(['dic' => null, 'address' => ['street' => 'Krátká', 'building_number' => '3', 'city' => 'Brno', 'postal_code' => '60200', 'country' => 'CZ']]);
    ($this->answer)('approve');

    expect(($this->cards)()[0]['payload']['text'])->toBe('Změnit údaje firmy? Mění se sídlo: Dlouhá 12, 11000 Praha, CZ → Krátká 3, 60200 Brno, CZ; DIČ: CZ7801011234 → nic.')
        ->and([($this->company)()->dic, ($this->company)()->address_city, ($this->company)()->name])->toBe([null, 'Brno', 'Jan Hájek']);
});

it('neplatné nebo prázdné údaje kartu nezaloží a model ví proč', function (array $input, string $result) {
    GrantedAreas::install(true);

    expect(($this->propose)($input))->toBe([$result, true])
        ->and(($this->cards)())->toBe([]);
})->with([
    'sídlo bez PSČ a státu' => [['address' => ['street' => 'Krátká', 'building_number' => '5', 'city' => 'Brno']], 'Vstup nástroje neodpovídá schématu, nic se neprovedlo. Oprav ho a zavolej nástroj znovu: /address: The required properties (postal_code) are missing'],
    'sídlo s prázdnou částí' => [['address' => ['street' => 'Krátká', 'building_number' => '5', 'city' => 'Brno', 'postal_code' => ' ', 'country' => 'CZ']], 'Nic se nenavrhlo: Sídlo pošli celé, chybí: postal_code.'],
    'DIČ jiného tvaru' => [['dic' => '7801011234'], 'Nic se nenavrhlo: DIČ nemá tvar CZ a 8 až 10 číslic.'],
    'nic se nemění' => [['name' => 'Jan Hájek'], 'Nic se nenavrhlo: Údaje firmy už jsou zapsané přesně takhle, není co měnit.'],
    // Délku hlídá už schéma nástroje; příkaz ji ověří znovu při souhlasu.
    'dlouhý údaj o zápisu' => [['registry_entry' => str_repeat('a', 201)], 'Vstup nástroje neodpovídá schématu, nic se neprovedlo. Oprav ho a zavolej nástroj znovu: /registry_entry: Maximum string length is 200, found 201'],
]);

it('plátce DPH DIČ smazat nemůže: karta nevznikne a model ví proč', function () {
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update(['dic' => 'CZ7801011234', 'vat_payer' => true]);

    expect(($this->propose)(['dic' => null]))->toBe(['Nic se nenavrhlo: Plátce DPH potřebuje DIČ. Údaje jde zadat ručně.', true])
        ->and(($this->cards)())->toBe([]);
});

it('změnu IČO a plátcovství DPH příkaz odmítne, i kdyby ji karta nesla', function (array $change, string $reason) {
    $company = ($this->company)();
    $input = [...SetCompanyDetailsCommand::input($company->version, 'Jan Hájek', new BusinessAddress('Dlouhá', '12', 'Praha', '11000', 'CZ'), '08812349', null, false, null), ...$change];

    // Pojistka mimo schéma nástroje (TODO(#1497), TODO(#1498)).
    expect(fn () => CompanyContext::run($this->scene->company->id, fn () => app(SetCompanyDetailsCommand::class)->validate($input, new SubjectRef(ConversationSubject::NAME, $this->scene->workerId))))
        ->toThrow(Rejection::class, $reason);
})->with([
    'jiné IČO' => [['ico' => '27074358'], 'IČO se kartou údajů nemění'],
    'plátce DPH' => [['vat_payer' => true, 'dic' => 'CZ7801011234'], 'Plátcovství DPH se kartou zatím nemění'],
]);

it('druhý návrh starou kartu nahradí a po souhlasu se zapíše jen nový', function () {
    ($this->propose)(['registry_entry' => $this->entry]);

    $result = ($this->propose)(['registry_entry' => 'Fyzická osoba zapsaná v živnostenském rejstříku.']);
    ($this->answer)('approve', 1);

    expect($result)->toBe([CardInResults::said(($this->cards)()[1]['payload']['text'], ProposeDecision::PENDING.' '.CommandCards::REPLACED), false])
        ->and(array_column(($this->cards)(), 'outcome'))->toBe(['withdrawn', 'approved'])
        ->and(($this->company)()->registry_entry)->toBe('Fyzická osoba zapsaná v živnostenském rejstříku.');
});

it('stejný návrh podruhé druhou kartu nezaloží a výsledek nese text té první (#1696)', function () {
    ($this->propose)(['registry_entry' => $this->entry]);

    $again = ($this->propose)(['registry_entry' => $this->entry]);
    $cards = ($this->cards)();

    expect($cards)->toHaveCount(1)
        ->and($again)->toBe([CardInResults::said($cards[0]['payload']['text']), false]);
});
