<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\ExportCompanyData\ExportCompanyDataTool;
use App\Domain\Assistant\Tools\MonthPack\MonthPack;
use App\Domain\Assistant\Tools\PrepareAccountantPack\PrepareAccountantPackTool;
use App\Domain\Assistant\Tools\SendAccountantPack\SendAccountantPackTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Exports\AnnounceExport;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\Messages\PackClaim;
use App\Domain\Proposals\Commands\SendAccountantPack\SendAccountantPackCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Rules;

/*
 * Export všech dat a balík pro účetní na požádání (#1624, UC-2 a UC-4 story #72) přes šev tahu řemeslníka s fake modelem.
 * Obsah archivů zkouší `CompanyExportTest` a `AccountantPackTest`, poslání účetní `SendAccountantPackToolTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „pošli mi všechna data“ | export se připravuje; hotový má v deníku jeden krok |
 * | export už běží | druhý nevznikne, „už ho chystám“ |
 * | hotový export | kdy vznikl, kde a do kdy ho stáhne; po vypršení nebo na přání znovu se připraví nový |
 * | „balík za září“ | balík září; export všech dat a jiný měsíc na sebe nečekají |
 * | hotový balík, ve kterém něco chybí | výsledek řekne u kterého záznamu a co |
 * | neposlaný balík, do 14 dní a potom | do té doby je připravený, potom se připraví nový |
 * | neposlaný balík, od jehož přípravy náklad přibyl | připraví se nový |
 * | balík z běžícího měsíce | výsledek to řekne; po konci měsíce se připraví nový |
 * | budoucí, prázdný a neplatný měsíc | nic nevznikne a výsledek řekne proč |
 * | obnovený tah, export mezitím doběhl | druhý nevznikne, výsledek řekne, že je hotový |
 * | nové sestavení nad čekající kartou poslání | karta starých podkladů se stáhne |
 * | nové sestavení nad čekající kartou, ale měsíc už nemá co balit | nový nevznikne, výsledek řekne proč i že staré podklady neodejdou |
 * | „připrav balík“ při vypnuté činnosti (#2538, scénář 26) | složí se jednou, dohoda zůstane |
 * | balík už účetní odešel | `SendAccountantPackToolTest` |
 * | režim zákazníka a Hlídač | nástroje nemají (`ToolCatalogTest`) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/export-tools-'.Str::uuid7()]);
    // Úlohu exportu pouští test sám ({@see AccountantPacks::build()}), jako worker fronty `exports`.
    Queue::fake([BuildExport::class]);
    TradesmanTurns::install();
    TimeTravel::to($this, '2026-11-03 10:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->calls = 0;
    // Řemeslník řekne větu, Bára zavolá nástroj; vrátí výsledek [text, chyba].
    $this->say = function (string $tool, array $input = []): array {
        $model = TradesmanTurns::ask($this->scene, 'Připrav mi to.', [
            Reply::withToolCall($tool, $input, id: 'call_export_'.++$this->calls),
            Reply::withText('Dobře.'),
        ]);
        Turns::drainEvents();
        [[$text, $error]] = ReplyTurns::results($model);

        return [explode("\n\n", $text)[0], $error];
    };
    $this->pack = fn (array $input = []): array => ($this->say)(PrepareAccountantPackTool::NAME, ['month' => '2026-10', ...$input]);
    $this->data = fn (array $input = []): array => ($this->say)(ExportCompanyDataTool::NAME, $input);
    $this->exports = fn (): array => CompanyContext::run($this->company->id, fn () => CompanyExport::query()->orderBy('created_at')->orderBy('id')->get()->all());
    $this->change = fn (string $statement, string $export) => CompanyActions::run($this->company, new RunStatement($statement, [$export]));
    Turns::drainEvents();
});

afterEach(function () {
    File::deleteDirectory(config('files.root'));
    Turns::repairInserts();
});

const PACK_READY = 'Podklady za říjen 2026 jsou připravené, vznikly v úterý 3. listopadu v 10:00. V aplikaci si je řemeslník zatím otevřít ani stáhnout nemůže, tak mu to neslibuj; můžeš mu nabídnout, že je pošleš účetní.';

it('„pošli mi všechna data“ spustí export jednou a hotový řekne, kde a do kdy ho stáhne', function () {
    $first = ($this->data)();
    $second = ($this->data)();

    expect([$first, $second])->toBe([[ExportCompanyDataTool::STARTED, false], [ExportCompanyDataTool::RUNNING, false]])
        ->and(($this->exports)())->toHaveCount(1)
        ->and(($this->exports)()[0]->kind)->toBe(ExportKinds::DEFAULT)
        ->and(($this->exports)()[0]->requested_by)->toBe($this->scene->workerId);

    AccountantPacks::build($this->company, ($this->exports)()[0]->id);

    expect(($this->data)())->toBe([sprintf(ExportCompanyDataTool::READY, 'v úterý 3. listopadu v 10:00', 've středu 4. listopadu v 10:00'), false])
        ->and(($this->exports)())->toHaveCount(1);
    // Krok v deníku zapíše hotový export, nástroj druhý nepřidá; zákazníkovi ani účetní nic neodešlo.
    CompanyContext::run($this->company->id, fn () => expect(DB::table('assistant_steps')->where('result->change', 'data_exported')->count())->toBe(1)
        ->and(RoomMessage::query()->where('direction', 'outbound')->count())->toBe(0));
});

it('u hotového exportu řekne, že se do něj něco nedostalo', function () {
    $export = AccountantPacks::ready($this->company, null, ExportKinds::DEFAULT);
    ($this->change)('update company_exports set missing = 1 where id = ?', $export);

    [$text] = ($this->data)();

    expect($text)->toEndWith(AnnounceExport::READY_INCOMPLETE);
});

it('nový export vznikne na výslovné přání, a když starý vypršel', function (string $now, array $input) {
    AccountantPacks::ready($this->company, null, ExportKinds::DEFAULT);
    TimeTravel::to($this, $now);

    expect(($this->data)($input))->toBe([ExportCompanyDataTool::STARTED, false])
        ->and(($this->exports)())->toHaveCount(2);
})->with([
    'přání' => ['2026-11-03 10:05', ['rebuild' => true]],
    'vypršel' => ['2026-11-04 10:01', []],
]);

it('balík za měsíc se připraví jednou; export všech dat ani jiný měsíc na něj nečekají', function () {
    AccountantPacks::cost($this->company);
    AccountantPacks::cost($this->company, '2026-09-10');

    expect(($this->pack)())->toBe([sprintf(PrepareAccountantPackTool::STARTED, 'říjen 2026'), false])
        ->and(($this->pack)())->toBe([sprintf(PrepareAccountantPackTool::RUNNING, 'říjen 2026'), false])
        ->and(($this->pack)(['month' => '2026-09']))->toBe([sprintf(PrepareAccountantPackTool::STARTED, 'září 2026'), false])
        ->and(($this->data)())->toBe([ExportCompanyDataTool::STARTED, false])
        ->and(array_map(fn (CompanyExport $export) => $export->month, ($this->exports)()))->toBe(['2026-10-01', '2026-09-01', null]);
});

it('hotový balík řekne, co v něm chybí, a nový nezačne', function () {
    $export = AccountantPacks::ready($this->company);
    $complete = ($this->pack)();
    ($this->change)("update company_export_items set missing = '[\"fotka\"]' where export_id = ?", $export);
    ($this->change)('update company_exports set missing = 1 where id = ?', $export);

    expect($complete)->toBe([PACK_READY, false])
        ->and(($this->pack)())->toBe([PACK_READY.' Co v podkladech není úplné: náklad '.SpokenAmount::of(20005, 'CZK').', Parkovné, 2. října: chybí fotka.', false])
        ->and(($this->exports)())->toHaveCount(1);
});

it('neposlaný balík, který vypršel, se připraví znovu', function () {
    AccountantPacks::ready($this->company);
    TimeTravel::to($this, '2026-11-17 09:59');
    expect(($this->pack)())->toBe([PACK_READY, false]);

    TimeTravel::to($this, '2026-11-17 10:00');

    expect(($this->pack)())->toBe([sprintf(PrepareAccountantPackTool::STARTED, 'říjen 2026'), false])
        ->and(($this->exports)())->toHaveCount(2);
});

it('neposlaný balík, od jehož přípravy přibyl náklad, se připraví znovu', function () {
    AccountantPacks::ready($this->company);
    TimeTravel::to($this, '2026-11-05 10:00');
    expect(($this->pack)())->toBe([PACK_READY, false]);

    AccountantPacks::cost($this->company);

    expect(($this->pack)())->toBe([sprintf(PrepareAccountantPackTool::STARTED, 'říjen 2026'), false])
        ->and(($this->exports)())->toHaveCount(2);
});

it('balík z běžícího měsíce to řekne a po konci měsíce se připraví nový', function () {
    TimeTravel::to($this, '2026-11-30 20:00');
    AccountantPacks::ready($this->company, '2026-11-01');

    expect(($this->pack)(['month' => '2026-11'])[0])->toEndWith(PackClaim::BEFORE_MONTH_END);

    // Do konce platnosti balíku ještě zbývá.
    TimeTravel::to($this, '2026-12-01 08:00');

    expect(($this->pack)(['month' => '2026-11']))->toBe([sprintf(PrepareAccountantPackTool::STARTED, 'listopad 2026'), false])
        ->and(($this->exports)())->toHaveCount(2);
});

it('měsíc, za který balík být nemůže, odmítne s důvodem a nic nezačne', function (string $month, string $reason) {
    AccountantPacks::cost($this->company);

    expect(($this->pack)(['month' => $month]))->toBe([PrepareAccountantPackTool::NOT_PREPARED.$reason, true])
        ->and(($this->exports)())->toBe([]);
})->with([
    'příští měsíc' => ['2026-12', 'Balík pro účetní za prosinec 2026 připravit nejde, ten měsíc ještě nezačal.'],
    'měsíc bez dokladů i nákladů' => ['2026-09', 'Za září 2026 nejsou žádné vystavené doklady ani náklady, balík pro účetní by byl prázdný.'],
    'měsíc, který není' => ['2026-13', MonthPack::INVALID_MONTH],
]);

it('obnovený tah, jehož export mezitím doběhl, druhý nespustí a řekne, že je hotový', function (string $tool, array $input, string $ready) {
    AccountantPacks::cost($this->company);
    $turn = new AssistantTurn((string) Str::uuid7(), $this->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->company->id, $this->scene->workerId));
    $call = fn () => app($tool)->run(new ToolCall('call_export', $tool::NAME, json_encode($input, JSON_THROW_ON_ERROR)), $run);

    $first = $call();
    AccountantPacks::build($this->company, ($this->exports)()[0]->id);
    $resumed = $call();

    expect($first->text)->not->toBe($ready)
        ->and($resumed->text)->toBe($ready)
        ->and(($this->exports)())->toHaveCount(1);
})->with([
    'všechna data' => [ExportCompanyDataTool::class, ['rebuild' => true], sprintf(ExportCompanyDataTool::READY, 'v úterý 3. listopadu v 10:00', 've středu 4. listopadu v 10:00')],
    'balík' => [PrepareAccountantPackTool::class, ['month' => '2026-10', 'rebuild' => true], PACK_READY],
]);

it('nové sestavení stáhne čekající kartu, která by poslala staré podklady', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    ($this->say)(SendAccountantPackTool::NAME, ['month' => '2026-10']);

    // Dotaz na hotový balík kartu nechá být.
    ($this->pack)();
    $cards = fn (): array => CompanyContext::run($this->company->id, fn () => Proposal::query()->where('payload->command->type', SendAccountantPackCommand::NAME)->get()
        ->map(fn (Proposal $card) => $card->status)->all());
    expect($cards())->toBe([ProposalStatus::Pending]);

    expect(($this->pack)(['rebuild' => true]))->toBe([sprintf(PrepareAccountantPackTool::STARTED, 'říjen 2026').' '.PrepareAccountantPackTool::REPLACED, false])
        ->and($cards())->toBe([ProposalStatus::Withdrawn])
        ->and(($this->exports)())->toHaveCount(2);
});

it('když měsíc mezitím nemá co balit, řekne to i s tím, že čekající staré podklady neodejdou', function () {
    AccountantPacks::accountant($this->company);
    $export = AccountantPacks::ready($this->company);
    ($this->say)(SendAccountantPackTool::NAME, ['month' => '2026-10']);
    ($this->change)('update costs set cancelled_at = now() where company_id = (select company_id from company_exports where id = ?)', $export);

    expect(($this->pack)(['rebuild' => true]))->toBe([PrepareAccountantPackTool::NOT_PREPARED.'Za říjen 2026 nejsou žádné vystavené doklady ani náklady, balík pro účetní by byl prázdný. '.PrepareAccountantPackTool::WITHDRAWN, true])
        ->and(($this->exports)())->toHaveCount(1);
});

it('scénář 26: balíky jsou vypnuté a řemeslník si o jeden řekne: v rozhovoru se složí, přijde zpráva a dohoda zůstane', function () {
    $off = Rules::activity($this->company, false);
    AccountantPacks::cost($this->company);

    expect(($this->pack)())->toBe([sprintf(PrepareAccountantPackTool::STARTED, 'říjen 2026'), false]);
    AccountantPacks::build($this->company, ($this->exports)()[0]->id);

    $cards = CompanyContext::run($this->company->id, fn () => DB::table('proposals')->get()->map(fn (object $row) => [$row->type, $row->inform])->all());
    expect($cards)->toBe([['notice', 'alert']])
        ->and(array_map(fn (CompanyExport $export) => [$export->month, $export->self_started], ($this->exports)()))->toBe([['2026-10-01', false]])
        ->and(Rules::inEffect($this->company, 'activity')?->versionId)->toBe($off);
});
