<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeCompanyDetails\ProposeCompanyDetailsTool;
use App\Domain\BusinessRegister\RegisteredBusiness;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\SetCompanyDetails\SetCompanyDetailsCommand;
use App\Domain\Proposals\Commands\SetCompanyDetailsFromRegister\SetCompanyDetailsFromRegisterCommand;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\Businesses;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;

/*
 * IČO nové živnosti v rozhovoru (#209, zakladatel 23. 12. 2026: „Ano, kartou s podpisem (Doporučeno)“): registr ho ještě
 * nevede, Bára ho pošle v `ico` nástroje `propose_company_details` a zapíše ho ruční karta s podpisem. Podle zapsaného
 * IČO pak firmu dohledá denní příkaz `companies:recheck-register`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | registr IČO nevede | karta „IČO: nic → …“ s podpisem; bez podpisu se nic nezapíše, s podpisem je IČO u firmy |
 * | registr IČO později povede | denní běh nabídne převzetí údajů |
 * | registr IČO vede, subjekt zanikl, registr neodpovídá, IČO nemá platný tvar | karta nevznikne a model ví proč |
 * | firma z registru (i s ručně opraveným sídlem) mění IČO na nové | karta ukáže, že DIČ a plátcovství původního subjektu končí; co Bára pošle, platí |
 * | ručně řečená firma opravuje IČO | DIČ a plátcovství zůstanou |
 * | věta o zápisu a nové IČO | věta o zápisu z registru se nepřenese, vlastní text řemeslníka zůstane |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Sleep::fake();
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->seedCompany = fn (array $columns) => DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update($columns);
    ($this->seedCompany)(['name' => 'Jan Zkušební', 'ico' => null, 'dic' => null, 'vat_payer' => false, 'legal_form' => null, 'legal_form_name' => null]);
    Turns::drainEvents();
    $this->propose = function (array $input): array {
        $model = TradesmanTurns::ask($this->scene, 'Živnost mám nově, IČO je 08812349.', [Reply::withToolCall(ProposeCompanyDetailsTool::NAME, $input, id: 'call_company'), Reply::withText('Potvrď to v telefonu.')]);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->cards = fn (string $command = SetCompanyDetailsCommand::NAME): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')
        ->whereRaw("payload->'command'->>'type' = ?", [$command])->get(['id', 'payload', 'requires_signature'])
        ->map(fn (object $row) => ['id' => $row->id, 'signed' => $row->requires_signature, 'text' => json_decode($row->payload, true)['text']])->all());
    $this->company = fn (): Company => CompanyContext::run($this->scene->company->id, fn () => Company::current());
});

afterEach(fn () => Turns::repairInserts());

it('IČO, které registr nevede, zapíše až podepsaná karta a denní běh pak nabídne údaje z registru', function () {
    [, $error] = ($this->propose)(['ico' => '088 12 349']);
    [$card] = ($this->cards)();
    $unsigned = Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => 'approve']);

    expect($error)->toBeFalse()
        ->and([$card['signed'], $card['text']])->toBe([true, 'Změnit údaje firmy? Mění se IČO: nic → 08812349.'])
        ->and($unsigned->data['code'] ?? null)->toBe('signature_required')
        ->and(($this->company)()->ico)->toBeNull();

    expect(Proposals::approveSigned($this->scene->company, $this->scene->workerId, $card['id'])->ok())->toBeTrue();
    Turns::drainEvents();
    expect([($this->company)()->ico, ($this->company)()->details_source?->value])->toBe([Businesses::PRAGUE, 'manual']);

    Businesses::fake()->add(Businesses::prague());
    test()->artisan('companies:recheck-register')->assertSuccessful();
    expect(($this->cards)(SetCompanyDetailsFromRegisterCommand::NAME))->toHaveCount(1);
});

it('IČO, které nejde zapsat jako nová živnost, kartu nezaloží a model ví proč', function (Closure $arrange, string $ico, string $hint) {
    $arrange();

    [$result, $error] = ($this->propose)(['ico' => $ico, 'name' => 'Jan Nový']);

    expect($error)->toBeTrue()
        ->and($result)->toStartWith('Nic se nenavrhlo: '.$hint)
        ->and(($this->cards)())->toBe([]);
})->with([
    'registr ho vede' => [fn () => Businesses::fake()->add(Businesses::prague()), Businesses::PRAGUE, 'Firmu s tímhle IČO registr vede. Navrhni ji přes register_ico a nic jiného s ním neposílej.'],
    'subjekt zanikl' => [fn () => Businesses::fake()->add(new RegisteredBusiness(Businesses::prague()->ico, 'Jan Zkušební', null, false, null, null, null, '2024-06-30')), Businesses::PRAGUE, 'Firma s tímhle IČO v registru zanikla'],
    'registr neodpovídá' => [fn () => Businesses::fake()->unavailable(), Businesses::PRAGUE, 'Registr teď neodpovídá.'],
    'špatná kontrolní číslice' => [fn () => null, '08812340', 'IČO nemá osm číslic se správnou kontrolní číslicí.'],
]);

it('s novým IČO se věta o zápisu z registru nepřenese, vlastní text řemeslníka zůstane', function (string $source, string $expected) {
    ($this->seedCompany)(['ico' => Businesses::LHOTA, 'registry_entry' => 'Zapsán u ÚMČ Praha 6.', 'registry_entry_source' => $source]);

    ($this->propose)(['ico' => Businesses::PRAGUE]);

    expect(($this->cards)()[0]['text'])->toBe($expected);
})->with([
    'z registru' => ['register', 'Změnit údaje firmy? Mění se IČO: 11111119 → 08812349; zápis v rejstříku: Zapsán u ÚMČ Praha 6. → nic.'],
    'vlastní text' => ['manual', 'Změnit údaje firmy? Mění se IČO: 11111119 → 08812349.'],
]);

it('s novým IČO firmy z registru karta ukáže, co se s DIČ a plátcovstvím stane', function (array $company, array $sent, string $expected) {
    ($this->seedCompany)(['ico' => Businesses::LHOTA, 'dic' => 'CZ7801011234', 'vat_payer' => true, 'details_confirmed_at' => now(), ...$company]);

    ($this->propose)(['ico' => Businesses::PRAGUE, ...$sent]);

    expect(($this->cards)()[0]['text'])->toBe('Změnit údaje firmy? Mění se IČO: 11111119 → 08812349'.$expected);
})->with([
    'údaje z registru' => [['details_source' => 'register'], [], '; DIČ: CZ7801011234 → nic; plátcovství DPH: plátce → neplátce.'],
    'z registru s ručně opraveným údajem' => [['details_source' => 'manual', 'legal_form' => '101'], [], '; DIČ: CZ7801011234 → nic; plátcovství DPH: plátce → neplátce.'],
    'řemeslník řekl nové DIČ a že je plátce' => [['details_source' => 'register'], ['dic' => 'CZ7801011235', 'vat_payer' => true], '; DIČ: CZ7801011234 → CZ7801011235.'],
    'ručně řečená firma' => [['details_source' => 'manual'], [], '.'],
]);
