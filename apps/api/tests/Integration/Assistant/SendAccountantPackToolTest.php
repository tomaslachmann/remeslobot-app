<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\MonthPack\MonthPack;
use App\Domain\Assistant\Tools\PrepareAccountantPack\PrepareAccountantPackTool;
use App\Domain\Assistant\Tools\RecordPerson\RecordPersonTool;
use App\Domain\Assistant\Tools\SendAccountantPack\SendAccountantPackTool;
use App\Domain\Company\Company;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Messages\PackClaim;
use App\Domain\Exports\Messages\PackSentTemplate;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\SendAccountantPack\SendAccountantPackCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Approval\PendingApprovals;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * „Pošli účetní říjen“ (#1626, UC-3 story #72) přes šev tahu řemeslníka s fake modelem: kartu, nebo rovnou odeslání podle
 * dohody o podkladech pro účetní. Samotné odeslání a odkaz zkouší `AccountantPackEmailTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | bez dohody (nová firma) | karta s adresou a měsícem čeká, nic neodejde; po souhlasu jeden e-mail |
 * | „podklady účetní posílej sama“ | e-mail odejde hned, výsledek dostane tentýž tah |
 * | dohoda jen o zprávách; „na tohle se ptej“; u téhle účetní „ptej se“ nebo „nikdy nepiš“; „mluvím jen já“ | karta čeká |
 * | balík ještě není | začne se připravovat, druhá prosba nezačne další; hotový jde poslat dalším voláním |
 * | už odešel | druhý neodejde, Bára ví proč; s `rebuild` se sestaví nový |
 * | „udělej mi balík“, který už odešel nebo odchází | `prepare_accountant_pack` řekne kdy a z kdy je, nový jen s `rebuild`; vrácený e-mail se nepočítá |
 * | podklady se od přípravy změnily | neposlaný balík: karta se stáhne a sestaví se nový; odeslaný po konci měsíce: „už odešly“ jako beze změny |
 * | `rebuild` nad čekající kartou | karta starého balíku se stáhne |
 * | v balíku něco chybí | výsledek řekne u kterého záznamu a co, na kartě i s dohodou |
 * | běžící měsíc | karta, výsledek i e-mail řeknou, že balík vznikl před koncem měsíce |
 * | takový balík po konci měsíce, neposlaný | sestaví se nový |
 * | takový balík už odešel | něco přibylo: sestaví se nový a výsledek řekne, že nahrazuje odeslané; nic nepřibylo: „už odešly“ |
 * | starší měsíc účetní neodešel | karta nebo výsledek ho připomene; na pokyn se pošle, prošlý se napřed připraví znovu |
 * | „nikdy sama nepiš“ až po odeslání podle dohody | e-mail ve frontě neodejde |
 * | účetní není, je jich víc, nemá e-mail, nepřeje si zprávy; měsíc bez dokladů, budoucí, neplatný | karta nevznikne, Bára ví, na co se zeptat |
 * | režim zákazníka | nástroj nemá (`ToolCatalogTest`) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/pack-tool-'.Str::uuid7()]);
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    InvoiceMessages::realOutbound();
    // Hodiny tahů i odesílání: ID z výsledku si Bára pamatuje, jen když je dřívější tah i v databázi dřív.
    $this->day = '2026-11-03';
    $this->at = function (int $minute): void {
        TimeTravel::to($this, sprintf('%s 10:%02d', $this->day, $minute));
        Outbound::at(sprintf('%s 10:%02d', $this->day, $minute));
    };
    ($this->at)(0);
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    // Řemeslník řekne větu, Bára zavolá nástroj; vrátí výsledek [text, chyba]. Další věta je o minutu později.
    $this->minute = 0;
    $this->say = function (array $input = [], string $tool = SendAccountantPackTool::NAME): array {
        $model = TradesmanTurns::ask($this->scene, 'Pošli účetní podklady za říjen.', [
            Reply::withToolCall($tool, ['month' => '2026-10', ...$input], id: 'call_pack_'.$this->minute),
            Reply::withText('Hotovo.'),
        ]);
        Turns::drainEvents();
        ($this->at)(++$this->minute);
        [[$text, $error]] = ReplyTurns::results($model);

        return [explode("\n\n", $text)[0], $error];
    };
    $this->prepare = fn (array $input = []): array => ($this->say)($input, PrepareAccountantPackTool::NAME);
    $this->cards = fn (): array => CompanyContext::run($this->company->id, fn () => Proposal::query()->where('payload->command->type', SendAccountantPackCommand::NAME)->orderBy('created_at')->get()->all());
    $this->statuses = fn (): array => array_map(fn (Proposal $card) => $card->status, ($this->cards)());
    $this->agree = fn (string $level, string $area = 'accountant_pack', string $scope = 'company', ?string $id = null) => expect(
        Rules::agree($this->company, 'autonomy', $scope, $id, Rules::COMPOSED, ['level' => $level, 'area' => $area])->ok()
    )->toBeTrue();
    $this->exports = fn (): array => CompanyContext::run($this->company->id, fn () => CompanyExport::query()->orderBy('created_at')->orderBy('id')->get()->all());
    $this->emails = function (): array {
        ($this->at)(++$this->minute);
        Outbound::dispatch();

        return array_map(fn ($email) => $email->to, app(FakeEmailSender::class)->sent());
    };
    Turns::drainEvents();
});

afterEach(function () {
    File::deleteDirectory(config('files.root'));
    Turns::repairInserts();
    Outbound::resetClock();
});

const PACK_CARD = 'Poslat balík pro účetní za říjen 2026 na jana@ucto.cz (Jana Účetní)? Odkaz v e-mailu bude platit 14 dní.';

it('bez dohody se Bára zeptá: karta čeká, nic neodejde a po souhlasu odejde jeden e-mail', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);

    [$text, $error] = ($this->say)();

    expect($error)->toBeFalse()
        ->and($text)->toContain('Řemeslníka se ptáš: „'.PACK_CARD.'“')
        ->and(($this->statuses)())->toBe([ProposalStatus::Pending])
        ->and(($this->emails)())->toBe([]);

    expect(Proposals::answer($this->company, $this->scene->workerId, ($this->cards)()[0]->id, ['decision' => 'approve'])->ok())->toBeTrue();
    Turns::drainEvents();

    expect(($this->emails)())->toBe(['jana@ucto.cz']);
});

it('nad balíkem už čeká nabídka, kterou Bára založila sama (#2538): druhá karta vedle ní nevznikne', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    expect(($this->statuses)())->toBe([ProposalStatus::Pending]);

    [$text, $error] = ($this->say)();

    expect($error)->toBeFalse($text)
        ->and(array_map(fn (Proposal $card) => [$card->subject_type, $card->status], array_values(array_filter(($this->cards)(), fn (Proposal $card) => $card->status === ProposalStatus::Pending))))
        ->toBe([['company_export', ProposalStatus::Pending]]);
});

it('na otázku, komu balík poslat, řemeslník odpoví větou: Bára balík nabídne, s „posílej sama“ rovnou pošle', function (Closure $people, string $answer, ?array $record, ?string $chosen, bool $alone) {
    AccountantPacks::cost($this->company);
    $person = $people($this->company);
    AccountantPacks::ready($this->company);
    $alone && ($this->agree)('act');
    $id = fn (Prompt $prompt): string => $chosen === null ? $person : CompanyContext::run($this->company->id, fn () => (string) Person::query()->where('display_name', $chosen)->sole()->id);
    $send = fn (Prompt $prompt): Reply => Reply::withToolCall(SendAccountantPackTool::NAME, ['month' => '2026-10', ...($chosen === null ? [] : ['person_id' => $id($prompt)])], id: 'call_send');

    $model = TradesmanTurns::ask($this->scene, $answer, [
        ...($record === null ? [] : [fn (Prompt $prompt): Reply => Reply::withToolCall(RecordPersonTool::NAME, ['operation' => 'record', ...$record, ...(isset($record['name']) ? [] : ['person_id' => $person])], id: 'call_record')]),
        $send,
        Reply::withText('Hotovo.'),
    ]);
    Turns::drainEvents();

    $cards = array_values(array_filter(($this->cards)(), fn (Proposal $card) => $card->type === ApprovalType::NAME));
    expect(array_column(ReplyTurns::results($model), 1))->each->toBeFalse()
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->status)->toBe($alone ? ProposalStatus::Answered : ProposalStatus::Pending)
        ->and(($this->emails)())->toBe($alone ? ['nova@ucto.cz'] : []);
})->with([
    'účetní není' => [fn () => '', 'Je to Eva Nová, nova@ucto.cz.', ['name' => 'Eva Nová', 'role' => 'accountant', 'email' => 'nova@ucto.cz'], null],
    'chybí e-mail' => [fn (Company $company) => AccountantPacks::accountant($company, null), 'nova@ucto.cz', ['email' => 'nova@ucto.cz'], null],
    'účetní si nepřeje zprávy' => [function (Company $company) {
        $jana = AccountantPacks::accountant($company);
        People::run($company, new SetContactRefusal($jana, true));

        return $jana;
    }, 'Pošli ho Evě Nové, nova@ucto.cz.', ['name' => 'Eva Nová', 'role' => 'accountant', 'email' => 'nova@ucto.cz'], 'Eva Nová'],
    'účetních je víc' => [function (Company $company) {
        AccountantPacks::accountant($company);

        return AccountantPacks::accountant($company, 'nova@ucto.cz', 'Eva Nová', '+420602555444');
    }, 'Té Nové.', null, 'Eva Nová'],
])->with(['bez dohody' => [false], 's dohodou' => [true]]);

it('kartu téhož balíku v soukromém rozhovoru jiného člena nástroj nevidí', function () {
    $accountant = AccountantPacks::accountant($this->company);
    $export = AccountantPacks::ready($this->company);
    $offered = ($this->cards)()[0]->id;
    $private = Proposals::raise($this->company, ApprovalType::NAME, [
        'command' => ['type' => SendAccountantPackCommand::NAME, 'input' => ['export_id' => $export, 'person_id' => $accountant, 'email' => 'jana@ucto.cz']],
    ], Proposals::tradesman($this->company), subjectType: 'conversation');

    $seen = CompanyContext::run($this->company->id, fn () => PendingApprovals::ofCommand(new SubjectRef('conversation', $this->scene->workerId), SendAccountantPackCommand::NAME, ['export_id' => [$export]], shared: true)->modelKeys());

    expect($private->ok())->toBeTrue((string) $private->reason)
        ->and($seen)->toBe([$offered]);
});

it('s dohodou „podklady účetní posílej sama“ odejde e-mail hned a kartu vyřídí dohoda', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    ($this->agree)('act');

    [$text, $error] = ($this->say)();

    expect([$text, $error])->toBe([CardByAgreement::REPORTED, false])
        ->and(($this->statuses)())->toBe([ProposalStatus::Answered])
        ->and(($this->cards)()[0]->answer)->toMatchArray(['decision' => 'approve', 'by_agreement' => true])
        ->and(($this->emails)())->toBe(['jana@ucto.cz']);

    // Ví to z rozhovoru, oznámení „odešel“ už nedostane.
    Turns::drainEvents();
    expect(($this->cards)())->toHaveCount(1)
        ->and(CompanyContext::run($this->company->id, fn () => Proposal::query()->where('type', 'notice')->count()))->toBe(0);
});

// Doba zpráv je o psaní zákazníkům; účetní zákazník není (review #2573 S2).
it('s dohodou odejde e-mail účetní hned i mimo dobu zpráv zákazníkům, i když ji řemeslník vypnul', function (string $at, ?array $week) {
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    ($this->agree)('act');
    if ($week !== null) {
        expect(Outbound::window($this->company, $week)->ok())->toBeTrue();
    }
    TimeTravel::to($this, $at);
    Outbound::at($at);
    TradesmanTurns::ask($this->scene, 'Pošli účetní podklady za říjen.', [Reply::withToolCall(SendAccountantPackTool::NAME, ['month' => '2026-10'], id: 'call_pack'), Reply::withText('Hotovo.')]);
    Turns::drainEvents();
    $held = CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('template', PackSentTemplate::NAME)->sole()->held_until);
    Outbound::dispatch(Outbound::at($at)->addMinutes(2)->format('Y-m-d H:i'));

    expect(($this->statuses)())->toBe([ProposalStatus::Answered])
        ->and($held)->toBeNull()
        ->and(array_map(fn ($email) => $email->to, app(FakeEmailSender::class)->sent()))->toBe(['jana@ucto.cz']);
})->with([
    'sobota 10:00' => ['2026-11-07 10:00', null],
    'úterý 20:00' => ['2026-11-03 20:00', null],
    'úterý 23:00' => ['2026-11-03 23:00', null],
    'vypnutá doba zpráv' => ['2026-11-03 15:00', []],
]);

it('co dohoda nepovolí, na to se Bára zeptá', function (Closure $agreements) {
    $accountant = AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    $agreements($this, $accountant);

    ($this->say)();

    expect(($this->statuses)())->toBe([ProposalStatus::Pending])
        ->and(($this->emails)())->toBe([]);
})->with([
    'dohoda jen o zprávách zákazníkům' => [fn ($test) => ($test->agree)('act', 'messages')],
    '„na podklady se mě vždycky zeptej“' => [fn ($test) => ($test->agree)('ask')],
    'firma sama, u téhle účetní „zeptej se“' => [function ($test, string $accountant) {
        ($test->agree)('act');
        ($test->agree)('ask', scope: 'person', id: $accountant);
    }],
    'firma sama, téhle účetní „nikdy sama nepiš“' => [function ($test, string $accountant) {
        ($test->agree)('act');
        expect(Rules::agree($test->company, 'never_initiate', 'person', $accountant, Rules::COMPOSED, ['forbids' => true])->ok())->toBeTrue();
    }],
    'firma sama, s účetní „mluvím jen já“' => [function ($test, string $accountant) {
        ($test->agree)('act');
        Outbound::silent($test->company, $accountant);
    }],
]);

it('balík, který ještě není, se začne připravovat jednou a hotový jde poslat', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::cost($this->company);

    $first = ($this->say)();
    $second = ($this->say)();

    expect([$first, $second])->toBe(array_fill(0, 2, [sprintf(SendAccountantPackTool::PREPARING, 'říjen 2026'), false]))
        ->and(($this->exports)())->toHaveCount(1)
        ->and(($this->cards)())->toBe([]);

    AccountantPacks::build($this->company, ($this->exports)()[0]->id);
    ($this->say)();

    expect(($this->cards)()[0]->payload['text'])->toBe(PACK_CARD);
});

it('balík, který už odešel, se podruhé nepošle; na výslovné přání se sestaví nový', function () {
    AccountantPacks::accountant($this->company);
    $sent = AccountantPacks::ready($this->company);
    ($this->agree)('act');
    ($this->say)();

    $again = ($this->say)();
    $rebuilt = ($this->say)(['rebuild' => true]);

    expect($again)->toBe([SendAccountantPackTool::NOT_SENT.'Tyhle podklady už účetní odešly.'.SendAccountantPackTool::HINTS['pack_already_sent'], true])
        ->and($rebuilt)->toBe([sprintf(SendAccountantPackTool::PREPARING, 'říjen 2026'), false])
        ->and(($this->emails)())->toBe(['jana@ucto.cz']);

    [$old, $new] = ($this->exports)();
    expect($old->id)->toBe($sent);
    AccountantPacks::build($this->company, $new->id);
    ($this->say)();

    expect(($this->emails)())->toBe(['jana@ucto.cz', 'jana@ucto.cz']);
});

it('odeslaný celý balík, kterému už odkaz vypršel, se sám od sebe znovu nesestaví', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    ($this->agree)('act');
    ($this->say)();
    expect(($this->emails)())->toHaveCount(1);

    $this->day = '2026-11-20';
    ($this->at)($this->minute);
    [$text, $error] = ($this->say)();

    expect($error)->toBeTrue()
        ->and($text)->toStartWith(SendAccountantPackTool::NOT_SENT.'Tyhle podklady už účetní odešly.')
        ->and(($this->exports)())->toHaveCount(1);
});

it('„udělej mi balík“, který už účetní odešel, řekne kdy a z kdy je; nový vznikne jen na výslovné přání', function (string $later) {
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    ($this->agree)('act');
    ($this->say)();
    $made = 'v úterý 3. listopadu v 10:00';

    // E-mail ještě čeká ve frontě: že odešel, Bára neřekne.
    expect(($this->prepare)())->toBe([sprintf(PrepareAccountantPackTool::SENDING, 'říjen 2026', $made), false])
        ->and(($this->emails)())->toHaveCount(1);

    $this->day = $later;
    ($this->at)($this->minute);

    expect(($this->prepare)())->toBe([sprintf(PrepareAccountantPackTool::SENT, 'říjen 2026', 'v úterý 3. listopadu v 10:01', $made), false])
        ->and(($this->exports)())->toHaveCount(1)
        ->and(($this->prepare)(['rebuild' => true]))->toBe([sprintf(PrepareAccountantPackTool::STARTED, 'říjen 2026'), false])
        ->and(($this->exports)())->toHaveCount(2);
})->with(['odkaz ještě platí' => ['2026-11-05'], 'odkaz už vypršel' => ['2026-11-20']]);

it('odeslaný balík z běžícího měsíce řekne, že je z doby před koncem měsíce; nový se připraví, až když něco přibylo', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company, '2026-11-01');
    ($this->agree)('act');
    ($this->say)(['month' => '2026-11']);
    ($this->emails)();
    $this->day = '2026-12-01';
    ($this->at)($this->minute);

    [$text] = ($this->prepare)(['month' => '2026-11']);

    expect($text)->toStartWith('Podklady za listopad 2026 už účetní odešly ')
        ->and($text)->toEndWith(PackClaim::BEFORE_MONTH_END)
        ->and(($this->exports)())->toHaveCount(1);

    AccountantPacks::cost($this->company, '2026-11-20');

    expect(($this->prepare)(['month' => '2026-11']))->toBe([sprintf(PrepareAccountantPackTool::STARTED, 'listopad 2026'), false]);
    AccountantPacks::build($this->company, ($this->exports)()[1]->id);
    expect(($this->prepare)(['month' => '2026-11'])[0])->toStartWith('Podklady za listopad 2026 jsou připravené')->toEndWith(PackClaim::SENT_BEFORE);
});

it('balík, jehož e-mail řemeslník vrátil, účetní neodešel: Bára ho dál nabídne', function () {
    AccountantPacks::accountant($this->company);
    $export = AccountantPacks::ready($this->company);
    ($this->agree)('act');
    ($this->say)();
    CompanyActions::run($this->company, new RunStatement("update room_messages set status = 'undone' where link_ref = ?", [$export]));

    expect(($this->prepare)())->toBe([sprintf(PrepareAccountantPackTool::READY, 'říjen 2026', 'v úterý 3. listopadu v 10:00'), false]);
});

it('co v balíku chybí, dostane Bára ve výsledku, když se ptá i když posílá sama', function (bool $alone) {
    AccountantPacks::accountant($this->company);
    $export = AccountantPacks::ready($this->company);
    $alone && ($this->agree)('act');
    // Dvě věci chybí, ale zapsaná je u záznamu jen jedna: druhá je z části, která se nesložila.
    foreach (["update company_export_items set missing = '[\"datum\", \"fotka\"]' where export_id = ?", 'update company_exports set missing = 2 where id = ?'] as $damage) {
        CompanyActions::run($this->company, new RunStatement($damage, [$export]));
    }

    [$text, $error] = ($this->say)();

    expect($error)->toBeFalse()
        ->and($text)->toStartWith($alone ? CardByAgreement::REPORTED : ProposeDecision::PENDING)
        ->and($text)->toEndWith('Co v podkladech není úplné: náklad '.SpokenAmount::of(20005, 'CZK').', Parkovné, 2. října: chybí datum, fotka; část podkladů se nepodařilo připravit, která to je, říká seznam v balíku.');
})->with(['bez dohody' => [false], 's dohodou' => [true]]);

it('balík za běžící měsíc to řekne; když po odeslání něco přibylo, místo „už odešly“ se sestaví nový a řekne, že nahrazuje odeslané', function (string $later) {
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company, '2026-11-01');
    ($this->agree)('act');
    $november = ['month' => '2026-11'];

    expect(($this->say)($november))->toBe([CardByAgreement::REPORTED.' '.PackClaim::BEFORE_MONTH_END, false])
        ->and(($this->cards)()[0]->payload['text'])->toEndWith(' dní. '.PackClaim::BEFORE_MONTH_END)
        ->and(($this->emails)())->toHaveCount(1);

    $this->day = $later;
    ($this->at)($this->minute);
    expect(($this->say)($november)[0])->toStartWith(SendAccountantPackTool::NOT_SENT.'Tyhle podklady už účetní odešly.')
        ->and(($this->exports)())->toHaveCount(1);

    AccountantPacks::cost($this->company, '2026-11-20');
    expect(($this->say)($november))->toBe([sprintf(SendAccountantPackTool::PREPARING, 'listopad 2026'), false]);
    AccountantPacks::build($this->company, ($this->exports)()[1]->id);

    $early = $later < '2026-12-01';
    expect(($this->say)($november))->toBe([implode(' ', [CardByAgreement::REPORTED, ...($early ? [PackClaim::BEFORE_MONTH_END] : []), PackClaim::SENT_BEFORE]), false])
        ->and(($this->emails)())->toHaveCount(2)
        ->and(array_map(fn ($email) => str_contains($email->text, 'Připravené jsou ještě před koncem měsíce, takže v nich nemusí být všechno.'), app(FakeEmailSender::class)->sent()))->toBe([true, $early]);
})->with(['po konci měsíce' => ['2026-12-01'], 'ještě v tom měsíci' => ['2026-11-25']]);

it('neposlaný balík z běžícího měsíce se po jeho konci nepošle: karta se stáhne a sestaví se nový', function () {
    [$this->day, $this->minute] = ['2026-11-30', 50];
    ($this->at)($this->minute);
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company, '2026-11-01');
    ($this->say)(['month' => '2026-11']);

    // Do konce platnosti balíku ještě zbývá.
    [$this->day, $this->minute] = ['2026-12-01', 0];
    ($this->at)($this->minute);
    [$text] = ($this->say)(['month' => '2026-11']);

    expect($text)->toBe(sprintf(SendAccountantPackTool::PREPARING, 'listopad 2026'))
        ->and(($this->statuses)())->toBe([ProposalStatus::Withdrawn])
        ->and(($this->exports)())->toHaveCount(2);
});

it('starší měsíc, který neodešel, Bára připomene u novějšího a prošlý na pokyn připraví znovu', function (bool $alone) {
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    $alone && ($this->agree)('act');
    $this->day = '2026-12-01';
    ($this->at)($this->minute);
    AccountantPacks::ready($this->company, '2026-11-01');
    $unsent = 'Podklady za říjen 2026 jsem účetní ještě neposlala. Když mi řekneš, nachystám je k odeslání.';

    expect(($this->prepare)(['month' => '2026-11'])[0])->toEndWith($unsent);
    [$text] = ($this->say)(['month' => '2026-11']);
    // Na kartě to už stojí; bez ní to řekne výsledek. Pokaždé jednou.
    expect(substr_count($text, $unsent))->toBe(1)
        ->and(array_last(($this->cards)())->payload['text'])->toEndWith($unsent)
        ->and(($this->say)())->toBe([sprintf(SendAccountantPackTool::PREPARING, 'říjen 2026'), false]);
})->with(['bez dohody' => [false], 's dohodou' => [true]]);

// #2537: že z karty odejde účetní e-mail, říká akce karty (`SharePack::effect()`), takže o ní rozhodují i dohody o psaní.
it('zákaz „nikdy sama nepiš“ kartu dohodou nepustí, řemeslník ji schválit smí a e-mail odejde', function () {
    $accountant = AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    ($this->agree)('act');
    expect(Rules::agree($this->company, 'never_initiate', 'person', $accountant, Rules::COMPOSED, ['forbids' => true])->ok())->toBeTrue();

    ($this->say)();

    expect(($this->statuses)())->toBe([ProposalStatus::Pending])
        ->and(($this->emails)())->toBe([]);

    expect(Proposals::answer($this->company, $this->scene->workerId, ($this->cards)()[0]->id, ['decision' => 'approve'])->ok())->toBeTrue();
    Turns::drainEvents();

    expect(($this->emails)())->toBe(['jana@ucto.cz']);
});

it('zákaz jiného tématu kartu podkladů nedrží; zákaz firmy přebije přesnější povolení u účetní', function (Closure $agreements) {
    $accountant = AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    $agreements($this, $accountant);

    ($this->say)();

    expect(($this->statuses)())->toBe([ProposalStatus::Answered])
        ->and(($this->emails)())->toBe(['jana@ucto.cz']);
})->with([
    'účetní „o penězích sama nepiš“' => [function ($test, string $accountant) {
        ($test->agree)('act');
        expect(Rules::agree($test->company, 'never_initiate', 'person', $accountant, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money'])->ok())->toBeTrue();
    }],
    'firma „nikdy sama nepiš“, téhle účetní „podklady posílej sama“' => [function ($test, string $accountant) {
        expect(Rules::agree($test->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true])->ok())->toBeTrue();
        ($test->agree)('act', scope: 'person', id: $accountant);
    }],
]);

it('„nikdy sama nepiš“ po odeslání podle dohody zastaví e-mail, který ještě čeká ve frontě', function () {
    $accountant = AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    ($this->agree)('act');
    ($this->say)();
    expect(($this->statuses)())->toBe([ProposalStatus::Answered])
        ->and(Rules::agree($this->company, 'never_initiate', 'person', $accountant, Rules::COMPOSED, ['forbids' => true])->ok())->toBeTrue()
        ->and(($this->emails)())->toBe([]);
});

// Review #2567: přesnější „zeptej se“ přebije obecný zákaz, takže rozhodnutí není zákaz. E-mail, který pustila dohoda, ale
// po výslovném „zeptej se“ sám odejít nesmí; e-mail, který schválil řemeslník, jeho pozdější dohoda nedrží.
it('„vždycky se mě zeptej“ po odeslání podle dohody zastaví e-mail, který ještě čeká ve frontě', function (bool $firmBan) {
    $accountant = AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    ($this->agree)('act');
    ($this->say)();
    expect(($this->statuses)())->toBe([ProposalStatus::Answered]);

    if ($firmBan) {
        expect(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true])->ok())->toBeTrue();
    }
    ($this->agree)('ask', scope: 'person', id: $accountant);

    expect(($this->emails)())->toBe([]);
})->with(['firma mezitím zakázala zahajovat zprávy' => [true], 'jen „zeptej se“ u účetní' => [false]]);

it('e-mail, který schválil řemeslník, pozdější zákaz firmy ani „vždycky se mě zeptej“ u účetní nezastaví', function () {
    $accountant = AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    ($this->say)();
    expect(Proposals::answer($this->company, $this->scene->workerId, ($this->cards)()[0]->id, ['decision' => 'approve'])->ok())->toBeTrue();
    Turns::drainEvents();

    expect(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true])->ok())->toBeTrue();
    ($this->agree)('ask', scope: 'person', id: $accountant);

    expect(($this->emails)())->toBe(['jana@ucto.cz']);
});

it('podklady se od přípravy změnily: karta starého balíku se stáhne, sestaví se nový a ten jde poslat', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    ($this->say)();
    AccountantPacks::cost($this->company);

    expect(($this->say)())->toBe([sprintf(SendAccountantPackTool::PREPARING, 'říjen 2026'), false])
        ->and(($this->statuses)())->toBe([ProposalStatus::Withdrawn])
        ->and(($this->exports)())->toHaveCount(2);

    AccountantPacks::build($this->company, ($this->exports)()[1]->id);
    ($this->say)();

    expect(($this->statuses)())->toBe([ProposalStatus::Withdrawn, ProposalStatus::Pending])
        ->and(($this->exports)())->toHaveCount(2);
});

it('odeslaný balík se kvůli nákladu, který přibyl potom, sám znovu nesestaví', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    ($this->agree)('act');
    ($this->say)();
    AccountantPacks::cost($this->company);

    [$text, $error] = ($this->say)();

    expect($error)->toBeTrue()
        ->and($text)->toStartWith(SendAccountantPackTool::NOT_SENT.'Tyhle podklady už účetní odešly.')
        ->and(($this->exports)())->toHaveCount(1);
});

it('nové sestavení stáhne čekající kartu starého balíku', function () {
    AccountantPacks::accountant($this->company);
    AccountantPacks::ready($this->company);
    ($this->say)();
    ($this->say)(['rebuild' => true]);

    expect(($this->statuses)())->toBe([ProposalStatus::Withdrawn])
        ->and(($this->exports)())->toHaveCount(2);
});

it('co chybí, na to se Bára zeptá, a karta nevznikne', function (Closure $given, string $expected, array $input = []) {
    $given($this->company);

    [$text, $error] = ($this->say)($input);

    expect($error)->toBeTrue()
        ->and($text)->toStartWith(SendAccountantPackTool::NOT_SENT.$expected)
        ->and(($this->cards)())->toBe([])
        ->and(($this->exports)())->toBe([]);
})->with([
    'účetní není' => [fn ($company) => AccountantPacks::cost($company), SendAccountantPackTool::NO_ACCOUNTANT],
    'účetní nemá e-mail' => [function ($company) {
        AccountantPacks::cost($company);
        AccountantPacks::accountant($company, null);
    }, 'Účetní nemá zapsaný e-mail, na který jde psát. Zeptej se'],
    'účetní si nepřeje zprávy' => [function ($company) {
        AccountantPacks::cost($company);
        People::run($company, new SetContactRefusal(AccountantPacks::accountant($company), true));
    }, 'Účetní si nepřeje dostávat zprávy.'],
    'měsíc bez dokladů i nákladů' => [fn ($company) => AccountantPacks::accountant($company), 'Za září 2026 nejsou žádné vystavené doklady ani náklady', ['month' => '2026-09']],
    'měsíc ještě nezačal' => [fn ($company) => AccountantPacks::accountant($company), 'Balík pro účetní za prosinec 2026 připravit nejde', ['month' => '2026-12']],
    'neplatný měsíc' => [fn ($company) => AccountantPacks::accountant($company), MonthPack::INVALID_MONTH, ['month' => '2026-13']],
]);

it('účetních je víc: Bára se zeptá které a vybrané založí kartu', function () {
    AccountantPacks::accountant($this->company);
    $eva = AccountantPacks::accountant($this->company, 'eva@ucto.cz', 'Eva Druhá', '+420602555444');
    AccountantPacks::ready($this->company);

    [$text, $error] = ($this->say)();
    expect($error)->toBeFalse()
        ->and($text)->toContain('Jana Účetní')->toContain('Eva Druhá')->toContain($eva)
        ->and(($this->cards)())->toBe([]);

    ($this->say)(['person_id' => "people/{$eva}"]);

    expect(($this->cards)()[0]->payload['command']['input'])->toMatchArray(['person_id' => $eva, 'email' => 'eva@ucto.cz']);
});
