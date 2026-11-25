<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\ProposeCompanyDetails\ProposeCompanyDetailsTool;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\SetCompanyDetails\SetCompanyDetailsCommand;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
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
 * | údaj o zápisu chybí, řemeslník ho Báře řekne | karta s celými údaji po změně; po souhlasu je údaj u firmy, právní forma z registru zůstane |
 * | řemeslník kartu odmítne | nic se nezapíše |
 * | údaje se mezitím změnily jinde (jiná verze) | příkaz se neprovede, karta neskončí schválením |
 * | Bára navrhne změnu plátcovství DPH | jen karta (i s povolenou oblastí), karta to řekne; bez souhlasu nic |
 * | plátce bez DIČ, neplatné IČO, nic se nemění | karta nevznikne a model ví proč |
 * | druhý návrh, než řemeslník rozhodne | starou kartu nahradí |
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
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetCompanyDetailsCommand::NAME])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());
    $this->company = fn (): Company => CompanyContext::run($this->scene->company->id, fn () => Company::current());
    $this->answer = function (string $decision, int $card = 0): void {
        Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[$card]['id'], ['decision' => $decision]);
        Turns::drainEvents();
    };
});

afterEach(fn () => Turns::repairInserts());

it('údaj o zápisu řečený Báře: karta s celými údaji, nic se nezapíše, ani s povolenou oblastí', function (bool $granted) {
    GrantedAreas::install($granted);
    $version = ($this->company)()->version;

    $result = ($this->propose)(['registry_entry' => $this->entry]);
    [$card] = ($this->cards)();

    expect($result)->toBe([ProposeDecision::PENDING, false])
        ->and($card['payload']['text'])->toBe('Zapsat údaje firmy? Údaje: Jan Hájek, Dlouhá 12, 11000 Praha, CZ, IČO 08812349, neplátce DPH, zápis v rejstříku: '.$this->entry.'.')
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
        ->and(($this->cards)()[0]['outcome'])->not->toBe('approved');
});

it('karta, kterou předběhla změna údajů jinde, po souhlasu nic nepřepíše', function () {
    ($this->propose)(['registry_entry' => $this->entry]);
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update(['address_city' => 'Brno', 'version' => DB::raw('version + 1')]);

    ($this->answer)('approve');

    expect([($this->company)()->registry_entry, ($this->company)()->address_city])->toBe([null, 'Brno'])
        ->and(($this->cards)()[0]['outcome'])->not->toBe('approved');
});

it('změna plátcovství DPH jde jen kartou, která ji řekne; po souhlasu je firma plátce', function () {
    GrantedAreas::install(true);

    ($this->propose)(['vat_payer' => true, 'dic' => 'CZ7801011234']);

    expect(($this->cards)()[0]['payload']['text'])->toBe('Zapsat údaje firmy? Údaje: Jan Hájek, Dlouhá 12, 11000 Praha, CZ, IČO 08812349, DIČ CZ7801011234, plátce DPH. Firma bude nově plátcem DPH.')
        ->and(($this->company)()->vat_payer)->toBeFalse();
    ($this->answer)('approve');
    expect([($this->company)()->vat_payer, ($this->company)()->dic])->toBe([true, 'CZ7801011234']);
});

it('karta řekne, co se smaže, když Bára pošle sídlo bez části nebo jiný stav', function () {
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update(['registry_entry' => $this->entry, 'registry_entry_source' => 'manual']);

    ($this->propose)(['registry_entry' => '', 'address' => ['street' => 'Krátká', 'building_number' => '3', 'city' => 'Praha', 'postal_code' => '11000', 'country' => 'CZ']]);

    expect(($this->cards)()[0]['payload']['text'])->toBe('Zapsat údaje firmy? Údaje: Jan Hájek, Krátká 3, 11000 Praha, CZ, IČO 08812349, neplátce DPH. Smaže se: údaj o zápisu v rejstříku.');
});

it('neplatné nebo prázdné údaje kartu nezaloží a model ví proč', function (array $input, string $result) {
    expect(($this->propose)($input))->toBe([$result, true])
        ->and(($this->cards)())->toBe([]);
})->with([
    'plátce bez DIČ' => [['vat_payer' => true], 'Nic se nenavrhlo: Plátce DPH potřebuje DIČ. Údaje jde zadat ručně.'],
    'IČO se špatnou kontrolní číslicí' => [['ico' => '08812348'], 'Nic se nenavrhlo: IČO nemá osm číslic se správnou kontrolní číslicí.'],
    'nic se nemění' => [['name' => 'Jan Hájek'], 'Nic se nenavrhlo: Údaje firmy už jsou zapsané přesně takhle, není co měnit.'],
    // Délku hlídá už schéma nástroje; příkaz ji ověří znovu při souhlasu.
    'dlouhý údaj o zápisu' => [['registry_entry' => str_repeat('a', 201)], 'Vstup nástroje neodpovídá schématu, nic se neprovedlo. Oprav ho a zavolej nástroj znovu: /registry_entry: Maximum string length is 200, found 201'],
]);

it('druhý návrh starou kartu nahradí a po souhlasu se zapíše jen nový', function () {
    ($this->propose)(['registry_entry' => $this->entry]);

    $result = ($this->propose)(['registry_entry' => 'Fyzická osoba zapsaná v živnostenském rejstříku.']);
    ($this->answer)('approve', 1);

    expect($result)->toBe([ProposeDecision::PENDING.' '.CommandCards::REPLACED, false])
        ->and(array_column(($this->cards)(), 'outcome'))->toBe(['withdrawn', 'approved'])
        ->and(($this->company)()->registry_entry)->toBe('Fyzická osoba zapsaná v živnostenském rejstříku.');
});
