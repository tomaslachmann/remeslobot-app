<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\Events\EventConsumers;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Names\PersonNameAsk;
use App\Domain\Push\SendPush;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Receipts\DeliveryReceipt;
use App\Domain\Rooms\Outbound\Receipts\DeliveryReceipts;
use App\Domain\Users\Gender\AccountGenderAsk;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Push\TradesmanPhone;
use Tests\Support\Rules;

/*
 * Měsíční balík pro účetní řízený dohodami (ADR 0051, #2538; čísla scénářů z dohody-scenare.md). 1. 11. 2026 je neděle,
 * první pracovní den pondělí 2. 11. Telefon je skutečná cesta push až po bránu, e-mail falešný ovladač.
 *
 * | Scénář | Dohody | Výsledek |
 * |---|---|---|
 * | 1 | činnost vypnutá | nic se neskládá, nikdo nic nedostane |
 * | 2 | „zeptej se“, potichu | karta v aplikaci, telefon mlčí |
 * | 3 | „zeptej se“ (i bez dohody) | karta a telefon |
 * | 4, 5 | „posílej sama“, s „dej vědět“ i bez něj | e-mail odejde a řemeslník se to dozví |
 * | 6 | „posílej sama“, „nedávej vědět“ | e-mail odejde, zpráva žádná |
 * | potichu | „posílej sama“, potichu | e-mail odejde, zpráva jen v aplikaci |
 * | 1–6 v úsporném režimu | stejně, model se nevolá |
 * | 18 | jako 6, e-mail na první pokus nevyšel | nikoho nebudí |
 * | 19 | jako 6, e-mail se definitivně nedoručil | zpráva a telefon |
 * | 26, 27 | činnost vypnutá, řemeslník si o balík řekne (i v úsporném režimu) | jednou se složí, dohoda zůstane |
 * | 36 | „posílej sama“, činnost vypnutá | nic |
 * | 47 | potichu nebo „nedávej vědět“, balík se nepodařilo složit | zpráva jen v aplikaci |
 * | 48 | totéž, ale o balík si řekl | zpráva a telefon |
 */

uses(CleanDatabase::class);

const MONTHLY_CARD = 'Poslat balík pro účetní za říjen 2026 na jana@ucto.cz (Jana Účetní)? Odkaz v e-mailu bude platit 14 dní.';

const MONTHLY_SENT = 'Balík pro účetní za říjen 2026 odešel účetní e-mailem.';

const MONTHLY_UNSENT = 'Balík pro účetní za říjen 2026 se nepodařilo odeslat.';

const MONTHLY_FAILED = 'Balík pro účetní za říjen 2026 se nepodařilo připravit. Zkus to prosím znovu.';

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/pack-agreements-'.Str::uuid7()]);
    Queue::fake([BuildExport::class, RunAssistantTurn::class, SendPush::class]);
    Outbound::at('2026-10-20 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Proposals::tradesman($this->company);
    $this->agree = fn (string $kind, array $params): string => Rules::id(Rules::agree($this->company, $kind, 'company', null, Rules::COMPOSED, $params));
    $this->activity = fn (bool $enabled): string => Rules::activity($this->company, $enabled);
    /** Dohody o poslání a o komunikaci; `quiet` řemeslníkovi zatím nabídnout nejde (#2539), proto je uložené přímo. */
    $this->agreements = function (?string $level, ?string $mode): void {
        if ($level !== null) {
            ($this->agree)('autonomy', ['level' => $level, 'area' => 'accountant_pack']);
        }
        if ($mode !== null) {
            Rules::written($this->company, 'notify', 'company', $this->company->id, ['mode' => $mode, 'topic' => 'accountant_pack']);
        }
    };
    $this->phone = TradesmanPhone::of($this->company->id, $this->owner);
    /** Hodina plánovače: měsíční balík a jeho složení, exekutor, odchozí zprávy a konzumenti. */
    $this->tick = function (string $local): void {
        Outbound::at($local);
        test()->artisan('exports:monthly-pack')->assertSuccessful();
        foreach (($this->packs)() as [$id, , $state]) {
            if ($state === CompanyExport::PREPARING) {
                AccountantPacks::build($this->company, $id);
            }
        }
        ($this->settle)();
    };
    $this->settle = function (): void {
        app(EventConsumers::class)->run();
        Outbound::dispatch(now('Europe/Prague')->addMinutes(5)->format('Y-m-d H:i'));
        app(EventConsumers::class)->run();
    };
    /** Exporty firmy od nejstaršího: [ID, měsíc, stav, složila ho Bára sama]. */
    $this->packs = fn (): array => CompanyContext::run($this->company->id, fn () => CompanyExport::query()->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (CompanyExport $export) => [$export->id, $export->month, $export->state, $export->self_started])->all());
    /** Co má řemeslník o balíku v aplikaci, od nejstaršího: [druh, text, stav]. */
    $this->inApp = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('subject_type', 'company_export')->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $row) => [$row->type, json_decode($row->payload, true)['text'], $row->status])->all());
    $this->emails = fn (): array => array_map(fn (EmailMessage $email) => $email->to, app(FakeEmailSender::class)->sent());
    /** Dispečer zprávu odmítl definitivně (vrácená pošta). */
    $this->bounce = function (): void {
        [$message] = InvoiceMessages::sent($this->company);
        app(DeliveryReceipts::class)->record($this->company->id, new DeliveryReceipt('email', Addressee::reference($message->id, $message->attempt), OutboundStatus::Failed, 'ses', (string) Str::uuid7(), 'email_bounced'));
        app(EventConsumers::class)->run();
    };
});

afterEach(function () {
    File::deleteDirectory(config('files.root'));
    Outbound::resetClock();
});

it('dohody rozhodují, jestli se balík složí, odejde a jestli o něm řemeslník uslyší; v úsporném režimu stejně a bez modelu', function (bool $enabled, ?string $level, ?string $mode, array $inApp, array $emails, array $buzzed, bool $reduced) {
    ($this->activity)($enabled);
    ($this->agreements)($level, $mode);
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    if ($reduced) {
        CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    }

    $model = FakeModel::swap([]);

    ($this->tick)('2026-11-01 07:00');
    expect(($this->packs)())->toBe([]);
    ($this->tick)('2026-11-02 07:00');
    ($this->tick)('2026-11-02 08:00');
    ($this->tick)('2026-11-03 07:00');

    expect(array_column(($this->packs)(), 1))->toBe($enabled ? ['2026-10-01'] : [])
        ->and(array_map(fn (array $row) => [$row[0], $row[1]], array_values(array_filter(($this->inApp)(), fn (array $row) => $row[2] === 'pending'))))->toBe($inApp)
        ->and(($this->emails)())->toBe($emails)
        ->and($this->phone->buzzed())->toBe($buzzed)
        // Tvary jména účetní a rod řemeslníka si při založení zjistí jejich moduly, o balík nejde.
        ->and(array_diff(array_map(fn (Prompt $prompt): string => $prompt->purpose, $model->prompts()), [PersonNameAsk::PURPOSE, AccountGenderAsk::PURPOSE]))->toBe([]);
})->with([
    '1: vypnutá' => [false, null, null, [], [], []],
    '2: zeptej se, potichu' => [true, 'ask', 'quiet', [['approval', MONTHLY_CARD]], [], []],
    '3: zeptej se' => [true, 'ask', null, [['approval', MONTHLY_CARD]], [], [MONTHLY_CARD]],
    'bez dohody o poslání' => [true, null, null, [['approval', MONTHLY_CARD]], [], [MONTHLY_CARD]],
    '4: posílej sama a dej vědět' => [true, 'act', 'alert', [['notice', MONTHLY_SENT]], ['jana@ucto.cz'], [MONTHLY_SENT]],
    '5: posílej sama' => [true, 'act', null, [['notice', MONTHLY_SENT]], ['jana@ucto.cz'], [MONTHLY_SENT]],
    'posílej sama, potichu' => [true, 'act', 'quiet', [['notice', MONTHLY_SENT]], ['jana@ucto.cz'], []],
    '6: posílej sama a neotravuj' => [true, 'act', 'log', [], ['jana@ucto.cz'], []],
    '36: posílej sama, ale nechystej' => [false, 'act', null, [], [], []],
])->with(['běžný režim' => false, 'úsporný režim' => true]);

it('zákaz psát účetní: karta čeká na řemeslníka a po jeho souhlasu balík odejde', function () {
    ($this->activity)(true);
    ($this->agreements)('act', null);
    ($this->agree)('never_initiate', ['forbids' => true, 'topic' => 'accountant_pack']);
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);

    ($this->tick)('2026-11-02 07:00');
    expect(($this->inApp)())->toBe([['approval', MONTHLY_CARD, 'pending']])->and(($this->emails)())->toBe([]);

    $card = CompanyContext::run($this->company->id, fn () => DB::table('proposals')->value('id'));
    CreditNotes::approveCard($this->company, $card, null);
    ($this->settle)();

    // O balíku, který poslal on, už zprávu nedostane.
    expect(($this->emails)())->toBe(['jana@ucto.cz'])->and(count(($this->inApp)()))->toBe(1);
});

it('18, 19: dočasný výpadek e-mailu nikoho nebudí, definitivní nedoručení řemeslník uslyší i s „nedávej vědět“', function () {
    ($this->activity)(true);
    ($this->agreements)('act', 'log');
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    $fake = app(FakeEmailSender::class);
    app()->instance(EmailDriver::class, new class($fake) implements EmailDriver
    {
        public function __construct(private FakeEmailSender $fake) {}

        public function name(): string
        {
            return 'fake';
        }

        public function send(EmailMessage $message): DispatchResult
        {
            throw new RuntimeException('Poštovní server neodpověděl.');
        }

        public function delivers(): bool
        {
            return true;
        }

        public function senderAddress(string $companyId): string
        {
            return $this->fake->senderAddress($companyId);
        }
    });

    ($this->tick)('2026-11-02 07:00');
    [$message] = InvoiceMessages::sent($this->company);
    expect([$message->status, $this->phone->buzzed()])->toBe([OutboundStatus::Unknown, []]);

    ($this->bounce)();

    expect(array_values(array_filter(($this->inApp)(), fn (array $row) => $row[0] === 'notice')))->toBe([['notice', MONTHLY_UNSENT, 'pending']])
        ->and($this->phone->buzzed())->toBe([MONTHLY_UNSENT]);
});

it('26, 27: vypnutá činnost a „připrav balík za říjen“: jednou se složí a řemeslník se to dozví, dohoda zůstane', function (bool $reduced) {
    $off = ($this->activity)(false);
    ($this->agreements)(null, 'log');
    AccountantPacks::cost($this->company);
    if ($reduced) {
        CompanyActions::run($this->company, SwitchReducedMode::enter(HardCapReason::NAME));
    }
    Outbound::at('2026-11-02 09:00');
    AccountantPacks::pack($this->company, '2026-10-01');
    ($this->tick)('2026-11-02 10:00');
    $buzzed = $this->phone->buzzed();
    AccountantPacks::cost($this->company, '2026-11-10');
    ($this->tick)('2026-12-01 07:00');

    $text = 'Balík pro účetní za říjen 2026 je připravený. Když mi řekneš, pošlu ho účetní.';
    expect(array_column(($this->packs)(), 1))->toBe(['2026-10-01'])
        ->and(($this->inApp)())->toBe([['notice', $text, 'pending']])
        ->and([$buzzed, $this->phone->buzzed()])->toBe([[$text], [$text]])
        ->and(Rules::inEffect($this->company, 'activity')?->versionId)->toBe($off);
})->with(['běžný režim' => false, 'úsporný režim' => true]);

it('47, 48: balík se nepodařilo složit: potichu, když ho Bára skládala sama; na přání vždy s oznámením', function (string $mode, bool $requested) {
    ($this->activity)(true);
    ($this->agreements)(null, $mode);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-02 07:00');
    $this->artisan('exports:monthly-pack')->assertSuccessful();
    if ($requested) {
        // Řemeslník si o balík řekne, zatímco ho Bára už skládá.
        CompanyActions::run($this->company, new StartExport(AccountantPack::NAME, LocalDate::fromString('2026-10-01')), actor: Rules::tradesman($this->company));
    }
    [[$export]] = ($this->packs)();
    (new BuildExport($this->company->id, $export))->failed(null);

    expect(($this->inApp)())->toBe([['notice', MONTHLY_FAILED, 'pending']])
        ->and($this->phone->buzzed())->toBe($requested ? [MONTHLY_FAILED] : []);
})->with(['quiet', 'log'])->with(['sama od sebe' => false, 'na přání' => true]);

it('řemeslník si o balík řekl, dokud se skládal: dostane slíbenou zprávu, karta nepřijde', function () {
    ($this->activity)(true);
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-02 07:00');
    $this->artisan('exports:monthly-pack')->assertSuccessful();
    CompanyActions::run($this->company, new StartExport(AccountantPack::NAME, LocalDate::fromString('2026-10-01')), actor: Rules::tradesman($this->company));

    ($this->tick)('2026-11-02 08:00');

    expect(($this->inApp)())->toBe([['notice', 'Balík pro účetní za říjen 2026 je připravený. Když mi řekneš, pošlu ho účetní.', 'pending']]);
});

it('činnost vypnutá, zatímco se balík skládal: řemeslník nic nedostane a nic neodejde', function () {
    ($this->activity)(true);
    ($this->agreements)('act', null);
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-02 07:00');
    $this->artisan('exports:monthly-pack')->assertSuccessful();
    ($this->activity)(false);

    ($this->tick)('2026-11-02 07:05');

    expect(($this->inApp)())->toBe([])->and(($this->emails)())->toBe([]);
});

it('není komu balík poslat: jedna zpráva s otázkou, ať dohoda říká cokoli', function (Closure $people, string $question) {
    ($this->activity)(true);
    ($this->agreements)('act', null);
    AccountantPacks::cost($this->company);
    $people($this->company);

    ($this->tick)('2026-11-02 07:00');
    ($this->tick)('2026-11-02 08:00');

    $text = "Balík pro účetní za říjen 2026 je připravený. Když mi řekneš, pošlu ho účetní. {$question}";
    expect(($this->inApp)())->toBe([['notice', $text, 'pending']])
        ->and($this->phone->buzzed())->toBe([$text])
        ->and(($this->emails)())->toBe([]);
})->with([
    'účetní není' => [fn () => null, 'Účetní ale nemám zapsanou: napiš mi její jméno a e-mail.'],
    'účetní bez e-mailu' => [fn ($company) => AccountantPacks::accountant($company, null), 'Nemám ale e-mail účetní, na který jde psát: napiš mi ho.'],
    'účetní si nepřeje zprávy' => [fn ($company) => People::run($company, new SetContactRefusal(AccountantPacks::accountant($company), true)), 'Zapsaná účetní si ale nepřeje dostávat zprávy: napiš mi, komu ho mám poslat.'],
    'účetní jsou dvě' => [function ($company) {
        AccountantPacks::accountant($company);
        AccountantPacks::accountant($company, 'eva@ucto.cz', 'Eva Druhá', '+420602555444');
    }, 'Účetních ale máš zapsaných víc: napiš mi, které ho mám poslat.'],
]);

it('dohoda s jednou účetní platí před dohodou firmy: té jediné Bára pošle sama', function () {
    ($this->activity)(true);
    ($this->agreements)('ask', null);
    $accountant = AccountantPacks::accountant($this->company);
    Rules::written($this->company, 'autonomy', 'person', $accountant, ['level' => 'act', 'topic' => 'accountant_pack']);
    Rules::written($this->company, 'notify', 'person', $accountant, ['mode' => 'log', 'topic' => 'accountant_pack']);
    AccountantPacks::cost($this->company);

    ($this->tick)('2026-11-02 07:00');

    expect(($this->emails)())->toBe(['jana@ucto.cz'])->and($this->phone->buzzed())->toBe([]);
});

it('opakovaná úloha po pádu nabídku ani e-mail nezdvojí a jiná firma o balíku neví', function () {
    $other = Companies::create('Novák instalace');
    ($this->activity)(true);
    ($this->agreements)('act', null);
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    ($this->tick)('2026-11-02 07:00');
    [[$export]] = ($this->packs)();

    AccountantPacks::build($this->company, $export);
    ($this->settle)();

    expect(($this->emails)())->toBe(['jana@ucto.cz'])
        ->and(count(($this->inApp)()))->toBe(2)
        ->and(CompanyContext::run($other->id, fn () => DB::table('proposals')->count()))->toBe(0);
});

it('balík nahrazuje ten, který účetní už dostala: karta to řekne', function () {
    ($this->activity)(true);
    $accountant = AccountantPacks::accountant($this->company);
    AccountantPacks::send($this->company, $accountant, AccountantPacks::ready($this->company));
    Outbound::at('2026-10-25 10:00');
    AccountantPacks::cost($this->company, '2026-10-25');

    ($this->tick)('2026-11-02 07:00');

    expect(array_last(($this->inApp)())[1])->toBe(MONTHLY_CARD.' Podklady za tenhle měsíc už účetní jednou odešly, tyhle je nahrazují.');
});
