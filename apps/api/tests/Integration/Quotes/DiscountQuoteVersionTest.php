<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\AnswerRelay;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Modes\Customer\InFlight\AnswersWaiting;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\FollowUpPending\FollowUpPendingGuard;
use App\Domain\Company\Company;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\FromQuote\AcceptedQuoteLines;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DiscountQuote\DiscountQuoteCommand;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Execution\FailedSteps;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteNotSaved;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rooms;

/*
 * Sleva do nabídky jako nová verze (#1537, story #47 UC-5): řemeslník na kartě předání slevy ťukne na volbu a Bára
 * z odeslané verze zapíše novou verzi s řádkem slevy na konci položek (zakladatel 27. 12. 2026, #2444: sleva je vždycky
 * řádek dokladu; nahrazuje „Snížit ceny položek“ ze 17. 12. 2026) a navrhne mu kartu „Poslat nabídku?“ s podpisem. Nabídka z `Quotes::content()` je 20 m² po 350 Kč,
 * 7 000 Kč (neplátce, převodem, platnost do 5. 12.).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | ťuknutí na volbu se slevou | koncept nové verze: tytéž položky s týmiž cenami a za nimi řádek „Sleva 5 %“ se zápornou částkou, částka přesně z volby; karta `send_quote` s podpisem v rozhovoru řemeslníka; slevu zákazník dostane nabídkou z té karty, navazující tah nevznikne (#1819, živé přehrání #2336 K4c a K4d) |
 * | kartu k odeslání řemeslník odmítl | navazující tah nevznikne ani potom |
 * | karta k odeslání čeká | drží každou další zprávu témuž zákazníkovi (review #2361 S1); po odmítnutí už ne |
 * | ťuknutí je zapsané, příkaz ještě neběžel | odpověď se už předává, další zpráva čeká (L2) |
 * | zákazník se po ťuknutí ozve | jeho tah ví jen, že řemeslník odpověděl na slevu a zpráva neodešla (S2) |
 * | myšlení po ťuknutí | nečeká na navazující tah, který nevznikne (L3); po „Bez slevy“ čeká |
 * | z provedení vznikla karta, která zákazníkovi zprávu nenese | odpověď předá navazující tah |
 * | dvě sazby DPH | řádek slevy pro každou sazbu, sleva se mezi ně dělí podle jejich podílu na ceně |
 * | haléře, množství s desetinami, položka za 0 Kč | ceny položek se nemění, sleva je zaokrouhlená jednou z celé ceny a volba ukazuje tutéž částku jako verze |
 * | zákazník nabídku mezi kartou a ťuknutím odmítl | verze se slevou vznikne a karta k odeslání taky: sleva je odpověď na odmítnutí |
 * | souhlas s kartou s podpisem | odejde verze se slevou |
 * | bez slevy, vlastní slova | nabídka se nemění, karta k odeslání nevznikne |
 * | odešla nová verze, karta slevy čeká | karta slevy se stáhne |
 * | nad verzí z volby je koncept | koncept se nepřepíše, karta k odeslání nevznikne, odpověď zákazníkovi nejde |
 * | platnost uplynula / nabídka přijatá mezi kartou a ťuknutím | verze nevznikne, karta předání `failed` s důvodem, zákazníkovi nic |
 * | přehrání příkazu po zápisu | druhé `ok`, jedna verze, jedna karta k odeslání |
 * | druhá sleva po odeslané první | další verze s druhým řádkem slevy z ceny po první; čekající starší karta k odeslání téže nabídky se stáhne |
 * | přijatá nabídka se slevou | faktura se z ní zatím nevystaví (navazující PR k #2444): položky se nepřevezmou a Bára dostane důvod |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00', 'Europe/Prague'));
    app(EventConsumers::class)->run();
    $this->company = Companies::create('Hájek podlahy');
    $this->room = ReplyTurns::room($this->company);
    $this->tradesman = Proposals::tradesman($this->company);
});

afterEach(fn () => Turns::repairInserts());

/** Odeslaná nabídka zákazníka místnosti s obsahem `$content` a karta předání slevy, kterou zákazník chce `$discount`; vrátí [nabídka, karta]. */
function discountVersionCard(Company $company, string $room, ?QuoteContent $content = null, int $discount = 1000): array
{
    $person = (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room));
    $quote = CompanyActions::run($company, new CreateQuote(Jobs::create($company, $person), $content ?? Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    BlindFake::knows($quote, 'nabídka z přípravy testu, tah je jeden; v rozhovoru je id z výsledku get_job_details');
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => $discount, 'quote_id' => $quote]])]);
    Turns::run($company, $room);

    return [$quote, discountVersionProposals($company, 'question')->sole()->id];
}

/** @return Collection<int, Proposal> návrhy druhu `$type` ve firmě v pořadí vzniku */
function discountVersionProposals(Company $company, string $type): Collection
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', $type)->orderBy('created_at')->get()->toBase());
}

/** Řemeslník ťukne na volbu `$option` (nebo napíše `text`) a exekutor vyřídí odpověď. */
function discountVersionAnswer(Company $company, string $card, array $answer): void
{
    expect(Proposals::answer($company, test()->tradesman, $card, $answer)->ok())->toBeTrue();
    Turns::drainEvents();
}

/** Karty k odeslání nabídky ve firmě. */
function discountVersionSendCards(Company $company): Collection
{
    return discountVersionProposals($company, 'approval')->filter(fn (Proposal $card) => data_get($card->payload, 'command.type') === SendQuoteCommand::NAME)->values();
}

it('ťuknutí na volbu se slevou: nová verze s řádkem slevy a karta „Poslat nabídku?“ s podpisem', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);

    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);

    $revision = Quotes::revision($this->company, $quote);
    $lines = array_map(fn (array $line) => [$line['name'], $line['quantity'], $line['unit'], $line['unit_price'], $line['vat_mode'], $line['origin']], Quotes::lines($this->company, $quote));
    $send = discountVersionSendCards($this->company)->sole();
    expect($revision->revision_no)->toBe(2)
        ->and($revision->sent_at)->toBeNull()
        ->and($revision->totals['payable'])->toBe(665000)
        ->and($revision->valid_until)->toBe('2026-12-05')
        ->and($lines)->toBe([['Pokládka vinylu', '20.000', 'square_metre', 35000, 'non_payer', 'said'], ['Sleva 5 %', '1.000', 'lump_sum', -35000, 'non_payer', 'discount']])
        ->and($revision->discounts)->toEqual([['discount_bp' => 500, 'vat' => 'with_vat', 'target' => 'quote']])
        ->and(Quotes::load($this->company, $quote)->state)->toBe(Quote::SENT)
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Answered)
        ->and($send->subject_type)->toBe('conversation')
        ->and($send->subject_id)->toBe($this->tradesman)
        // Karta ví, že vznikla ze slevy: po jejím vyřízení je v rozhovoru na řadě (#2336).
        ->and($send->follows_id)->toBe($card)
        ->and($send->requires_signature)->toBeTrue()
        ->and($send->payload['text'])->toBe('Poslat nabídku na 6 650 Kč (+420 777 123 456) s platností do 5. prosince zákazníkovi SMS?')
        ->and(data_get($send->payload, 'command.input.expected_version'))->toBe(3);
    // Jedna odpověď, jeden odesílatel (#1819): slevu zákazníkovi doručí nabídka z karty, navazující tah by k ní přidal
    // druhou kartu se zprávou „slevu udělá“ (K4c) nebo nové předání téže žádosti (K4d).
    Queue::assertNotPushed(RunFollowUpTurn::class);
    expect(discountVersionProposals($this->company, 'question')->where('status', ProposalStatus::Pending))->toBeEmpty()
        ->and(discountVersionProposals($this->company, 'approval'))->toHaveCount(1);
});

it('kartu k odeslání řemeslník odmítl: slevu zákazníkovi nepředá ani navazující tah', function () {
    [, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);

    discountVersionAnswer($this->company, discountVersionSendCards($this->company)->sole()->id, ['decision' => 'decline']);
    CardAnswers::redeliver($this->company->id, $card, 'proposal.settled');

    Queue::assertNotPushed(RunFollowUpTurn::class);
});

/** Zprávy zákazníkovi místnosti, které z odpovědi řemeslníka čekají na něj, jak je vidí jediné místo rozhodnutí: [odpověď, karta]. */
function discountVersionWaiting(Company $company, string $room): array
{
    return CompanyContext::run($company->id, fn () => array_map(fn (array $waiting) => [$waiting['answer']->id, $waiting['card']->id], app(AnswerRelay::class)->waiting($company->id, $room)));
}

/** Předává se zákazníkovi místnosti právě odpověď řemeslníka? */
function discountVersionRelaying(Company $company, string $room): bool
{
    return CompanyContext::run($company->id, fn () => app(AnswerRelay::class)->running($company->id, $room, AssistantMode::Customer));
}

/** Verdikt stráže `follow_up_pending` nad podnětem z vyřízení karty `$card`; `null` = podnět pustí. */
function discountVersionGuard(Company $company, string $card): mixed
{
    return CompanyContext::run($company->id, function () use ($company, $card) {
        $seq = DB::table('domain_events')->where('type', 'proposal.settled')->where('aggregate_id', $card)->value('seq');
        $cue = (new AssistantCue)->forceFill(['company_id' => $company->id, 'source_ref' => app(EventLog::class)->find((int) $seq)->id]);

        return app(FollowUpPendingGuard::class)->verdict($cue, CarbonImmutable::now());
    });
}

it('karta k odeslání drží další zprávu zákazníkovi, dokud čeká; po odmítnutí už ne (review #2361 S1)', function () {
    [, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);
    $send = discountVersionSendCards($this->company)->sole()->id;

    expect(discountVersionWaiting($this->company, $this->room))->toBe([[$card, $send]])
        ->and(discountVersionRelaying($this->company, $this->room))->toBeFalse()
        // Jiného zákazníka nedrží.
        ->and(discountVersionWaiting($this->company, (string) Rooms::sms($this->company, '+420602111222')->roomId))->toBe([]);

    discountVersionAnswer($this->company, $send, ['decision' => 'decline']);

    expect(discountVersionWaiting($this->company, $this->room))->toBe([]);
});

it('karta se zprávou z provedení odpovědi, která se zákazníkovi nepředává, další zprávu nedrží', function () {
    [, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);
    // Táž karta, jen položená z rozhovoru řemeslníka: její odpověď se zákazníkovi nepředává (`RelayedAnswers::toCustomer()`).
    DB::connection('pgsql_owner')->table('proposals')->where('id', $card)->update(['turn_id' => Turns::finished($this->company, AssistantMode::Tradesman, $this->room)]);

    expect(discountVersionWaiting($this->company, $this->room))->toBe([]);
});

it('ťuknutí je zapsané a příkaz ještě neběžel: odpověď se už předává (review #2361 L2)', function () {
    [, $card] = discountVersionCard($this->company, $this->room);

    expect(Proposals::answer($this->company, $this->tradesman, $card, ['option' => 'Po slevě 5 %: 6 650 Kč'])->ok())->toBeTrue()
        ->and(discountVersionRelaying($this->company, $this->room))->toBeTrue();
    Turns::drainEvents();

    expect(discountVersionRelaying($this->company, $this->room))->toBeFalse();
});

it('zákazník se po ťuknutí ozve: jeho tah ví, že řemeslník odpověděl na žádost o slevu a zpráva neodešla, znění ani částku ne (review #2361 S2)', function () {
    [, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);
    Rooms::sms($this->company, '+420777123456', 'Tak co ta sleva?');

    $model = FakeModel::swap([ReplyTurns::call('Pan Hájek o tom ví.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->room);
    $system = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))[0]->system;
    $block = substr($system, (int) strpos($system, '{"in_flight"'));
    $waiting = json_decode($block, true, flags: JSON_THROW_ON_ERROR)['in_flight']['answers_waiting_to_send'];

    expect($waiting)->toHaveCount(1)
        ->and(array_diff(array_keys($waiting[0]), ['id', 'topic_kind', 'answered', 'status']))->toBe([])
        ->and($waiting[0]['id'])->toBe($card)
        // Které věci se to týká: tah může mít otevřených víc (sleva a termín).
        ->and($waiting[0]['topic_kind'])->toBe('discount')
        ->and($waiting[0]['status'])->toBe(AnswersWaiting::STATUS)
        ->and($block)->not->toContain('6 650')
        ->and($block)->not->toContain('answers_to_relay');
});

it('myšlení po ťuknutí na slevu nečeká na navazující tah, který nevznikne; po „Bez slevy“ na něj čeká (review #2361 L3)', function () {
    [, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);

    expect(discountVersionGuard($this->company, $card))->toBeNull();

    $second = Proposals::id(Proposals::send($this->company, Proposals::make('question', ['kind' => 'text', 'text' => 'Děláte i malování?'], $this->room, turnId: Turns::finished($this->company, AssistantMode::Customer, $this->room))));
    discountVersionAnswer($this->company, $second, ['text' => 'Jo, ale jen po svých podlahách.']);

    expect(discountVersionGuard($this->company, $second))->not->toBeNull();
});

it('z provedení vznikla jen karta, která zákazníkovi zprávu nenese: odpověď předá navazující tah', function () {
    [, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);
    // Karta k odeslání z provedení nevznikla; místo ní jiná karta bez zprávy zákazníkovi.
    $other = Proposals::approval($this->company, $this->room);
    DB::connection('pgsql_owner')->table('proposals')->where('follows_id', $card)->update(['follows_id' => null]);
    DB::connection('pgsql_owner')->table('proposals')->where('id', $other)->update(['follows_id' => $card]);

    CardAnswers::redeliver($this->company->id, $card, 'proposal.settled');

    Queue::assertPushed(RunFollowUpTurn::class, 1);
    // Karta bez zprávy zákazníkovi ani další zprávu nedrží.
    expect(discountVersionWaiting($this->company, $this->room))->toBe([]);
});

it('souhlas s kartou s podpisem odešle verzi se slevou', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 10 %: 6 300 Kč']);
    $send = discountVersionSendCards($this->company)->sole();

    Proposals::answer($this->company, $this->tradesman, $send->id, ['decision' => 'approve'], new DeviceSignature($send->payload_hash, Quotes::SIGNED));
    Turns::drainEvents();

    $revision = Quotes::revision($this->company, $quote);
    expect($revision->revision_no)->toBe(2)
        ->and($revision->sent_at)->not->toBeNull()
        ->and($revision->totals['payable'])->toBe(630000)
        ->and(Proposals::load($this->company, $send->id)->outcome)->toBe(SettlementOutcome::Approved)
        // Nabídku pozná Hlídač jako zprávu s tou odpovědí podle karty z provedení, i když na sobě kartu nenese.
        ->and(CompanyContext::run($this->company->id, fn () => app(AnswerRelay::class)->state(Proposals::load($this->company, $card))))->toBe(AnswerRelay::SENT);
});

it('nová verze vyjde přesně na částku z volby: řádek slevy po sazbách, ceny s daní, hotovost, haléře', function (QuoteContent $content, string $option, int $payable, array $prices) {
    [$quote, $card] = discountVersionCard($this->company, $this->room, $content);

    discountVersionAnswer($this->company, $card, ['option' => $option]);

    $revision = Quotes::revision($this->company, $quote);
    $lines = Quotes::lines($this->company, $quote);
    expect($revision->revision_no)->toBe(2)
        ->and($revision->totals['payable'])->toBe($payable)
        ->and(array_column($lines, 'unit_price'))->toBe($prices)
        ->and(array_column(array_slice($lines, 0, count($content->lines)), 'quantity'))->toBe(array_map(fn (QuoteLine $line) => number_format((float) $line->quantity, 3, '.', ''), $content->lines))
        ->and(discountVersionSendCards($this->company))->toHaveCount(1);
})->with([
    // Ceny položek zůstávají, za nimi řádky slev: 10 % ze 7 000 a z 1 000 Kč bez DPH.
    'plátce, 21 % a 12 %' => [fn () => discountVersionContent([['Pokládka vinylu', '20.000', 35000, 'standard', 'standard'], ['Lišty', '10.000', 10000, 'standard', 'reduced']]), 'Po slevě 10 %: 8 631 Kč s DPH', 863100, [35000, 10000, -70000, -10000]],
    'plátce, ceny s daní' => [fn () => discountVersionContent([['Pokládka vinylu', '20.000', 35000, 'standard', 'standard'], ['Lišty', '10.000', 10000, 'standard', 'reduced']], 'gross'), 'Po slevě 5 %: 7 600 Kč s DPH', 760000, [35000, 10000, -35000, -5000]],
    // 5 % z 1 100 Kč je 55 Kč: 49,9995 a 5,0005 Kč, haléř navíc dostane větší zbytek. 949,99 + 95,01 + DPH 199,50 + 11,40 = 1 255,90 Kč.
    'plátce hotově, dvě sazby' => [fn () => discountVersionContent([['Pokládka vinylu', '3.000', 33333, 'standard', 'standard'], ['Lišty', '1.000', 10001, 'standard', 'reduced']], payment: PaymentMethod::Cash), 'Po slevě 5 %: 1 256 Kč s DPH', 125600, [33333, 10001, -5000, -500]],
    'hotově se zaokrouhlí na koruny' => [fn () => discountVersionContent([['Pokládka vinylu', '20.000', 35050, 'non_payer', null]], payment: PaymentMethod::Cash), 'Po slevě 5 %: 6 660 Kč', 666000, [35050, -35050]],
    // 5 % z 999,99 Kč je 49,9995 Kč, tedy 50 Kč.
    'tři položky po 333,33 Kč' => [fn () => discountVersionContent(array_fill(0, 3, ['Montáž', '1.000', 33333, 'non_payer', null])), 'Po slevě 5 %: 949,99 Kč', 94999, [33333, 33333, 33333, -5000]],
    'dvě položky, jeden řádek slevy' => [fn () => discountVersionContent([['Montáž', '3.000', 33333, 'non_payer', null], ['Doprava', '1.000', 10001, 'non_payer', null]]), 'Po slevě 5 %: 1 045 Kč', 104500, [33333, 10001, -5500]],
    'položka za 0 Kč' => [fn () => discountVersionContent([['Doprava', '1.000', 0, 'non_payer', null], ['Pokládka vinylu', '20.000', 35011, 'non_payer', null]]), 'Po slevě 5 %: 6 652,09 Kč', 665209, [0, 35011, -35011]],
    'levná položka' => [fn () => discountVersionContent([['Pokládka vinylu', '20.000', 35011, 'non_payer', null], ['Hmoždinka', '1.000', 100, 'non_payer', null]]), 'Po slevě 5 %: 6 653,04 Kč', 665304, [35011, 100, -35016]],
    // 875,28 + 225,17 = 1 100,45 Kč; 5 % je 55,0225 Kč, tedy 55,02 Kč.
    'množství s desetinami' => [fn () => discountVersionContent([['Pokládka vinylu', '2.500', 35011, 'non_payer', null], ['Práce', '0.500', 45033, 'non_payer', null]]), 'Po slevě 5 %: 1 045,43 Kč', 104543, [35011, 45033, -5502]],
]);

it('bez slevy nebo vlastními slovy se nabídka nemění a karta k odeslání nevznikne', function (array $answer, int $relayed) {
    [$quote, $card] = discountVersionCard($this->company, $this->room);

    discountVersionAnswer($this->company, $card, $answer);

    expect(Quotes::revision($this->company, $quote)->revision_no)->toBe(1)
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Answered)
        ->and(discountVersionSendCards($this->company))->toBeEmpty();
    // Volbu bez slevy Bára předá zákazníkovi hned, vlastní slova zůstávají u řemeslníka.
    Queue::assertPushed(RunFollowUpTurn::class, $relayed);
})->with([
    'bez slevy' => [['option' => 'Bez slevy: 7 000 Kč'], 1],
    'vlastní slova' => [['text' => 'Zavolám mu sám.'], 0],
]);

it('odejde nová verze nabídky: čekající karta slevy ze starší verze se stáhne', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    expect(CompanyActions::run($this->company, new EditQuote($quote, 2, discountVersionContent([['Pokládka vinylu', '20.000', 50000, 'non_payer', null]])))->ok())->toBeTrue();
    Turns::drainEvents();
    expect(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending);

    expect(Quotes::run($this->company, SendQuote::direct($quote, 3))->ok())->toBeTrue();
    Turns::drainEvents();

    expect(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Withdrawn);
});

it('nad verzí z volby je koncept: nepřepíše se, karta k odeslání nevznikne a zákazníkovi se nic nepředá', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    expect(CompanyActions::run($this->company, new EditQuote($quote, 2, discountVersionContent([['Pokládka vinylu', '20.000', 50000, 'non_payer', null]])))->ok())->toBeTrue();

    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);

    $revision = Quotes::revision($this->company, $quote);
    expect($revision->revision_no)->toBe(2)
        ->and($revision->totals['payable'])->toBe(1000000)
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(discountVersionReason($this->company, $card))->toBe('Nabídka má rozpracovanou úpravu, sleva se do ní nezapsala.')
        ->and(discountVersionSendCards($this->company))->toBeEmpty();
    Queue::assertNotPushed(RunFollowUpTurn::class);
});

it('nabídku se slevou by nešlo poslat: verze nevznikne, karta předání skončí s důvodem a zákazníkovi se nic nepředá', function (Closure $meanwhile, string $reason) {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    $meanwhile($this, $quote);

    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);

    expect(Quotes::revision($this->company, $quote)->revision_no)->toBe(1)
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(discountVersionReason($this->company, $card))->toBe($reason)
        ->and(discountVersionSendCards($this->company))->toBeEmpty();
    Queue::assertNotPushed(RunFollowUpTurn::class);
})->with([
    'platnost mezitím uplynula' => [fn (object $t) => $t->travelTo(CarbonImmutable::parse('2026-12-06 10:00', 'Europe/Prague')), 'Sleva se do nabídky nezapsala, nabídku by nešlo poslat. Platnost nabídky už uplynula.'],
    'zákazník mezitím nabídku přijal' => [fn (object $t, string $quote) => Quotes::setState($t->company, $quote, Quote::ACCEPTED), 'Schválenou nabídku už nelze upravit. Vícepráce patří do nové nabídky.'],
]);

it('zákazník nabídku mezi kartou a ťuknutím odmítl: verze se slevou i karta k odeslání vzniknou', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    Quotes::setState($this->company, $quote, Quote::DECLINED);

    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);

    $revision = Quotes::revision($this->company, $quote);
    expect($revision->revision_no)->toBe(2)
        ->and($revision->totals['payable'])->toBe(665000)
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Answered)
        ->and(discountVersionSendCards($this->company))->toHaveCount(1);
});

it('přehrání příkazu po zápisu verze: druhé ok, jedna verze a jedna karta k odeslání', function () {
    [$quote] = discountVersionCard($this->company, $this->room);
    $command = discountVersionCommand($this, $quote, 665000);
    $actor = Actor::tradesman($this->company->id, $this->tradesman);

    $first = app(DiscountQuoteCommand::class)->execute($actor, $command);
    $second = app(DiscountQuoteCommand::class)->execute($actor, $command);

    expect($first->ok())->toBeTrue()
        ->and($second->ok())->toBeTrue()
        ->and($second->data)->toBe($first->data)
        ->and(Quotes::revision($this->company, $quote)->revision_no)->toBe(2)
        ->and(discountVersionSendCards($this->company))->toHaveCount(1);
});

it('druhá sleva po odeslané první: druhý řádek slevy z ceny po první, starší čekající karta k odeslání se stáhne', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);
    $older = discountVersionSendCards($this->company)->sole();
    // Řemeslník verzi odeslal napřímo, karta „Poslat?“ zůstala čekat.
    expect(Quotes::run($this->company, SendQuote::direct($quote, 3))->ok())->toBeTrue();
    Turns::drainEvents();
    Rooms::sms($this->company, '+420777123456', 'A nešlo by to ještě levněji?');
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 1000, 'quote_id' => $quote]])]);
    Turns::run($this->company, $this->room);
    $second = discountVersionProposals($this->company, 'question')->firstWhere('status', ProposalStatus::Pending)->id;
    expect(Proposals::load($this->company, $older->id)->status)->toBe(ProposalStatus::Pending);

    discountVersionAnswer($this->company, $second, ['option' => 'Po slevě 10 %: 5 985 Kč']);

    $revision = Quotes::revision($this->company, $quote);
    $cards = discountVersionSendCards($this->company);
    expect($revision->revision_no)->toBe(3)
        ->and($revision->totals['payable'])->toBe(598500)
        ->and(array_column(Quotes::lines($this->company, $quote), 'unit_price'))->toBe([35000, -35000, -66500])
        ->and(Proposals::load($this->company, $older->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and($cards)->toHaveCount(2)
        // Čas testu stojí, karty mají stejný okamžik vzniku: novou pozná podle ID.
        ->and($cards->firstWhere('id', '!==', $older->id)?->status)->toBe(ProposalStatus::Pending);
});

it('přijatá nabídka se slevou: faktura převezme položky s klíči řádků a slevy, jak je řemeslník řekl (#2563)', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);
    expect(Quotes::run($this->company, SendQuote::direct($quote, 3))->ok())->toBeTrue();
    Quotes::setState($this->company, $quote, Quote::ACCEPTED);

    [$lines, $discounts] = CompanyContext::run($this->company->id, fn () => AcceptedQuoteLines::of(Quotes::load($this->company, $quote)));

    expect(array_map(fn (DraftLine $line) => [$line->name, $line->unitPrice, $line->origin, $line->key], $lines))->toBe([['Pokládka vinylu', 35000, 'said', 1]])
        ->and(array_map(fn (AppliedDiscount $discount) => $discount->data(), $discounts))->toEqual(Quotes::revision($this->company, $quote)->discounts);
});

it('zápis verze ověří klíče řádků: klíč, který nabídka nemá, klíč smazané položky a týž klíč dvakrát odmítne', function (array $keys) {
    $quote = Quotes::create($this->company, '777999888');
    $line = fn (?int $key) => new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, 'said', key: $key);
    $content = fn (array $keys) => new QuoteContent(array_map($line, $keys), 'net', (string) $this->company->today(), (string) $this->company->today()->plusDays(30));
    // Položka s klíčem 2 přibyla a zase zmizela: nabídka má jen klíč 1, další nová dostane 3.
    expect(CompanyActions::run($this->company, new EditQuote($quote, 1, $content([1, null])))->ok())->toBeTrue()
        ->and(CompanyActions::run($this->company, new EditQuote($quote, 2, $content([1])))->ok())->toBeTrue();

    $result = CompanyActions::run($this->company, new EditQuote($quote, 3, $content($keys)));

    // Řemeslník nedostane interní pojmy, technický důvod je v logu.
    expect([$result->ok(), $result->data['code'] ?? null, $result->reason])->toBe([false, QuoteRevision::LINE_KEYS, QuoteNotSaved::SAID])
        ->and(Quotes::load($this->company, $quote)->last_line_key)->toBe(2)
        ->and(array_column(Quotes::lines($this->company, $quote), 'line_key'))->toBe([1]);
})->with([
    'klíč, který nabídka nepřidělila' => [[1, 99]],
    'klíč smazané položky' => [[1, 2]],
    'týž klíč dvakrát' => [[1, 1]],
    'nula' => [[0]],
]);

it('zápis verze bere klíče řádků jen z téže nabídky: klíč, který má jen jiná nabídka firmy, odmítne', function () {
    $line = fn (?int $key) => new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, 'said', key: $key);
    $content = fn (array $keys) => new QuoteContent(array_map($line, $keys), 'net', (string) $this->company->today(), (string) $this->company->today()->plusDays(30));
    // Jiná nabídka firmy má položky s klíči 1 a 2, tahle jen s klíčem 1.
    $other = Quotes::create($this->company, '777999887');
    $quote = Quotes::create($this->company, '777999888');
    expect(CompanyActions::run($this->company, new EditQuote($other, 1, $content([1, null])))->ok())->toBeTrue()
        ->and(array_column(Quotes::lines($this->company, $other), 'line_key'))->toBe([1, 2]);

    $result = CompanyActions::run($this->company, new EditQuote($quote, 1, $content([1, 2])));

    expect([$result->ok(), $result->data['code'] ?? null, $result->reason])->toBe([false, QuoteRevision::LINE_KEYS, QuoteNotSaved::SAID])
        ->and(array_column(Quotes::lines($this->company, $quote), 'line_key'))->toBe([1]);
});

it('příkaz slevy odmítne částku, která nesedí s novou verzí', function () {
    [$quote] = discountVersionCard($this->company, $this->room);
    $command = discountVersionCommand($this, $quote, 665001);

    $result = app(DiscountQuoteCommand::class)->execute(Actor::tradesman($this->company->id, $this->tradesman), $command);

    expect($result->ok())->toBeFalse()
        ->and($result->rejectionCode(''))->toBe(DiscountQuoteCommand::MISMATCH)
        ->and(Quotes::revision($this->company, $quote)->revision_no)->toBe(1);
});

/**
 * Obsah nabídky z položek `[název, množství, cena za jednotku v haléřích, režim DPH, kód sazby]` (kus).
 *
 * @param  list<array{string, string, int, string, ?string}>  $lines
 */
function discountVersionContent(array $lines, string $basis = 'net', PaymentMethod $payment = PaymentMethod::Cashless): QuoteContent
{
    return new QuoteContent(array_map(fn (array $line) => new QuoteLine($line[0], $line[1], Unit::Piece, $line[2], $line[3], $line[4], 'said'), $lines), $basis, '2026-11-05', '2026-12-05', $payment);
}

/** Schválený příkaz slevy 5 % nad odeslanou verzí nabídky `$quote` s částkou `$payable` z volby. */
function discountVersionCommand(object $t, string $quote, int $payable): ApprovedCommand
{
    $revision = Quotes::revision($t->company, $quote);

    return new ApprovedCommand($t->company->id, $t->tradesman, (string) Str::uuid7(), 'hash', new SubjectRef('room', $t->room), ['quote_id' => $quote, 'quote_revision_id' => $revision->id, 'discount_bp' => 500, 'payable' => $payable], [], 'discount-test');
}

/** Proč karta `$card` neprošla, jak to vidí řemeslník. */
function discountVersionReason(Company $company, string $card): ?string
{
    return CompanyContext::run($company->id, fn () => app(FailedSteps::class)->reasons([$card])[$card]['failure_reason'] ?? null);
}
