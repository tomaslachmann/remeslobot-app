<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Script\ScriptEntry;
use App\Domain\Assistant\Script\ScriptSlot;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Info\InfoClaim;
use App\Domain\Calendar\Absence;
use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Company\Company;
use App\Domain\Users\Actions\RecordAccountGender;
use App\Models\User;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\Appointments;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;
use Tests\Support\Users\NamedMembers;

/*
 * Scénář přes port `Script` (#28): to, co dostane model, a vyhledání podle `id`, kterým #214 ověří
 * tvrzení. Jestli model podle scénáře opravdu jedná, eval zatím neměří: TODO(#214) přidá případ
 * `kind: turn` s potvrzenou cenou a volnými časy.
 */

beforeEach(function () {
    PriceList::acceptSignatures();
    $this->travelTo(Appointments::at('2026-11-09 09:00'));
});

function customerScript(Company $company, ?string $person = null, string $channel = 'sms', string $at = '2026-11-09 09:00'): ScriptContent
{
    return app(Script::class)->for($company->id, $person, $channel, Appointments::at($at));
}

/** Řemeslník je pryč podle zadaných nepřítomností. */
function absentWorker(Absence ...$absences): void
{
    app()->instance(AbsenceSource::class, new readonly class($absences) implements AbsenceSource
    {
        /** @param list<Absence> $absences */
        public function __construct(private array $absences) {}

        /** Jako skutečný zdroj vrátí jen nepřítomnosti, které zasahují do rozsahu snímku. */
        public function forMembership(string $membershipId, TimeRange $range): array
        {
            $first = LocalDate::fromString($range->start->setTimezone(Appointments::TIMEZONE)->format('Y-m-d'));
            $last = LocalDate::fromString($range->end->setTimezone(Appointments::TIMEZONE)->format('Y-m-d'));

            return array_values(array_filter($this->absences, fn (Absence $absence) => $absence->firstDay->compare($last) <= 0 && $absence->returnDate->compare($first) > 0));
        }
    });
}

function absence(string $first, string $return): Absence
{
    return new Absence(LocalDate::fromString($first), LocalDate::fromString($return), true);
}

it('zákazník chce vinyl: scénář nese potvrzenou sazbu od 350 Kč/m² s ID', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $foreign = PriceList::confirmedItem(Companies::create('Jiná firma'), 'Jiná pokládka');

    $script = customerScript($company);

    expect($script->price($id)?->rate())->toBe('od 350 Kč/m²')
        ->and($script->price($foreign))->toBeNull()
        ->and($script->prices)->toHaveCount(1)
        ->and($script->promptText())->toContain($id, 'od 350 Kč/m²')->not->toContain($foreign, 'Jiná pokládka')
        ->and($script->topic('company_profile')?->content)->toBe(['company_name' => 'Hájek podlahy', 'vat_payer' => false])
        // Otázky na práci nejsou data scénáře (#1197, asistent, ne formulář): doptá se Bára podle pokynů.
        ->and($script->topic('work_intake'))->toBeNull()
        ->and($script->template('confirm_reminder')?->content)->toBe(['requires' => 'appointment_id']);
});

it('zákazník uvede plochu: orientační rozpětí z potvrzené pokládky, dolů a +30 %, bez materiálu', function (string $quantity, string $estimate) {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $material = PriceList::item($company, 'Vinylový materiál', 50000);

    $script = customerScript($company);

    expect($script->price($id)?->estimate($quantity))->toBe($estimate)
        ->and($script->price($material))->toBeNull()
        ->and($script->promptText())->not->toContain('Vinylový materiál');
})->with([
    '12 m²' => ['12', '4–5 tisíc'],
    '20 m²' => ['20', '7–9 tisíc'],
    '40 m²' => ['40', '14–18 tisíc'],
    'pod pět tisíc celé tisíce' => ['8', '2 000–3 000 Kč'],
    'malá plocha' => ['2', '700–900 Kč'],
    'meze by vyšly stejně' => ['3', '1 000–1 300 Kč'],
    'desetinné množství' => ['12.5', '4–5 tisíc'],
]);

it('meze rozpětí pro kontrolu tvrzení jsou meze z věty, bez rozpětí žádné (#1180)', function (string $quantity, ?array $bounds) {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);

    expect(customerScript($company)->price($id)?->estimateBounds($quantity))->toBe($bounds);
})->with([
    'tisíce: 7–9 tisíc' => ['20', ['from' => '7 000 Kč', 'to' => '9 000 Kč']],
    'meze by vyšly stejně: 1 000–1 300 Kč' => ['3', ['from' => '1 000 Kč', 'to' => '1 300 Kč']],
    'nula' => ['0', null],
    'nesmysl' => ['12 m2', null],
]);

it('položka pod korunu: spodní mez nespadne na nulu', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company, 'Drobnost', 90);

    expect(customerScript($company)->price($id)?->estimate('1'))->toBe('0,90–1,10 Kč');
});

it('množství, ze kterého rozpětí nejde: žádná částka', function (string $quantity) {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);

    expect(customerScript($company)->price($id)?->estimate($quantity))->toBeNull();
})->with(['nula' => '0', 'záporné' => '-3', 'nesmysl' => '12 m2', 'prázdné' => '']);

it('částka mimo rozsah peněz nedá rozpětí místo pádu', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company, 'Drahá položka', PHP_INT_MAX >> 11);

    $price = customerScript($company)->price($id);

    expect($price?->estimate('999999999'))->toBeNull()
        ->and($price?->estimate('1000'))->toBeNull();
});

it('položka za 0 Kč: sazba ani rozpětí se neřeknou', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company, 'Doprava zdarma', 0);

    $script = customerScript($company);

    expect($script->price($id)?->rate())->toBeNull()
        ->and($script->price($id)?->estimate('5'))->toBeNull()
        ->and($script->price($id)?->data())->not->toHaveKey('rate')
        ->and($script->promptText())->not->toContain('0 Kč');
});

it('plátce DPH: sazba, rozpětí i jeho meze řeknou základ ceny („bez DPH“, „s DPH“), neplátce DPH nezmíní', function (bool $payer, string $basis, string $rate, string $estimate, string $note) {
    $company = Companies::create('Hájek podlahy');
    PriceList::run($company, new RunStatement('update companies set vat_payer = ?, price_basis = ? where id = ?', [$payer ? 'true' : 'false', $basis, $company->id]));
    // Položka se sazbou podle plátcovství (plátce bez sazby cenu zákazníkovi nedá, #525).
    $id = CompanyActions::string(PriceList::add($company, vatCode: $payer ? 'standard' : null)->data['item_id'] ?? null, 'Položka nevznikla.');
    PriceList::confirm($company, $id);

    $price = customerScript($company)->price($id);

    expect($price?->rate())->toBe($rate)
        ->and($price?->estimate('20'))->toBe($estimate)
        ->and($price?->estimateBounds('20'))->toBe(['from' => "7 000 Kč{$note}", 'to' => "9 000 Kč{$note}"]);
})->with([
    'plátce, ceny bez DPH' => [true, 'net', 'od 350 Kč/m² bez DPH', '7–9 tisíc bez DPH', ' bez DPH'],
    'plátce, ceny s DPH' => [true, 'gross', 'od 350 Kč/m² s DPH', '7–9 tisíc s DPH', ' s DPH'],
    'neplátce' => [false, 'net', 'od 350 Kč/m²', '7–9 tisíc', ''],
]);

it('nepotvrzená položka: cena se neříká', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::item($company);

    $script = customerScript($company);

    expect($script->prices)->toBe([])
        ->and($script->price($id))->toBeNull()
        ->and($script->promptText())->not->toContain($id, 'Pokládka vinylu');
});

it('zákazník chce slevu: ve scénáři není sleva, jen předání řemeslníkovi', function () {
    $company = Companies::create('Hájek podlahy');
    PriceList::confirmedItem($company);

    expect(mb_strtolower(customerScript($company)->promptText()))->not->toContain('slev')
        ->toContain(mb_strtolower('Tohle vám řekne řemeslník sám, napíšu mu to.'));
});

// „Zákazník chce termín práce“ ověřuje CreateAppointmentToolTest přes list_free_slots a skutečné podržení (#444).
it('volné časy zaměření: dva s ID, vyhledané podle ID vrátí čas', function () {
    $scene = Appointments::scene();
    $scene->agreed(Appointments::slot('2026-11-10 08:00'));

    $script = customerScript($scene->company, $scene->customerId);

    expect($script->slots)->toHaveCount(2)
        ->and($script->slots[0]->data())->toMatchArray(['starts_at' => '2026-11-10T09:00:00+01:00', 'ends_at' => '2026-11-10T10:00:00+01:00'])
        ->and($script->slots[0]->id)->toStartWith('survey:')
        ->and($script->slot($script->slots[0]->id)?->during)->toEqual(Appointments::slot('2026-11-10 09:00'))
        ->and($script->promptText())->toContain($script->slots[0]->id);
});

it('firma v jiném pásmu: volné časy mají její posun, ne pražský', function () {
    $scene = Appointments::scene();
    CompanyActions::run($scene->company, new SetRawTimezone('Asia/Tokyo'));

    // Teď je v Tokiu pondělí 17:00, po rezervě před 18:00 tokijského času: úterý se už nestihne ověřit, první čas je
    // středa 8:00 tam.
    expect(customerScript($scene->company, $scene->customerId)->slots[0]->data())
        ->toMatchArray(['starts_at' => '2026-11-11T08:00:00+09:00', 'ends_at' => '2026-11-11T09:00:00+09:00']);
});

it('ID volného času se v čase nemění a čas, který zmizel, už nenajde', function () {
    $scene = Appointments::scene();
    $script = customerScript($scene->company, $scene->customerId);
    $ids = array_map(fn (ScriptSlot $slot) => $slot->id, $script->slots);

    $later = customerScript($scene->company, $scene->customerId, at: '2026-11-09 15:30');
    expect(array_map(fn (ScriptSlot $slot) => $slot->id, $later->slots))->toBe($ids);

    $scene->agreed($script->slots[0]->during);
    expect(customerScript($scene->company, $scene->customerId)->slot($ids[0]))->toBeNull();
});

it('kdo není jasný, volné časy nedostane', function (Closure $person) {
    $scene = Appointments::scene();

    $script = customerScript($scene->company, $person());

    expect($script->slots)->toBe([]);
})->with([
    'místnost bez člověka' => fn () => null,
    'nesmyslné ID' => fn () => 'nesmysl',
    'člověk jiné firmy' => fn () => Appointments::scene(Companies::create('Jiná firma'), '602999888')->customerId,
]);

it('firma se dvěma aktivními členy: není jasné, kdo pojede, volné časy ani návrat nejsou', function () {
    $scene = Appointments::scene();
    absentWorker(absence('2026-11-09', '2026-11-13'));
    Companies::addMember($scene->company, Companies::user());

    $script = customerScript($scene->company, $scene->customerId);

    expect($script->slots)->toBe([])
        ->and($script->topic('return_date'))->toBeNull();
});

it('nepřipojené zdroje kalendáře nedají volné časy', function () {
    $scene = Appointments::scene();
    app()->offsetUnset(AbsenceSource::class);

    expect(customerScript($scene->company, $scene->customerId)->slots)->toBe([]);
});

it('řemeslník je nepřítomný do pátku: volné časy až od návratu a věta s datem návratu', function () {
    $scene = Appointments::scene();
    absentWorker(absence('2026-11-09', '2026-11-13'));

    $script = customerScript($scene->company, $scene->customerId);

    expect($script->slots[0]->data()['starts_at'])->toBe('2026-11-13T08:00:00+01:00')
        ->and($script->topic('return_date')?->content)->toBe([
            'date' => '2026-11-13', 'text' => 'Řemeslník je pryč, zpátky bude: pátek 13. 11.',
        ]);
});

it('tvrzení info přijme přesně tahle témata; den návratu je termín a nové téma musí autor rozhodnout', function () {
    $scene = Appointments::scene();
    absentWorker(absence('2026-11-09', '2026-11-13'));
    $script = customerScript($scene->company, $scene->customerId);
    $claim = new InfoClaim;

    $accepted = array_filter($script->topics, fn (ScriptEntry $topic) => $claim->support(['topic_id' => $topic->id], $script) === $topic->data());

    expect($script->topic('return_date'))->not->toBeNull()
        ->and(array_values(array_map(fn (ScriptEntry $topic) => $topic->id, $accepted)))->toBe(['company_profile']);
});

it('navazující nepřítomnosti: návrat je až po poslední, pozdější dovolená ho neposune', function () {
    $scene = Appointments::scene();
    absentWorker(absence('2026-11-11', '2026-11-13'), absence('2026-11-09', '2026-11-11'), absence('2026-11-20', '2026-11-25'));

    $script = customerScript($scene->company, $scene->customerId);

    expect($script->topic('return_date')?->content['date'])->toBe('2026-11-13')
        ->and($script->slots[0]->data()['starts_at'])->toBe('2026-11-13T08:00:00+01:00');
});

it('nepřítomnost, která skončí dnes: návrat se řekne a první čas je od zítřka', function () {
    $scene = Appointments::scene();
    absentWorker(absence('2026-11-09', '2026-11-10'));

    $script = customerScript($scene->company, $scene->customerId);

    expect($script->topic('return_date')?->content['date'])->toBe('2026-11-10')
        ->and($script->slots[0]->data()['starts_at'])->toBe('2026-11-10T08:00:00+01:00');
});

it('nepřítomnost až později: dnes se o návratu nemluví', function () {
    $scene = Appointments::scene();
    absentWorker(absence('2026-11-20', '2026-11-25'));

    expect(customerScript($scene->company, $scene->customerId)->topic('return_date'))->toBeNull();
});

it('rychlé volby doslova z návrhu; v hovoru bez „Radši zavolám“', function () {
    $company = Companies::create('Hájek podlahy');
    $choices = ['Mám problém, potřebuju opravu', 'Chci nabídku na větší práci', 'Kdy má řemeslník čas'];

    expect(customerScript($company)->quickChoices)->toBe([...$choices, 'Radši zavolám'])
        ->and(customerScript($company, channel: 'phone')->quickChoices)->toBe($choices);
});

/** Pan Hájek ve všech pádech s oslovením, jak ho model dostane ve scénáři (#1061). */
const HAJEK_SPEAKS_FOR = ['name' => 'pan Hájek', 'genitive' => 'pana Hájka', 'dative' => 'panu Hájkovi', 'accusative' => 'pana Hájka', 'instrumental' => 'panem Hájkem'];

/** Řemeslník scény dostane rod a tvary jména, jako by je doplnil model (#1060). */
function namedWorker(Appointments $scene): void
{
    $name = (string) UserContext::run($scene->workerId, fn () => User::query()->whereKey($scene->workerId)->value('name'));
    $actions = app(Actions::class);
    expect($actions->run(Actor::user($scene->workerId), new RecordAccountGender('male', $name))->data['recorded'] ?? null)->toBeTrue();
    NamedMembers::correct(UserContext::run($scene->workerId, fn () => User::query()->findOrFail($scene->workerId)), NamedMembers::HAJEK);
}

it('za pana Hájka (#1061): volba, téma speaks_for, předání i návrat jeho jménem', function () {
    $scene = Appointments::scene();
    absentWorker(absence('2026-11-09', '2026-11-13'));
    namedWorker($scene);

    $script = customerScript($scene->company, $scene->customerId);

    expect($script->quickChoices)->toBe(['Mám problém, potřebuju opravu', 'Chci nabídku na větší práci', 'Kdy má pan Hájek čas', 'Radši zavolám'])
        ->and($script->topic('speaks_for')?->content)->toBe(HAJEK_SPEAKS_FOR)
        ->and($script->topic('return_date')?->content['text'])->toBe('Pan Hájek je pryč, zpátky bude: pátek 13. 11.')
        ->and($script->template('handoff')?->content)->toBe(['text' => 'Tohle vám řekne pan Hájek sám, napíšu mu to.'])
        // Že mluví za něj, je opora jako ostatní témata bez data.
        ->and((new InfoClaim)->support(['topic_id' => 'speaks_for'], $script))->toBe(['id' => 'speaks_for', ...HAJEK_SPEAKS_FOR])
        ->and($script->promptText())->toContain('"id":"speaks_for","name":"pan Hájek","genitive":"pana Hájka","dative":"panu Hájkovi","accusative":"pana Hájka","instrumental":"panem Hájkem"');
});

it('bez tvarů jména téma speaks_for chybí a jméno se nevymýšlí', function () {
    $scene = Appointments::scene();

    $script = customerScript($scene->company, $scene->customerId);

    expect($script->topic('speaks_for'))->toBeNull()
        ->and($script->quickChoices)->toContain('Kdy má řemeslník čas');
});

it('neznámé ID ve scénáři nic nenajde', function () {
    $script = customerScript(Companies::create('Hájek podlahy'));

    expect($script->price('nesmysl'))->toBeNull()
        ->and($script->slot('survey:nesmysl'))->toBeNull()
        ->and($script->topic('nesmysl'))->toBeNull()
        ->and($script->template('nesmysl'))->toBeNull();
});
