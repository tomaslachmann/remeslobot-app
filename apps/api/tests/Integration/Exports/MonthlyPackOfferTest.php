<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\PackOffer\DuePackOffers;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\Messages\PackClaim;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Proposals\Commands\SendAccountantPack\SendAccountantPackCommand;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;
use Tests\Support\Subscriptions;

/*
 * Měsíční balík se první pracovní den ráno nabídne k poslání účetní (#2442). 1. 11. 2026 je neděle, první pracovní den tedy
 * pondělí 2. 11.; 1. 1. 2027 je svátek a pátek, první pracovní den pondělí 4. 1.
 *
 * | Situace | Co řemeslník dostane |
 * |---|---|
 * | balík vznikl sám v neděli 1. 11. | v neděli nic, v pondělí v 7:00 jednu kartu, oznámení žádné |
 * | první den měsíce je svátek nebo víkend | karta až první pracovní den |
 * | firma pracuje i v neděli | karta 1. 11. |
 * | firma nemá v týdnu žádný pracovní den | karta prvního |
 * | balík hotový až po ránu | karta hned |
 * | balík hotový v noci | karta v 6:00 |
 * | v balíku něco chybí | karta řekne co, bez popisu nákladu |
 * | více firem, opakovaný běh, událost podruhé | každá firma jednu kartu |
 * | jiné časové pásmo | ráno je v pásmu firmy |
 * | měsíc bez dokladů i nákladů | nic |
 * | balík mezitím odešel, nebo už kartu měl | nic dalšího |
 * | řemeslník si o balík řekl, dokud se skládal | slíbené oznámení hned, karta žádná |
 * | řemeslník si nechal sestavit novější | jen oznámení toho novějšího |
 * | podklady se do rána změnily, balík zahodil výmaz | sestaví se nový a karta je nad ním |
 * | do rána není co balit | nic |
 * | chybí účetní, její e-mail, účetní si nepřeje zprávy, účetních je víc | jedno oznámení s otázkou |
 * | úsporný režim | jedno oznámení o hotovém balíku, karta ne |
 * | dohoda „jednej sama“ | karta čeká na řemeslníka (#2443) |
 * | karta z minulého měsíce ještě čeká | zůstane a nová přibude |
 */

uses(CleanDatabase::class);

const OFFERED = 'Balík pro účetní za říjen 2026 je připravený. Když mi řekneš, pošlu ho účetní.';

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/pack-offer-'.Str::uuid7()]);
    Queue::fake([BuildExport::class, RunAssistantTurn::class]);
    Outbound::at('2026-10-20 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Proposals::tradesman($this->company);
    // Konzumenti začínají od svého prvního běhu.
    app(EventConsumers::class)->run();

    /** Minuta plánovače: měsíční balík, složení čekajících balíků, zralé podněty a konzumenti (dvakrát). */
    $this->tick = function (string $local): void {
        Outbound::at($local);
        test()->artisan('exports:monthly-pack')->assertSuccessful();
        ($this->build)();
        test()->artisan('assistant:cues')->assertSuccessful();
        app(EventConsumers::class)->run();
        app(EventConsumers::class)->run();
    };
    $this->build = function (): void {
        foreach (DB::connection(Connections::OWNER)->table('company_exports')->where('state', CompanyExport::PREPARING)->get() as $export) {
            app()->call([new BuildExport($export->company_id, $export->id), 'handle']);
        }
    };
    /** Co řemeslník dostal, od nejstaršího: [druh, text]. */
    $this->told = fn (?string $company = null): array => CompanyContext::run($company ?? $this->company->id, fn () => DB::table('proposals')
        ->orderBy('created_at')->orderBy('id')->get()->map(fn (object $row) => [$row->type, json_decode($row->payload, true)['text']])->all());
    $this->packs = fn (): array => CompanyContext::run($this->company->id, fn () => CompanyExport::query()->orderBy('created_at')->orderBy('id')->pluck('id')->all());
    $this->card = fn (string $month = 'říjen 2026', string $extra = ''): array => ['approval', "Poslat balík pro účetní za {$month} na jana@ucto.cz (Jana Účetní)? Odkaz v e-mailu bude platit 14 dní.{$extra}"];
    $this->week = fn (array $days) => DB::connection(Connections::OWNER)->table('calendar_settings')->updateOrInsert(['company_id' => $this->company->id], [
        'id' => (string) Str::uuid7(), 'survey_minutes' => 60, 'working_hours' => json_encode((object) array_fill_keys($days, [['08:00', '16:00']])), 'created_at' => now(), 'updated_at' => now(),
    ]);
});

afterEach(function () {
    File::deleteDirectory(config('files.root'));
    Outbound::resetClock();
});

it('neděle prvního: balík vznikne potichu a v pondělí ráno přijde jedna karta do rozhovoru vlastníka, bez oznámení a bez modelu', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);

    ($this->tick)('2026-11-01 07:00');
    ($this->tick)('2026-11-02 06:59');
    expect(($this->told)())->toBe([]);

    ($this->tick)('2026-11-02 07:00');
    ($this->tick)('2026-11-02 08:00');
    ($this->tick)('2026-11-03 07:00');

    expect(($this->told)())->toBe([($this->card)()]);
    $card = CompanyContext::run($this->company->id, fn () => DB::table('proposals')->first(['subject_type', 'subject_id', 'status']));
    expect([$card->subject_type, $card->subject_id, $card->status])->toBe(['conversation', $this->owner, 'pending'])
        ->and(CompanyContext::run($this->company->id, fn () => AssistantCue::query()->where('source_ref', 'like', 'export:%')->sole()->wake_requested_at))->toBeNull();
});

it('událost zpracovaná podruhé druhou kartu nezaloží, ani po odmítnutí první', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    ($this->tick)('2026-11-01 07:00');
    ($this->tick)('2026-11-02 07:00');
    CompanyContext::run($this->company->id, function () {
        $id = DB::table('domain_events')->where('type', 'assistant.cue_updated')->whereRaw("payload->>'drop_reason' = 'pack_offered'")->value('id');
        app(DuePackOffers::class)->handle(app(EventLog::class)->findById((string) $id));
    });

    expect(($this->told)())->toBe([($this->card)()]);
});

it('nabídka přijde první pracovní den firmy', function (?array $week, string $month, string $before, string $at, string $spoken) {
    $week === null || ($this->week)($week);
    Outbound::at("{$month}-10 10:00");
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company, "{$month}-02");
    $first = LocalDate::fromString("{$month}-01")->plusDays(31)->firstOfMonth();

    ($this->tick)("{$first} 07:00");
    if ($before !== '') {
        ($this->tick)($before);
        expect(($this->told)())->toBe([]);
        ($this->tick)($at);
    }

    expect(($this->told)())->toBe([($this->card)($spoken)]);
})->with([
    'pracovní den prvního' => [null, '2026-11', '', '', 'listopad 2026'],
    'svátek a po něm víkend' => [null, '2026-12', '2027-01-03 07:00', '2027-01-04 07:00', 'prosinec 2026'],
    'firma pracuje i v neděli' => [[1, 7], '2026-10', '', '', 'říjen 2026'],
    'firma pracuje jen ve středu' => [[3], '2026-10', '2026-11-03 07:00', '2026-11-04 07:00', 'říjen 2026'],
    'prázdný týden' => [[], '2026-10', '', '', 'říjen 2026'],
]);

it('balík hotový až po ránu prvního pracovního dne se nabídne hned', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company, '2026-10-02');
    Outbound::at('2026-11-01 07:00');
    test()->artisan('exports:monthly-pack')->assertSuccessful();

    ($this->tick)('2026-11-02 06:30');
    expect(($this->told)())->toBe([]);
    ($this->tick)('2026-11-02 07:00');
    expect(($this->told)())->toBe([($this->card)()]);

    AccountantPacks::cost($this->company, '2026-10-03');
    CompanyActions::run($this->company, new StartExport(ExportKinds::ACCOUNTANT, LocalDate::fromString('2026-10-01'), offer: true), actor: Actor::tradesman($this->company->id, $this->owner));
    ($this->tick)('2026-11-02 11:20');

    expect(($this->told)())->toBe([($this->card)(), ($this->card)()]);
});

it('balík hotový v noci se nabídne až v 6:00', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-02 23:00');
    CompanyActions::run($this->company, new StartExport(ExportKinds::ACCOUNTANT, LocalDate::fromString('2026-10-01'), offer: true), actor: Actor::tradesman($this->company->id, $this->owner));

    ($this->tick)('2026-11-02 23:01');
    ($this->tick)('2026-11-03 05:59');
    expect(($this->told)())->toBe([]);
    ($this->tick)('2026-11-03 06:00');

    expect(($this->told)())->toBe([($this->card)()]);
});

it('co v balíku chybí, stojí na kartě; popis nákladu na ní není a delší výčet se zkrátí', function () {
    AccountantPacks::accountant($this->company);
    foreach (['02', '03', '04', '05'] as $day) {
        AccountantPacks::cost($this->company, "2026-10-{$day}");
    }
    ($this->tick)('2026-11-01 07:00');
    $damage = fn (string $sql) => DB::connection(Connections::OWNER)->statement($sql);
    $damage("update company_export_items set missing = '[\"fotka\"]' where item_id in (select id from costs where purchased_on = '2026-10-02')");
    $damage('update company_exports set missing = 1');
    ($this->tick)('2026-11-02 07:00');

    $amount = SpokenAmount::of(20005, 'CZK');
    expect(($this->told)())->toBe([($this->card)(extra: " Co v něm není úplné: náklad {$amount}, 2. října: chybí fotka.")]);

    $damage("update company_export_items set missing = '[\"fotka\"]'");
    $damage('update company_exports set missing = 5');
    $text = CompanyContext::run($this->company->id, fn () => app(SendAccountantPackCommand::class)
        ->text(json_decode((string) DB::table('proposals')->value('payload'), true)['command']['input']));
    expect($text)->toEndWith('; neúplných záznamů je celkem 4, ostatní mají poznámku v tabulkách balíku; část podkladů se nepodařilo připravit, která to je, říká seznam v balíku.')
        ->and(substr_count((string) $text, 'chybí fotka'))->toBe(3)
        ->and($text)->not->toContain('Parkovné');
});

it('víc firem: každá dostane nabídku ve svém pásmu a jen o sobě', function () {
    $auckland = Companies::create('Novák instalace');
    Proposals::tradesman($auckland);
    DB::connection(Connections::OWNER)->table('companies')->where('id', $auckland->id)->update(['timezone' => 'Pacific/Auckland']);
    AccountantPacks::accountant($this->company);
    AccountantPacks::accountant($auckland);
    AccountantPacks::cost($this->company);
    AccountantPacks::cost($auckland);

    // V Aucklandu (UTC+13) je pondělí sedm ráno, když je v Praze neděle 19:00.
    ($this->tick)('2026-10-31 19:00');
    ($this->tick)('2026-11-01 07:00');
    ($this->tick)('2026-11-01 18:59');
    expect(($this->told)($auckland->id))->toBe([]);
    ($this->tick)('2026-11-01 19:00');
    expect(($this->told)($auckland->id))->toBe([($this->card)()])->and(($this->told)())->toBe([]);

    ($this->tick)('2026-11-02 07:00');
    expect(($this->told)($auckland->id))->toBe([($this->card)()])->and(($this->told)())->toBe([($this->card)()]);
});

it('měsíc bez dokladů i nákladů nenabízí nic', function () {
    AccountantPacks::accountant($this->company);

    ($this->tick)('2026-11-01 07:00');
    ($this->tick)('2026-11-02 07:00');

    expect(($this->told)())->toBe([]);
});

it('balík, který do rána odešel, se nenabízí ani neoznámí', function (bool $reduced) {
    $accountant = AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    ($this->tick)('2026-11-01 07:00');
    AccountantPacks::send($this->company, $accountant, ($this->packs)()[0]);
    // Karta zmizí z evidence, ať rozhoduje jen odeslaná zpráva.
    DB::connection(Connections::OWNER)->table('proposals')->update(['payload' => json_encode(['text' => 'odeslaná'])]);
    if ($reduced) {
        Subscriptions::payments();
        CompanyActions::run($this->company, SwitchReducedMode::enter(TrialEndReason::NAME));
    }

    ($this->tick)('2026-11-02 07:00');

    expect(($this->told)())->toBe([['approval', 'odeslaná']]);
})->with(['běžný provoz' => [false], 'úsporný režim' => [true]]);

it('balík, ke kterému už karta čeká nebo byla odmítnutá, druhou nedostane', function (string $status) {
    $accountant = AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    ($this->tick)('2026-11-01 07:00');
    $input = ['export_id' => ($this->packs)()[0], 'person_id' => $accountant, 'email' => 'jana@ucto.cz'];
    $card = Proposals::raise($this->company, 'approval', ['command' => ['type' => 'send_accountant_pack', 'input' => $input]], $this->owner, subjectType: 'conversation');
    expect($card->ok())->toBeTrue((string) $card->reason);
    DB::connection(Connections::OWNER)->table('proposals')->update(['status' => $status]);

    ($this->tick)('2026-11-02 07:00');

    expect(($this->told)())->toBe([($this->card)()]);
})->with(['pending', 'withdrawn']);

it('kdo si o balík řekne, dokud se skládá, dostane slíbené oznámení a kartu ne', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-01 07:00');
    test()->artisan('exports:monthly-pack')->assertSuccessful();
    $again = CompanyActions::run($this->company, new StartExport(ExportKinds::ACCOUNTANT, LocalDate::fromString('2026-10-01')), actor: Actor::tradesman($this->company->id, $this->owner));
    expect($again->data['started'])->toBeFalse();

    ($this->tick)('2026-11-01 07:01');
    expect(($this->told)())->toBe([['notice', OFFERED]]);

    ($this->tick)('2026-11-02 07:00');
    expect(($this->told)())->toBe([['notice', OFFERED]]);
});

it('novější balík na přání nabídku staršího nahradí, i když se ráno teprve skládá', function (bool $built) {
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    ($this->tick)('2026-11-01 07:00');
    Outbound::at('2026-11-01 15:00');
    CompanyActions::run($this->company, new StartExport(ExportKinds::ACCOUNTANT, LocalDate::fromString('2026-10-01')), actor: Actor::tradesman($this->company->id, $this->owner));
    $built && ($this->build)();

    Outbound::at('2026-11-02 07:00');
    test()->artisan('assistant:cues')->assertSuccessful();
    app(EventConsumers::class)->run();

    expect(($this->told)())->toBe($built ? [['notice', OFFERED]] : []);
})->with(['hotový' => [true], 'skládá se' => [false]]);

it('neúspěšný novější balík nabídku staršího nezruší', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    ($this->tick)('2026-11-01 07:00');
    Outbound::at('2026-11-01 15:00');
    $new = CompanyActions::run($this->company, new StartExport(ExportKinds::ACCOUNTANT, LocalDate::fromString('2026-10-01')), actor: Actor::tradesman($this->company->id, $this->owner));
    DB::connection(Connections::OWNER)->table('company_exports')->where('id', $new->data['export_id'])->update(['state' => CompanyExport::FAILED]);

    ($this->tick)('2026-11-02 07:00');

    expect(($this->told)())->toBe([($this->card)()]);
});

it('podklady se do rána změnily, nebo balík zahodil výmaz: sestaví se nový a karta je až nad ním', function (Closure $change) {
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    ($this->tick)('2026-11-01 07:00');
    Outbound::at('2026-11-01 15:00');
    $change($this->company);

    ($this->tick)('2026-11-02 07:00');
    expect(($this->told)())->toBe([])->and(($this->packs)())->toHaveCount(2);
    ($this->tick)('2026-11-02 07:01');
    ($this->tick)('2026-11-02 07:02');

    expect(($this->told)())->toBe([($this->card)()])->and(($this->packs)())->toHaveCount(2);
    $input = CompanyContext::run($this->company->id, fn () => json_decode((string) DB::table('proposals')->value('payload'), true)['command']['input']);
    expect($input['export_id'])->toBe(($this->packs)()[1]);
})->with([
    'přibyl náklad' => [fn ($company) => AccountantPacks::cost($company, '2026-10-30')],
    'výmaz člověka' => [fn ($company) => expect(People::run($company, new ErasePerson(People::create($company, 'Petr Zákazník', '+420602111222', [PersonRole::Customer])))->ok())->toBeTrue()],
]);

it('jediný náklad měsíce se do rána zrušil: nabízet není co', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    ($this->tick)('2026-11-01 07:00');
    Outbound::at('2026-11-01 15:00');
    $cost = CompanyContext::run($this->company->id, fn () => DB::table('costs')->value('id'));
    expect(app(Actions::class)->run(Actor::tradesman($this->company->id, $this->owner), new CancelCost($cost, 1))->ok())->toBeTrue();

    ($this->tick)('2026-11-02 07:00');
    ($this->tick)('2026-11-02 07:01');

    expect(($this->told)())->toBe([])->and(($this->packs)())->toHaveCount(1);
});

it('poslat není komu: jedno oznámení s otázkou, karta ne', function (Closure $people, string $question) {
    AccountantPacks::cost($this->company);
    $people($this->company);

    foreach (['2026-11-01 07:00', '2026-11-02 07:00', '2026-11-03 07:00'] as $at) {
        ($this->tick)($at);
    }

    expect(($this->told)())->toBe([['notice', OFFERED.' '.$question]]);
})->with([
    'účetní není' => [fn ($company) => null, 'Účetní ale nemám zapsanou: napiš mi její jméno a e-mail.'],
    'účetní nemá e-mail' => [fn ($company) => AccountantPacks::accountant($company, null), 'Nemám ale její e-mail, na který jde psát: napiš mi ho.'],
    'účetní si nepřeje zprávy' => [fn ($company) => People::run($company, new SetContactRefusal(AccountantPacks::accountant($company), true)), 'Zapsaná účetní si ale nepřeje dostávat zprávy: napiš mi, komu ho mám poslat.'],
    'účetních je víc' => [function ($company) {
        AccountantPacks::accountant($company);
        AccountantPacks::accountant($company, 'eva@ucto.cz', 'Eva Účetní', '+420602555222');
    }, 'Účetních ale máš zapsaných víc: napiš mi, které ho mám poslat.'],
]);

it('v úsporném režimu přijde první pracovní den oznámení o hotovém balíku, karta ne', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    Subscriptions::payments();
    CompanyActions::run($this->company, SwitchReducedMode::enter(TrialEndReason::NAME));
    expect(Companies::find($this->company->id)->mode)->toBe(CompanyMode::Reduced);

    ($this->tick)('2026-11-01 07:00');
    expect(($this->told)())->toBe([]);
    ($this->tick)('2026-11-02 07:00');

    expect(($this->told)())->toBe([['notice', OFFERED]]);
});

it('karta z minulého měsíce zůstane a nová řekne, za který měsíc účetní ještě nic nedostala', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    ($this->tick)('2026-11-01 07:00');
    ($this->tick)('2026-11-02 07:00');
    AccountantPacks::cost($this->company, '2026-11-02');

    ($this->tick)('2026-12-01 07:00');

    expect(($this->told)())->toBe([($this->card)(), ($this->card)('listopad 2026', ' Podklady za říjen 2026 jsem účetní ještě neposlala. Když mi řekneš, nachystám je k odeslání.')]);
});

it('balík, který nahrazuje už odeslaný z neúplného měsíce, to na kartě řekne', function () {
    $accountant = AccountantPacks::accountant($this->company);
    AccountantPacks::send($this->company, $accountant, AccountantPacks::ready($this->company));
    Outbound::at('2026-10-25 10:00');
    AccountantPacks::cost($this->company, '2026-10-25');

    ($this->tick)('2026-11-01 07:00');
    ($this->tick)('2026-11-02 07:00');

    $told = ($this->told)();
    expect(end($told))->toBe(($this->card)(extra: ' '.PackClaim::SENT_BEFORE));
});

it('s dohodou „jednej sama“ karta pořád čeká na řemeslníka', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    expect(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'do_and_tell', 'area' => 'accountant_pack'])->ok())->toBeTrue();

    ($this->tick)('2026-11-01 07:00');
    ($this->tick)('2026-11-02 07:00');

    expect(($this->told)())->toBe([($this->card)()])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('proposals')->value('status')))->toBe('pending');
});
