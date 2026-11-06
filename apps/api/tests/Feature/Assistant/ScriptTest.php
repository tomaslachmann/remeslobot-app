<?php

use App\Domain\Assistant\Context\CompanyScript;
use App\Domain\Assistant\Context\Script;
use App\Domain\Calendar\Absence;
use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Company\Company;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use Tests\Support\Appointments;
use Tests\Support\Companies;
use Tests\Support\PriceList;

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 09:00')));

function customerScript(Company $company, ?string $person = null): string
{
    return app(Script::class)->for($company->id, $person, 'sms', Appointments::at('2026-11-09 09:00'));
}

function scriptData(string $script): array
{
    return json_decode(substr($script, strrpos($script, "\n") + 1), true, flags: JSON_THROW_ON_ERROR);
}

it('zákazník chce vinyl: scénář nese potvrzenou sazbu od 350 Kč/m² s ID', function () {
    PriceList::acceptSignatures();
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $foreign = PriceList::confirmedItem(Companies::create('Jiná firma'), 'Jiná pokládka');

    $scenario = scriptData(customerScript($company));

    expect($scenario['prices'])->toHaveCount(1)
        ->and($scenario['prices'][0])->toMatchArray(['id' => $id, 'rate' => 'od 350 Kč/m²'])
        ->and(array_column($scenario['prices'], 'id'))->not->toContain($foreign)
        ->and(array_column($scenario['topics'], 'id'))->toContain('company_profile', 'work_intake')
        ->and(array_column($scenario['templates'], 'id'))->toContain('handoff', 'appointment_reminder')
        ->and($scenario['quick_choices'])->not->toBeEmpty();
});

it('zákazník uvede 12 m²: orientační rozpětí z potvrzené pokládky bez materiálu', function () {
    PriceList::acceptSignatures();
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $material = PriceList::item($company, 'Vinylový materiál', 50000);

    $script = app(Script::class);
    expect($script)->toBeInstanceOf(CompanyScript::class);
    $price = $script->price($company->id, $id);
    expect($price?->data()['id'])->toBe($id)
        ->and($price?->estimate('12'))->toBe('orientačně 4 000–5 000 Kč za tuto položku')
        ->and($script->price($company->id, $material))->toBeNull()
        ->and(customerScript($company))->toContain('jen práce bez materiálu')->not->toContain('Vinylový materiál');
});

it('nepotvrzená položka: cena se neříká, přesnou cenu řekne řemeslník', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::item($company);
    $script = customerScript($company);

    expect(scriptData($script)['prices'])->toBe([])
        ->and($script)->not->toContain($id, 'Pokládka vinylu')
        ->toContain('Bez potvrzené položky přesnou cenu řekne řemeslník.');
});

it('zákazník chce slevu: scénář odkazuje jen na předání řemeslníkovi', function () {
    PriceList::acceptSignatures();
    $company = Companies::create('Hájek podlahy');
    PriceList::confirmedItem($company);
    $script = customerScript($company);

    expect($script)->toContain('Slevu i cokoli bez opory předej řemeslníkovi.')
        ->and(collect(scriptData($script)['templates'])->firstWhere('id', 'handoff')['text'])->toContain('řemeslník sám');
});

it('zákazník chce termín práce: scénář dává podklady a rozliší podržení, potvrzení a předání', function () {
    $scene = Appointments::scene();
    $scene->agreed(Appointments::slot('2026-11-10 12:00'));

    $script = customerScript($scene->company, $scene->customerId);
    $slots = scriptData($script)['survey_slots'];
    expect($slots[0])->toMatchArray(['starts_at' => '2026-11-10T13:00:00+01:00', 'ends_at' => '2026-11-10T14:00:00+01:00'])
        ->and($slots[0]['id'])->toStartWith('survey:')
        ->and(scriptData(customerScript($scene->company, $scene->customerId))['survey_slots'])->toBe($slots)
        ->and(scriptData(customerScript($scene->company))['survey_slots'])->toBe([])
        ->and($script)->toContain(
            'U práce záleží na volnu a dohodě s řemeslníkem.',
            'Pokud lze čas podržet, zákazníkovi řekni, že ho ověříš; potvrď ho až podle výsledku.',
            'S povolením oblasti může být rovnou domluvený.',
            'Bez opory v kalendáři nebo pokud dohoda brání, předej.',
        );

    app()->offsetUnset(AbsenceSource::class);
    expect(scriptData(customerScript($scene->company, $scene->customerId))['survey_slots'])->toBe([]);
});

it('řemeslník je nepřítomný do pátku: volné časy až od návratu a věta s datem návratu', function () {
    $scene = Appointments::scene();
    app()->instance(AbsenceSource::class, new class implements AbsenceSource
    {
        public function forMembership(string $membershipId, TimeRange $range): array
        {
            return [new Absence(LocalDate::fromString('2026-11-09'), LocalDate::fromString('2026-11-13'), true)];
        }
    });

    $data = scriptData(customerScript($scene->company, $scene->customerId));

    expect($data['survey_slots'][0]['starts_at'])->toBe('2026-11-13T08:00:00+01:00')
        ->and(collect($data['topics'])->firstWhere('id', 'return_date'))->toMatchArray([
            'date' => '2026-11-13', 'text' => 'Datum návratu řemeslníka je pátek 13. 11.',
        ]);
});
