<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeCompanyDetails\ProposeCompanyDetailsTool;
use App\Domain\Assistant\Tools\SearchBusinessRegister\SearchBusinessRegisterTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\WaitingStep\WaitingStepNote;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\EconomicActivity;
use App\Domain\BusinessRegister\RegisteredBusiness;
use App\Domain\Company\Actions\ConfirmSignedCompanyDetails;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\SetCompanyDetailsFromRegister\SetCompanyDetailsFromRegisterCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\Businesses;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;

/*
 * Firma z registru kartou (#1497) přes šev tahu s fake modelem a fake registrem: řemeslník řekne IČO nebo jméno své
 * firmy, Bára ji najde (`search_business_register`) a pošle její IČO v `register_ico` nástroje `propose_company_details`.
 * Údaje načte kód z registru sám a karta je převezme celé se zdrojem `register`; změna IČO nebo plátcovství chce podpis
 * (#1498, zakladatel 25. 11. 2026: „Podpis jen DPH a IČO (Doporučeno)“). Že model IČO z věty pošle správně, měří eval
 * (TODO(#1561)).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Moje IČO je 08812349.“, firma bez IČO, i s povolenou oblastí | karta „Převzít údaje firmy z registru?“ se starým → novým a s podpisem; nic se nezapíše |
 * | karta schválená s podpisem | údaje z registru celé (i právní forma a činnosti), zdroj `register`, zápis `ConfirmSignedCompanyDetails` |
 * | karta schválená bez podpisu | `signature_required`, nic se nezapíše |
 * | registr subjekt nevede | karta nevznikne, Bára má ověřit IČO, nová živnost jde ručně i s IČO (`NewTradeIcoTest`) |
 * | subjekt zanikl | karta nevznikne, Bára to řekne řemeslníkovi |
 * | registr neodpovídá | karta nevznikne, Bára může navrhnout údaje ručně bez `register_ico` |
 * | firma už IČO má a registr vrátí jiné | karta s podpisem, „IČO: staré → nové“ |
 * | stejné IČO, registr má jen jinou adresu | karta bez podpisu, souhlas bez podpisu zapíše |
 * | staré DIČ a údaj o zápisu z registru, registr je nevede | karta je smaže („→ nic“), nic se nemíchá |
 * | vlastní text údaje o zápisu | zůstane a karta ho nemění |
 * | `register_ico` s dalšími údaji | karta nevznikne, model ví proč |
 * | výsledek hledání | nese `registry_entry`, jak by ho karta zapsala |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->seedCompany = fn (array $columns) => DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update($columns);
    ($this->seedCompany)(['name' => 'Jan Zkušební', 'ico' => null, 'dic' => null, 'vat_payer' => false]);
    Turns::drainEvents();
    // Řemeslník řekne IČO, Bára firmu najde a navrhne ji z registru; vrátí výsledek návrhu [text, chyba].
    $this->propose = function (array $input, string $said = 'Moje IČO je 08812349.'): array {
        $model = TradesmanTurns::ask($this->scene, $said, [
            Reply::withToolCall(SearchBusinessRegisterTool::NAME, ['ico' => $input['register_ico'] ?? Businesses::PRAGUE], id: 'call_search'),
            Reply::withToolCall(ProposeCompanyDetailsTool::NAME, $input, id: 'call_company'),
            Reply::withText('Máš to na kartě.'),
        ]);
        Turns::drainEvents();
        // Surový výsledek s větou jádra o čekajícím kroku (review #2153 L2): `ReplyTurns::results` ji umaže.
        $this->raw = explode("\n\nV tomto tahu", ReplyTurns::lastResult(array_last(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))))[0];
        $results = ReplyTurns::results($model);
        [$text, $error] = end($results);

        return [explode("\n\nV tomto tahu", $text)[0], $error, json_decode(explode("\n\nV tomto tahu", $results[0][0])[0], true)];
    };
    $this->card = fn (): ?array => (fn (?object $row) => $row === null ? null : [...(array) $row, 'payload' => json_decode($row->payload, true)])(CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')
        ->whereRaw("payload->'command'->>'type' = ?", [SetCompanyDetailsFromRegisterCommand::NAME])->orderByDesc('created_at')->first(['id', 'outcome', 'payload', 'payload_hash', 'requires_signature'])));
    $this->company = fn (): Company => CompanyContext::run($this->scene->company->id, fn () => Company::current());
    $this->approve = function (bool $signed) {
        $card = ($this->card)();
        $signature = DeviceKey::registeredFor($this->scene->workerId)->sign(ProposalSignature::message($this->scene->company->id, $card['id'], $card['payload_hash'], ['decision' => 'approve']));
        $result = Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => 'approve'], $signed ? new DeviceSignature($card['payload_hash'], $signature) : null);
        Turns::drainEvents();

        return $result;
    };
});

afterEach(fn () => Turns::repairInserts());

/** Pražský plátce z registru s jinými údaji (sídlo, zápis v rejstříku). */
function companyFromRegister(?string $city = null, bool $tradeOnly = false, ?string $dic = 'CZ7801011234'): RegisteredBusiness
{
    $prague = Businesses::prague();
    $address = $city === null ? $prague->address : new BusinessAddress('Zkušební', '1522/53a', $city, '16200', 'CZ');

    return new RegisteredBusiness($prague->ico, $prague->name, $dic, $dic !== null, $address, $prague->legalForm, $prague->establishedOn, null, $prague->legalFormName, $prague->economicActivities, inTradeRegisterOnly: $tradeOnly);
}

it('IČO z věty: karta převezme firmu z registru se starým → novým a chce podpis, sama nic nezapíše', function (bool $granted) {
    GrantedAreas::install($granted);
    Businesses::fake()->add(companyFromRegister(tradeOnly: true));

    [$result, $error] = ($this->propose)(['register_ico' => Businesses::PRAGUE]);
    $card = ($this->card)();

    expect([$result, $error])->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($this->raw)->toEndWith(' '.WaitingStepNote::IN_PHONE.' '.sprintf(ToolOutcome::CARD_ID, $card['id']))
        ->and($card['requires_signature'])->toBeTrue()
        ->and($card['payload']['text'])->toBe('Převzít údaje firmy z registru? Mění se sídlo: nic → Zkušební 1522/53a, 16200 Praha 6, CZ; IČO: nic → 08812349; DIČ: nic → CZ7801011234; '
            .'plátcovství DPH: neplátce → plátce; právní forma: nic → Fyzická osoba podnikající dle živnostenského zákona; zápis v rejstříku: nic → Fyzická osoba zapsaná v živnostenském rejstříku.')
        ->and([($this->company)()->ico, ($this->company)()->vat_payer])->toBe([null, false]);
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('podepsaný souhlas zapíše údaje z registru celé se zdrojem register', function () {
    Businesses::fake()->add(companyFromRegister(tradeOnly: true));
    ($this->propose)(['register_ico' => Businesses::PRAGUE]);

    $result = ($this->approve)(true);
    $company = ($this->company)();
    $invocations = CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('command_type', ConfirmSignedCompanyDetails::class)->pluck('outcome')->all());

    expect($result->ok())->toBeTrue()
        ->and([$company->ico, $company->dic, $company->vat_payer, $company->address_city, $company->details_source?->value, $company->legal_form])
        ->toBe([Businesses::PRAGUE, 'CZ7801011234', true, 'Praha 6', 'register', '101'])
        ->and([$company->registry_entry, $company->registry_entry_source?->value])->toBe(['Fyzická osoba zapsaná v živnostenském rejstříku.', 'register'])
        ->and(array_map(fn (EconomicActivity $activity) => $activity->toArray(), $company->economic_activities ?? []))->toBe([['code' => '43330', 'name' => 'Obkládání stěn a pokládání podlahových krytin']])
        ->and($invocations)->toBe(['ok']);
});

it('souhlas bez podpisu firmu z registru nezapíše', function () {
    Businesses::fake()->add(companyFromRegister());
    ($this->propose)(['register_ico' => Businesses::PRAGUE]);

    $result = ($this->approve)(false);

    expect($result->data['code'] ?? null)->toBe('signature_required')
        ->and(($this->company)()->ico)->toBeNull()
        ->and(($this->card)()['outcome'])->toBeNull();
});

it('registr firmu nevede, zanikla nebo neodpovídá: karta nevznikne a Bára ví, co dál', function (Closure $arrange, string $hint) {
    $arrange();

    [$result, $error] = ($this->propose)(['register_ico' => Businesses::PRAGUE]);

    expect([$result, $error])->toBe(['Nic se nenavrhlo: '.$hint, true])
        ->and(($this->card)())->toBeNull();
})->with([
    'nevede' => [fn () => Businesses::fake(), 'Registr firmu s tímhle IČO nevede. Ověř IČO u řemeslníka; je-li to nová živnost, navrhni IČO v ico a jméno, sídlo a DIČ, jak je řekne, bez register_ico. Řekni mu na rovinu, že zápis IČO potvrdí v telefonu (Face ID nebo kód telefonu) a bez něj faktura neprojde. Zapsané IČO se pak 90 dní jednou denně hledá v registru, a až ho registr povede, dostane nabídku údaje převzít.'],
    'zanikla' => [fn () => Businesses::fake()->add(new RegisteredBusiness(Businesses::prague()->ico, 'Jan Zkušební', null, false, null, null, null, '2024-06-30')),
        'Firma s tímhle IČO v registru zanikla, převzít ji nejde. Řekni to řemeslníkovi a zeptej se, jestli nemá jiné IČO.'],
    'neodpovídá' => [fn () => Businesses::fake()->unavailable(), 'Registr teď neodpovídá. Řekni to řemeslníkovi; jméno, sídlo a DIČ můžeš navrhnout, jak je řekne, bez register_ico a bez ico. Samo se IČO nedoplní: navrhneš ho, až ti o něm řemeslník řekne znovu a registr odpoví.'],
]);

it('firma, která IČO má, s jiným IČO z registru: karta ukáže staré → nové a chce podpis', function () {
    ($this->seedCompany)(['ico' => Businesses::LHOTA, 'address_street' => 'Lhota', 'address_building_number' => '56', 'address_city' => 'Lhota', 'address_postal_code' => '79852', 'address_country' => 'CZ']);
    Businesses::fake()->add(companyFromRegister(dic: null));

    ($this->propose)(['register_ico' => Businesses::PRAGUE]);
    $card = ($this->card)();

    expect($card['requires_signature'])->toBeTrue()
        ->and($card['payload']['text'])->toContain('IČO: '.Businesses::LHOTA.' → '.Businesses::PRAGUE);
});

it('stejné IČO a jen jiné sídlo v registru: karta bez podpisu a souhlas bez podpisu zapíše', function () {
    ($this->seedCompany)(['ico' => Businesses::PRAGUE, 'dic' => 'CZ7801011234', 'vat_payer' => true, 'address_street' => 'Zkušební', 'address_building_number' => '1522/53a',
        'address_city' => 'Praha 6', 'address_postal_code' => '16200', 'address_country' => 'CZ', 'legal_form' => '101', 'legal_form_name' => 'Fyzická osoba podnikající dle živnostenského zákona']);
    Businesses::fake()->add(companyFromRegister(city: 'Praha 7'));

    ($this->propose)(['register_ico' => Businesses::PRAGUE]);
    $card = ($this->card)();
    $result = ($this->approve)(false);

    expect($card['requires_signature'])->toBeFalse()
        ->and($card['payload']['text'])->toBe('Převzít údaje firmy z registru? Mění se sídlo: Zkušební 1522/53a, 16200 Praha 6, CZ → Zkušební 1522/53a, 16200 Praha 7, CZ.')
        ->and($result->ok())->toBeTrue()
        ->and(($this->company)()->address_city)->toBe('Praha 7');
});

it('staré údaje, které registr nevede, karta smaže a vlastní text údaje o zápisu nechá', function (string $entrySource, string $expected) {
    ($this->seedCompany)(['ico' => Businesses::PRAGUE, 'dic' => 'CZ7801011234', 'vat_payer' => false, 'registry_entry' => 'Zapsán u ÚMČ Praha 6.', 'registry_entry_source' => $entrySource]);
    Businesses::fake()->add(companyFromRegister(dic: null));

    ($this->propose)(['register_ico' => Businesses::PRAGUE]);

    expect(($this->card)()['payload']['text'])->toBe($expected);
})->with([
    'údaj o zápisu z registru' => ['register', 'Převzít údaje firmy z registru? Mění se sídlo: nic → Zkušební 1522/53a, 16200 Praha 6, CZ; DIČ: CZ7801011234 → nic; právní forma: nic → Fyzická osoba podnikající dle živnostenského zákona; zápis v rejstříku: Zapsán u ÚMČ Praha 6. → nic.'],
    'vlastní text řemeslníka' => ['manual', 'Převzít údaje firmy z registru? Mění se sídlo: nic → Zkušební 1522/53a, 16200 Praha 6, CZ; DIČ: CZ7801011234 → nic; právní forma: nic → Fyzická osoba podnikající dle živnostenského zákona.'],
]);

it('register_ico s dalšími údaji kartu nezaloží', function () {
    Businesses::fake()->add(companyFromRegister());

    [$result, $error] = ($this->propose)(['register_ico' => Businesses::PRAGUE, 'name' => 'Jan Novák']);

    expect([$result, $error])->toBe(['Nic se nenavrhlo: S register_ico neposílej nic jiného, údaje firmy vezme karta z registru celé.', true])
        ->and(($this->card)())->toBeNull();
});

it('výsledek hledání nese údaj o zápisu, jak by ho karta zapsala', function () {
    Businesses::fake()->add(companyFromRegister(tradeOnly: true));

    [, , $search] = ($this->propose)(['register_ico' => Businesses::PRAGUE]);

    expect($search['body']['businesses'][0]['registry_entry'])->toBe('Fyzická osoba zapsaná v živnostenském rejstříku.')
        ->and($search['body']['hint'])->toContain('propose_company_details s register_ico');
});
