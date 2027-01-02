<?php

use App\Domain\Actions\Actor;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\RegisteredBusiness;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\Company;
use App\Domain\Company\Details\CompanyDetails;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SetCompanyDetailsFromRegister\Recheck\RegisterRecheck;
use App\Domain\Proposals\Commands\SetCompanyDetailsFromRegister\SetCompanyDetailsFromRegisterCommand;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\Businesses;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/*
 * Nová živnost se později znovu dohledá v registru (#209): firmě, jejíž údaje řekl řemeslník sám i s IČO, nabídne denní
 * příkaz převzetí kartou „Převzít údaje firmy z registru?“ (#1497), jakmile (falešný) registr její IČO vede. Bez
 * souhlasu vlastníka se údaje nemění; souhlas jde stejnou cestou jako karta od Báry.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | ruční údaje s IČO, registr IČO nevede | nic |
 * | registr IČO vede | jedna karta vlastníkovi v rozhovoru, údaje firmy beze změny |
 * | další běhy, i po zamítnutí karty nebo potvrzeném zrušení a po další změně firmy | druhá karta nevznikne |
 * | zamítnuto a řemeslník ruční údaje potvrdí znovu | nová karta |
 * | firma se změnila před souhlasem (nový účet) a souhlas skončil konfliktem | další běh založí platnou kartu |
 * | karta převzetí od Báry už čeká | druhá karta nevznikne |
 * | souhlas s kartou | údaje z registru celé, zdroj `register`; firma se dál nehledá |
 * | ruční údaje bez IČO, údaje z registru, potvrzení starší než lhůta | registr se neptá |
 * | subjekt v registru zanikl | nic |
 * | firma mezi výběrem a nabídkou údaje z registru převzala | nabídka ji přeskočí, registru se neptá |
 * | registr neodpovídá | po pěti výpadcích za sebou běh skončí bez chyby, další běh kartu založí |
 * | nečekaná odpověď jen k jednomu IČO | firmy za ním kartu dostanou |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Sleep::fake();
    // Rozhodnutí o kartě má čas databáze, potvrzení údajů čas aplikace: test proto stojí na skutečném teď.
    $this->now = CarbonImmutable::now()->startOfSecond();
    test()->travelTo($this->now);
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Proposals::tradesman($this->company);
    // Řemeslník řekl údaje sám: nová živnost s IČO, které registr zatím nevede.
    $this->told = function (?string $ico = Businesses::PRAGUE, ?Company $company = null, ?string $owner = null): void {
        $company = Companies::find(($company ?? $this->company)->id);
        $details = CompanyDetails::told('Jan Zkušební', $ico === null ? null : Ico::parse($ico), null, false, new BusinessAddress('Dlouhá', '1', 'Brno', '60200', 'CZ'), null);
        // IČO firmě dává jen podepsaná karta (#1498): test ho nastaví, jako by ji řemeslník potvrdil, a uloží zbytek údajů.
        CompanyDetailsApi::identified($company->id, $ico, false);
        expect(CompanyActions::run($company, new ConfirmCompanyDetails($details, $company->version), actor: Actor::tradesman($company->id, $owner ?? $this->owner))->ok())->toBeTrue();
    };
    $this->recheck = fn () => test()->artisan('companies:recheck-register')->assertSuccessful();
    $this->cards = fn (?Company $company = null): array => CompanyContext::run(($company ?? $this->company)->id, fn () => DB::table('proposals')
        ->whereRaw("payload->'command'->>'type' = ?", [SetCompanyDetailsFromRegisterCommand::NAME])->orderBy('created_at')
        ->get(['id', 'subject_type', 'subject_id', 'requires_signature', 'payload'])->map(fn (object $row) => [...(array) $row, 'payload' => json_decode($row->payload, true)])->all());
    // Běžný krok nové firmy, který zvedne verzi (účet, předvolba, cenový základ…).
    $this->changeCompany = fn () => DB::connection(Connections::OWNER)->table('companies')->where('id', $this->company->id)->update(['version' => DB::raw('version + 1')]);
    $this->lookups = 0;
    Businesses::fake()->onLookup(function () {
        $this->lookups++;
    });
});

it('firma zapsaná jako nová živnost se po objevení v registru nabídne k převzetí; bez potvrzení se údaje nemění', function () {
    ($this->told)();

    ($this->recheck)();
    expect(($this->cards)())->toBe([])->and($this->lookups)->toBe(1);

    Businesses::fake()->add(Businesses::prague());
    ($this->recheck)();
    $cards = ($this->cards)();
    $company = Companies::find($this->company->id);

    expect($cards)->toHaveCount(1)
        ->and([$cards[0]['subject_type'], $cards[0]['subject_id'], $cards[0]['requires_signature']])->toBe(['conversation', $this->owner, true])
        ->and($cards[0]['payload']['text'])->toBe('Převzít údaje firmy z registru? Mění se sídlo: Dlouhá 1, 60200 Brno, CZ → Zkušební 1522/53a, 16200 Praha 6, CZ; DIČ: nic → CZ7801011234; '
            .'plátcovství DPH: neplátce → plátce; právní forma: nic → Fyzická osoba podnikající dle živnostenského zákona.')
        ->and([$company->ico, $company->dic, $company->vat_payer, $company->address_city, $company->details_source?->value, $company->legal_form])
        ->toBe([Businesses::PRAGUE, null, false, 'Brno', 'manual', null]);
});

it('nabídka je jedna: další běhy ani zamítnutá karta druhou nezaloží', function () {
    ($this->told)();
    Businesses::fake()->add(Businesses::prague());

    ($this->recheck)();
    ($this->recheck)();
    expect(($this->cards)())->toHaveCount(1);

    expect(Proposals::answer($this->company, $this->owner, ($this->cards)()[0]['id'], ['decision' => 'decline'])->ok())->toBeTrue();
    Turns::drainEvents();
    test()->travel(1)->days();
    ($this->changeCompany)();
    ($this->recheck)();

    expect(($this->cards)())->toHaveCount(1)
        ->and(Companies::find($this->company->id)->details_source?->value)->toBe('manual');

    ($this->told)();
    ($this->recheck)();
    expect(($this->cards)())->toHaveCount(2);
});

it('zrušení, které řemeslník potvrdil, je zamítnutí; kartu staženou parťákem další běh nad změněnou firmou nabídne znovu', function (bool $byTradesman, int $cards) {
    ($this->told)();
    Businesses::fake()->add(Businesses::prague());
    ($this->recheck)();
    $card = ($this->cards)()[0]['id'];
    if ($byTradesman) {
        test()->travel(25)->hours();
        Proposals::followUp();
        expect(app(DomainProposals::class)->confirmCancel(Actor::tradesman($this->company->id, $this->owner), $card, 'cancel')->ok())->toBeTrue();
    } else {
        expect(app(DomainProposals::class)->withdraw(Actor::assistantFor($this->company->id, $this->owner), $card, 'withdraw')->ok())->toBeTrue();
    }

    ($this->changeCompany)();
    ($this->recheck)();

    expect(($this->cards)())->toHaveCount($cards);
})->with(['řemeslník' => [true, 1], 'parťák' => [false, 2]]);

it('změna firmy před souhlasem nabídku nezahodí: po konfliktu další běh založí platnou kartu', function () {
    ($this->told)();
    Businesses::fake()->add(Businesses::prague());
    ($this->recheck)();
    ($this->changeCompany)();

    // Otevřená karta se nenásobí, ani když ji změna firmy předběhla.
    ($this->recheck)();
    expect(($this->cards)())->toHaveCount(1);

    Proposals::approveSigned($this->company, $this->owner, ($this->cards)()[0]['id']);
    Turns::drainEvents();
    expect(Companies::find($this->company->id)->details_source?->value)->toBe('manual');

    test()->travel(1)->days();
    ($this->recheck)();
    $cards = ($this->cards)();
    expect($cards)->toHaveCount(2)
        ->and(Proposals::approveSigned($this->company, $this->owner, $cards[1]['id'])->ok())->toBeTrue();
    Turns::drainEvents();
    expect(Companies::find($this->company->id)->details_source?->value)->toBe('register');
});

it('čeká-li už karta převzetí od Báry, běh druhou nezaloží', function () {
    ($this->told)();
    $input = CompanyContext::run($this->company->id, fn () => SetCompanyDetailsFromRegisterCommand::input(Company::current()->version, Businesses::lhota()));
    $payload = ['command' => ['type' => SetCompanyDetailsFromRegisterCommand::NAME, 'input' => $input]];
    expect(app(DomainProposals::class)->raise(Actor::assistantFor($this->company->id, $this->owner), new RaiseProposal(ApprovalType::NAME, ConversationSubject::NAME, $this->owner, $payload, 'bara', about: About::card()))->ok())->toBeTrue();
    Businesses::fake()->add(Businesses::prague());

    ($this->recheck)();

    expect(($this->cards)())->toHaveCount(1)->and($this->lookups)->toBe(0);
});

it('souhlas s kartou převezme údaje z registru a firma se dál nehledá', function () {
    ($this->told)();
    Businesses::fake()->add(Businesses::prague());
    ($this->recheck)();

    expect(Proposals::approveSigned($this->company, $this->owner, ($this->cards)()[0]['id'])->ok())->toBeTrue();
    Turns::drainEvents();
    $company = Companies::find($this->company->id);
    $before = $this->lookups;
    ($this->recheck)();

    expect([$company->ico, $company->dic, $company->vat_payer, $company->address_city, $company->details_source?->value, $company->legal_form])
        ->toBe([Businesses::PRAGUE, 'CZ7801011234', true, 'Praha 6', 'register', '101'])
        ->and($this->lookups)->toBe($before);
});

it('registru se neptá na firmu bez IČO, s údaji z registru ani po lhůtě', function () {
    ($this->told)(null);
    $fromRegister = Companies::create('Novák instalace');
    $registerOwner = Proposals::tradesman($fromRegister);
    Businesses::fake()->add(Businesses::lhota(), Businesses::prague());
    $lhota = Businesses::lhota();
    CompanyDetailsApi::identified($fromRegister->id, $lhota->ico->value, $lhota->vatPayer);
    expect(CompanyActions::run($fromRegister, new ConfirmCompanyDetails(CompanyDetails::fromRegister($lhota), $fromRegister->version), actor: Actor::tradesman($fromRegister->id, $registerOwner))->ok())->toBeTrue();

    ($this->recheck)();
    expect($this->lookups)->toBe(0);

    ($this->told)();
    test()->travel(config('business_register.recheck_days'))->days();
    test()->travel(1)->minutes();
    ($this->recheck)();
    expect($this->lookups)->toBe(0)->and(($this->cards)())->toBe([]);

    test()->travelBack();
    test()->travelTo($this->now->addDays(config('business_register.recheck_days')));
    ($this->recheck)();
    expect($this->lookups)->toBe(1)->and(($this->cards)())->toHaveCount(1);
});

it('nabídka sama firmu, která na registr nečeká, přeskočí, i když ji výběr pustí', function (array $columns) {
    // Mezi výběrem firem a nabídkou mohla firma údaje z registru převzít jinou cestou.
    ($this->told)();
    Businesses::fake()->add(Businesses::prague());
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->company->id)->update($columns);

    expect(app(RegisterRecheck::class)->offer($this->company->id))->toBeFalse()
        ->and($this->lookups)->toBe(0)
        ->and(($this->cards)())->toBe([]);
})->with(['údaje z registru' => [['details_source' => 'register']], 'převzatá právní forma' => [['legal_form' => '101']], 'převzatý název právní formy' => [['legal_form_name' => 'Fyzická osoba']]]);

it('zaniklý subjekt nenabídne', function () {
    ($this->told)();
    $prague = Businesses::prague();
    Businesses::fake()->add(new RegisteredBusiness($prague->ico, $prague->name, null, false, $prague->address, $prague->legalForm, $prague->establishedOn, '2027-02-01'));

    ($this->recheck)();

    expect(($this->cards)())->toBe([])->and($this->lookups)->toBe(1);
});

it('když registr neodpovídá, běh skončí bez chyby a další běh kartu založí', function () {
    ($this->told)();
    foreach (range(1, 5) as $number) {
        $second = Companies::create("Novák instalace {$number}");
        ($this->told)(Businesses::LHOTA, $second, Proposals::tradesman($second));
    }
    Businesses::fake()->add(Businesses::prague(), Businesses::lhota());
    Businesses::fake()->unavailable();

    ($this->recheck)();
    // Po pěti výpadcích za sebou se na šestou firmu neptá.
    expect($this->lookups)->toBe(5)->and(($this->cards)())->toBe([])->and(($this->cards)($second))->toBe([]);

    Businesses::fake()->unavailable(false);
    ($this->recheck)();
    expect(($this->cards)())->toHaveCount(1)->and(($this->cards)($second))->toHaveCount(1);
});

it('firma, na kterou se registr neptal, výpadky za sebou nepřeruší', function () {
    foreach ([Businesses::LHOTA, Businesses::LHOTA, Businesses::PRAGUE, Businesses::LHOTA, Businesses::LHOTA, Businesses::LHOTA, Businesses::LHOTA] as $number => $ico) {
        $company = Companies::create("Novák instalace {$number}");
        ($this->told)($ico, $company, Proposals::tradesman($company));
    }
    // Pražská firma má kartu, takže další běh se na ni neptá.
    Businesses::fake()->add(Businesses::prague());
    ($this->recheck)();
    Businesses::fake()->unavailable();
    $this->lookups = 0;

    ($this->recheck)();

    expect($this->lookups)->toBe(5);
});

it('jedno IČO, na které registr odpovídá nečekaně, nezablokuje firmy za ním a mezi dotazy je prodleva', function () {
    ($this->told)();
    $second = Companies::create('Novák instalace');
    ($this->told)(Businesses::LHOTA, $second, Proposals::tradesman($second));
    Businesses::fake()->add(Businesses::prague(), Businesses::lhota());
    Businesses::fake()->brokenFor(Businesses::PRAGUE);

    ($this->recheck)();

    expect(($this->cards)())->toBe([])->and(($this->cards)($second))->toHaveCount(1);
    Sleep::assertSleptTimes(2);
});

it('plánovač pouští dohledání jednou denně', function () {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event) => str_contains((string) $event->command, 'companies:recheck-register')));

    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('40 3 * * *');
});
