<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\Events\EventConsumers;
use App\Domain\Exports\Actions\FinishExport;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Domain\Exports\Messages\PackLink;
use App\Domain\Exports\MonthlyPack\MonthlyPackDelivery;
use App\Domain\Exports\MonthlyPack\MonthlyPackOffer;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\RemovePersonRole;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Names\PersonNameAsk;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Push\SendPush;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Receipts\DeliveryReceipt;
use App\Domain\Rooms\Outbound\Receipts\DeliveryReceipts;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\AccountGenderAsk;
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
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Push\TradesmanPhone;
use Tests\Support\Rules;
use Tests\Support\Scheduling\ActivityRuns;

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
 * | 47, 48 | potichu nebo „nedávej vědět“, balík se nepodařilo složit, sama od sebe i na přání | zpráva a telefon |
 * | 48a | „zeptej se“ a potichu nebo „nedávej vědět“, v balíku něco chybí | karta a telefon |
 */

uses(CleanDatabase::class);

const MONTHLY_CARD = 'Poslat balík pro účetní za říjen 2026 na jana@ucto.cz (Jana Účetní)? Odkaz v e-mailu bude platit 14 dní.';

const MONTHLY_SENT = 'Balík pro účetní za říjen 2026 odešel e-mailem.';

const MONTHLY_UNSENT = 'Balík za říjen 2026 se účetní nepodařilo doručit. Když budeš chtít, pošlu ho znovu.';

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
        ActivityRuns::minute();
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
    $this->inApp = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('subject_type', 'company_export')->where('inform', '<>', 'log')->orderBy('created_at')->orderBy('id')->get()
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

it('vyžádaný StartExport při vypnuté činnosti: balík se složí a řemeslník se to dozví, úloha další měsíc nic nesloží, dohoda zůstane', function (bool $reduced) {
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

    $text = 'Balík za říjen 2026 je připravený. Účetní zatím nemám zapsanou. Napiš mi její jméno a e-mail.';
    expect(array_column(($this->packs)(), 1))->toBe(['2026-10-01'])
        ->and(($this->inApp)())->toBe([['notice', $text, 'pending']])
        ->and([$buzzed, $this->phone->buzzed()])->toBe([[$text], [$text]])
        ->and(Rules::inEffect($this->company, 'activity')?->versionId)->toBe($off);
})->with(['běžný režim' => false, 'úsporný režim' => true]);

it('47, 48: balík se nepodařilo složit: řemeslník to uslyší i přes ticho, ať ho Bára skládala sama, nebo na přání', function (string $mode, bool $requested) {
    ($this->activity)(true);
    ($this->agreements)(null, $mode);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-02 07:00');
    ActivityRuns::minute();
    if ($requested) {
        // Řemeslník si o balík řekne, zatímco ho Bára už skládá.
        CompanyActions::run($this->company, new StartExport(AccountantPack::NAME, LocalDate::fromString('2026-10-01')), actor: Rules::tradesman($this->company));
    }
    [[$export]] = ($this->packs)();
    (new BuildExport($this->company->id, $export))->failed(null);
    AccountantPacks::build($this->company, $export);

    expect(($this->inApp)())->toBe([['notice', MONTHLY_FAILED, 'pending']])
        ->and($this->phone->buzzed())->toBe([MONTHLY_FAILED]);
})->with(['quiet', 'log'])->with(['sama od sebe' => false, 'na přání' => true]);

it('48a: v balíku, na který se Bára ptá, něco chybí: karta přijde i přes ticho na telefon', function (string $mode) {
    ($this->activity)(true);
    ($this->agreements)('ask', $mode);
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-02 07:00');
    ActivityRuns::minute();
    [[$export]] = ($this->packs)();
    CompanyActions::run($this->company, new FinishExport($export, now()->addDay()->toImmutable(), missing: 1));
    AccountantPacks::build($this->company, $export);

    expect(array_column(($this->inApp)(), 0))->toBe(['approval'])
        ->and($this->phone->buzzed())->toBe([MONTHLY_CARD.' Něco v balíku chybí, seznam je v něm přiložený.']);
})->with(['quiet', 'log']);

it('řemeslník si o balík řekl, dokud se skládal: karta přijde vždy na telefon a balík neodejde, i když ho Bára smí poslat sama', function () {
    ($this->activity)(true);
    ($this->agreements)('act', 'log');
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-02 07:00');
    ActivityRuns::minute();
    CompanyActions::run($this->company, new StartExport(AccountantPack::NAME, LocalDate::fromString('2026-10-01')), actor: Rules::tradesman($this->company));

    ($this->tick)('2026-11-02 08:00');

    expect(($this->inApp)())->toBe([['approval', MONTHLY_CARD, 'pending']])
        ->and($this->phone->buzzed())->toBe([MONTHLY_CARD])
        ->and(($this->emails)())->toBe([]);
});

it('činnost vypnutá, zatímco se balík skládal, a balík se nepovedl: řemeslník nic neuslyší, o balíku na přání ano', function (bool $requested) {
    ($this->activity)(true);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-02 07:00');
    ActivityRuns::minute();
    $requested && CompanyActions::run($this->company, new StartExport(AccountantPack::NAME, LocalDate::fromString('2026-10-01')), actor: Rules::tradesman($this->company));
    $this->travel(1)->minutes();
    ($this->activity)(false);

    (new BuildExport($this->company->id, ($this->packs)()[0][0]))->failed(null);
    AccountantPacks::build($this->company, ($this->packs)()[0][0]);

    expect(array_column(($this->inApp)(), 1))->toBe($requested ? [MONTHLY_FAILED] : [])
        ->and($this->phone->buzzed())->toBe($requested ? [MONTHLY_FAILED] : []);
})->with(['sama od sebe' => false, 'na přání' => true]);

it('výmaz účetní zastaví e-mail s balíkem: Bára to jako nedoručení nehlásí', function () {
    ($this->activity)(true);
    ($this->agreements)('act', null);
    $jana = AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-02 07:00');
    ActivityRuns::minute();
    AccountantPacks::build($this->company, ($this->packs)()[0][0]);
    while (app(EventConsumers::class)->run() > 0);
    expect(CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('link_kind', PackLink::NAME)->sole()->status))->toBe(OutboundStatus::Queued);

    expect(People::run($this->company, new ErasePerson($jana))->ok())->toBeTrue();
    ($this->settle)();

    // Zpráva v místnosti účetní zmizí s místností, takže se o ní nemá co hlásit.
    expect(CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('link_kind', PackLink::NAME)->count()))->toBe(0)
        ->and(($this->emails)())->toBe([])
        ->and(array_filter(array_column(($this->inApp)(), 1), fn (?string $text) => str_contains((string) $text, 'nepodařilo doručit')))->toBe([])
        ->and($this->phone->buzzed())->toBe([]);
});

it('činnost vypnutá, zatímco se balík skládal: řemeslník nic nedostane a nic neodejde', function () {
    ($this->activity)(true);
    ($this->agreements)('act', null);
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-02 07:00');
    ActivityRuns::minute();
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

    $text = "Balík za říjen 2026 je připravený. {$question}";
    expect(($this->inApp)())->toBe([['notice', $text, 'pending']])
        ->and($this->phone->buzzed())->toBe([$text])
        ->and(($this->emails)())->toBe([]);
})->with([
    'účetní není' => [fn () => null, 'Účetní zatím nemám zapsanou. Napiš mi její jméno a e-mail.'],
    'účetní bez e-mailu' => [fn ($company) => AccountantPacks::accountant($company, null), 'Chybí mi e-mail na účetní. Napiš mi ho, prosím.'],
    'účetní si nepřeje zprávy' => [fn ($company) => People::run($company, new SetContactRefusal(AccountantPacks::accountant($company), true)), 'Účetní si nepřeje dostávat zprávy. Komu mám balík poslat?'],
    'účetní jsou dvě' => [function ($company) {
        AccountantPacks::accountant($company);
        AccountantPacks::accountant($company, 'eva@ucto.cz', 'Eva Druhá', '+420602555444');
    }, 'Máš zapsaných víc účetních: Jana Účetní, Eva Druhá. Které mám balík poslat?'],
]);

it('řemeslníkovi, kterému Bára vyká, vyká i u balíku', function () {
    DB::connection(Connections::OWNER)->table('memberships')->update(['address_form' => 'formal']);
    ($this->activity)(true);
    AccountantPacks::cost($this->company);

    ($this->tick)('2026-11-02 07:00');

    expect(array_column(($this->inApp)(), 1))->toBe(['Balík za říjen 2026 je připravený. Účetní zatím nemám zapsanou. Napište mi její jméno a e-mail.']);
});

it('výmaz účetní smaže i její jméno z otázky, které balík poslat', function () {
    ($this->activity)(true);
    $jana = AccountantPacks::accountant($this->company);
    AccountantPacks::accountant($this->company, 'eva@ucto.cz', 'Eva Druhá', '+420602555444');
    AccountantPacks::cost($this->company);
    ($this->tick)('2026-11-02 07:00');
    expect(($this->inApp)()[0][1])->toContain('Jana Účetní');

    expect(People::run($this->company, new ErasePerson($jana))->ok())->toBeTrue();

    $stored = CompanyContext::run($this->company->id, fn () => json_encode([DB::table('proposals')->get(), DB::table('action_invocations')->get()], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    expect(str_contains($stored, 'Jana Účetní'))->toBeFalse();
});

it('není komu balík poslat: otázka přijde i na telefon, i když řemeslník o balících vědět nechce', function (string $mode) {
    ($this->activity)(true);
    ($this->agreements)('act', $mode);
    AccountantPacks::cost($this->company);

    ($this->tick)('2026-11-02 07:00');

    $text = array_column(($this->inApp)(), 1);
    expect($text)->toHaveCount(1)
        ->and($this->phone->buzzed())->toBe($text);
})->with(['quiet', 'log']);

it('v odeslaném balíku něco chybí: řemeslník to uslyší i s „nedávej vědět“ a dozví se totéž, co by řekla karta', function () {
    ($this->activity)(true);
    ($this->agreements)('act', 'log');
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    AccountantPacks::cost($this->company, '2026-09-05');
    Outbound::at('2026-11-02 07:00');
    ActivityRuns::minute();
    AccountantPacks::build($this->company, ($this->packs)()[0][0]);
    app(EventConsumers::class)->run();
    DB::connection(Connections::OWNER)->table('company_exports')->update(['missing' => 1]);
    Outbound::dispatch('2026-11-02 07:05');
    app(EventConsumers::class)->run();

    $told = MONTHLY_SENT.' Něco v balíku chybí, seznam je v něm přiložený. Podklady za září 2026 jsem účetní ještě neposlala. Když mi řekneš, nachystám je k odeslání.';
    expect(array_values(array_filter(array_column(($this->inApp)(), 1), fn (string $text) => str_starts_with($text, 'Balík'))))->toBe([$told])
        ->and($this->phone->buzzed())->toBe([$told]);
});

it('staženou zprávu účetní řemeslník uslyší a každou další, která nedošla, taky', function () {
    ($this->activity)(true);
    ($this->agreements)('act', 'log');
    $jana = AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-02 07:00');
    ActivityRuns::minute();
    AccountantPacks::build($this->company, ($this->packs)()[0][0]);
    app(EventConsumers::class)->run();
    People::run($this->company, new SetContactRefusal($jana, true));
    Outbound::dispatch('2026-11-02 07:05');
    app(EventConsumers::class)->run();
    $withdrawn = $this->phone->buzzed();

    // Přání zrušila a řemeslník balík poslal znovu; i ten se vrátil.
    People::run($this->company, new SetContactRefusal($jana, false));
    Outbound::at('2026-11-02 08:00');
    AccountantPacks::send($this->company, $jana, ($this->packs)()[0][0]);
    ($this->settle)();
    $messages = CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('link_kind', PackLink::NAME)->orderBy('id')->get()->all());
    $last = array_last($messages);
    app(DeliveryReceipts::class)->record($this->company->id, new DeliveryReceipt('email', Addressee::reference($last->id, $last->attempt), OutboundStatus::Failed, 'ses', (string) Str::uuid7(), 'email_bounced'));
    app(EventConsumers::class)->run();

    expect(array_map(fn (RoomMessage $message) => $message->status, $messages))->toBe([OutboundStatus::Withdrawn, OutboundStatus::Sent])
        ->and($withdrawn)->toBe([MONTHLY_UNSENT])
        ->and(array_values(array_filter(array_column(($this->inApp)(), 1), fn (string $text) => $text === MONTHLY_UNSENT)))->toHaveCount(2)
        ->and(CompanyContext::run($this->company->id, fn () => MonthlyPackDelivery::told($messages)))->toBe(array_fill_keys(array_column($messages, 'id'), true));
});

it('řemeslník si řekl jen o přípravu: „posílej sama“ balík neodešle, přijde karta', function (string $mode) {
    ($this->activity)(true);
    ($this->agreements)('act', $mode);
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-01 10:00');

    AccountantPacks::pack($this->company, '2026-10-01');
    ($this->settle)();
    ($this->tick)('2026-11-02 07:00');

    expect(($this->inApp)())->toBe([['approval', MONTHLY_CARD, 'pending']])
        ->and($this->phone->buzzed())->toBe([MONTHLY_CARD])
        ->and(($this->emails)())->toBe([])
        ->and(($this->packs)())->toHaveCount(1);
})->with(['alert', 'log']);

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

it('o odeslaném balíku rozhoduje dohoda o účetní, které šel, i když firma mezitím účetní změnila', function (Closure $change) {
    ($this->activity)(true);
    ($this->agreements)('act', null);
    $jana = AccountantPacks::accountant($this->company);
    Rules::written($this->company, 'notify', 'person', $jana, ['mode' => 'log', 'topic' => 'accountant_pack']);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-02 07:00');
    ActivityRuns::minute();
    AccountantPacks::build($this->company, ($this->packs)()[0][0]);
    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-02 07:05');

    // E-mail Janě odešel, událost o tom ještě nikdo nezpracoval.
    $change($this->company, $jana);
    app(EventConsumers::class)->run();

    expect(($this->emails)())->toBe(['jana@ucto.cz'])
        ->and(array_column(($this->inApp)(), 0))->toBe(['approval'])
        ->and($this->phone->buzzed())->toBe([]);
})->with([
    'přibyla druhá' => [fn (Company $company) => AccountantPacks::accountant($company, 'eva@ucto.cz', 'Eva Druhá', '+420602555444')],
    'změnila se' => [function (Company $company, string $jana) {
        People::run($company, new RemovePersonRole($jana, PersonRole::Accountant));
        AccountantPacks::accountant($company, 'eva@ucto.cz', 'Eva Druhá', '+420602555444');
    }],
]);

it('dohoda o účetní, které se balík nabízí, ztiší i kartu', function () {
    ($this->activity)(true);
    $jana = AccountantPacks::accountant($this->company);
    Rules::written($this->company, 'notify', 'person', $jana, ['mode' => 'quiet', 'topic' => 'accountant_pack']);
    AccountantPacks::cost($this->company);

    ($this->tick)('2026-11-02 07:00');

    expect(array_column(($this->inApp)(), 0))->toBe(['approval'])
        ->and($this->phone->buzzed())->toBe([]);
});

it('odeslaný balík řemeslník neuslyší, když odešel jinou zprávou, nebo je účetní mezitím vymazaná', function () {
    ($this->activity)(true);
    ($this->agreements)('act', null);
    $jana = AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);
    Outbound::at('2026-11-02 07:00');
    ActivityRuns::minute();
    AccountantPacks::build($this->company, ($this->packs)()[0][0]);
    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-02 07:05');
    $other = CompanyContext::run($this->company->id, fn () => app(MonthlyPackOffer::class)->aboutSent(CompanyExport::query()->sole(), 'jina-zprava'));

    expect(CompanyActions::run($this->company, new ErasePerson($jana), actor: Rules::tradesman($this->company))->ok())->toBeTrue();
    app(EventConsumers::class)->run();

    expect($other)->toBeNull()
        ->and(($this->emails)())->toBe(['jana@ucto.cz'])
        ->and(array_column(($this->inApp)(), 0))->toBe(['approval'])
        ->and($this->phone->buzzed())->toBe([]);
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
