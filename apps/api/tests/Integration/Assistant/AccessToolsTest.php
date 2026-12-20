<?php

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Actions\DeclineAccess;
use App\Domain\AccessGrants\Actions\GrantAccess;
use App\Domain\AccessGrants\Actions\OfferAccess;
use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\AccessGrants\Kinds\ForgetsData;
use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\OfferAccess\OfferAccessTool;
use App\Domain\Assistant\Tools\RevokeAccess\RevokeAccessTool;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Commands\DeclineAccess\DeclineAccessCommand;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Types\Question\Contents\AccessOffer\AccessOfferContent;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\PhoneTestMode;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\SentenceAnswers;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Contacts\ManualPrivateMarks;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Nabídka a vypnutí přístupu přes Báru (#1634, story #82 UC-3 a UC-4) šev tahu s fake modelem nad záznamem přístupů (#77).
 * Kdy přístup nabídnout a který přístup řemeslník větou myslí, je porozumění modelu a měří ho eval (TODO(#1638)); samotné
 * akce a REST z telefonu ověřuje `AccessGrantsTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | Bára v rozhovoru nabídne kalendář | stav „nabídnuto“, karta Povolit / Teď ne v rozhovoru řemeslníka s větou Báry a tím, co uvidí |
 * | „Teď ne“ na kartě i větou | stav „odmítnuto“ s klidem 14 dní; další nabídka téhož přístupu se odmítne, karta nevznikne |
 * | „Povolit“ ťuknutím (kalendář, kontakty) | stav „uděleno“, karta vyřízená (#1635); telefon ho pošle až po oprávnění systému |
 * | „Povolit“ větou | neplatná odpověď, karta čeká, stav se nezmění: Bára bez oprávnění telefonu přístup nedostane |
 * | `allow` odpovězený jádrem jako věta Báry (mimo filtr odpovědí větou) | příkaz karty ho odmítne, stav zůstane „nabídnuto“ |
 * | udělený kalendář a kontakty | Bára v tahu dostane pravdivý fakt, že přístup je povolený, ale zatím z něj nic nechodí (#498, #238) |
 * | oznámení a přesměrování hovorů | karta „Povolit“ nenabízí: ťuknutí je neplatná odpověď, Bára dostane, že povolit nejde |
 * | přístup už udělen | věta pro Báru, karta nevznikne |
 * | táž nabídka podruhé, dokud čeká (i porada po rozhovoru) | věta pro Báru, druhá karta nevznikne; jiný přístup dá vlastní kartu |
 * | „kalendář ti už nedám“ (s povolenou oblastí i bez) | vypnuto hned, „odebráno“, bez karty, krok `access_revoked` v deníku, Bára dostane, co je vypnuto (zakladatel 20. 12. 2026) |
 * | totéž z téže zprávy znovu | nic dalšího, jeden krok |
 * | jeho slova v téhle zprávě nejsou | nic se nevypne |
 * | věta z dřívějšího tahu, jen v SMS zákazníka nebo jen v Bářině odpovědi | nic se nevypne: platí jen jeho zprávy tohoto tahu |
 * | vypnutí druhu bez značky `ForgetsData` (oznámení, přesměrování) | výsledek netvrdí smazání |
 * | „kontakty ti nedám“ | smažou se otisky z telefonu; ruční označení soukromého čísla zůstane a zprávu z něj dál vyřadí (zakladatel 20. 12. 2026) |
 * | vypnutí přístupu, který Bára nemá | věta pro Báru, nic se nezmění, krok nevznikne |
 * | kolega a karta nabídky v cizím rozhovoru | neodpoví |
 * | přesměrování (přístup firmy) / kalendář kolegy | vypne kterýkoli člen / jen jeho držitel |
 * | složka porady | chybějící přístupy po členech, bez uděleného a bez odmítnutého v klidu; nabídnutý s `since` |
 * | porada nabídne přístup členovi ze složky | karta v rozhovoru toho člena |
 * | porada bez `user_id` / s uživatelem cizí firmy | nic se nenabídne |
 * | v rozhovoru řemeslníka `user_id` kolegy | nic se nenabídne: v rozhovoru jen jemu samému |
 * | zákazník a hovor | nástroje nemají; vypnutí přístupu jen v rozhovoru s řemeslníkem |
 * | tah řemeslníka | stav přístupů po druzích a jestli je smí nabídnout (týž klid jako složka; udělený s `note`, je-li povolený, ale zatím nic nechodí); po klidu zase smí |
 * | tah zákazníka a hovoru | stav přístupů nedostanou |
 * | druhá firma | její přístupy ve složce nejsou |
 * | každý druh přístupu | má text „k …“ a co Bára uvidí; co se smazalo, jen druh se značkou `ForgetsData` |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    test()->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    $this->company = $this->scene->company;
    $this->worker = $this->scene->workerId;
    // Řemeslník napíše větu a Bára zavolá `$tool`; vrátí výsledek nástroje [text, chyba].
    $this->say = function (string $tool, array $input, string $said = 'Domluv mu to.'): array {
        $model = TradesmanTurns::ask($this->scene, $said, [Reply::withToolCall($tool, $input, id: 'call_access'), Reply::withText('Dobře.')]);
        Turns::drainEvents();

        return ReplyTurns::results($model)[0];
    };
    $this->revoke = fn (string $access): array => ($this->say)(RevokeAccessTool::NAME, ['said' => 'Kalendář ti už nedám', 'access' => $access], 'Kalendář ti už nedám.');
    $this->offer = fn (string $access = 'calendar'): array => ($this->say)(OfferAccessTool::NAME, ['access' => $access, 'text' => 'Termíny pak domluvím jen do volna.', 'user_id' => null]);
    $this->cards = fn (string $type = 'question'): array => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('type', $type)->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'subject' => [$card->subject_type, $card->subject_id], 'outcome' => $card->outcome, 'signed' => $card->requires_signature, 'payload' => json_decode($card->payload, true)])
        ->filter(fn (array $card) => $type !== 'question' || $card['payload']['kind'] === AccessOfferContent::NAME)->values()->all());
    $this->state = fn (string $access = 'calendar'): ?string => CompanyContext::run($this->company->id, fn () => DB::table('access_grants')->where('kind', $access)->value('state'));
    $this->answer = function (string $cardId, array $answer): void {
        Proposals::answer($this->company, $this->worker, $cardId, $answer);
        Turns::drainEvents();
    };
    $this->grant = fn (string $access) => expect(CompanyActions::run($this->company, new GrantAccess($access), actor: Actor::tradesman($this->company->id, $this->worker))->ok())->toBeTrue();
    $this->missing = fn (): array => Dossiers::of($this->company, CueSubject::COMPANY, $this->company->id)['open_items']['missing_access'] ?? [];
});

afterEach(fn () => Turns::repairInserts());

it('nabídka kalendáře: stav nabídnuto a karta Teď ne v rozhovoru řemeslníka s větou Báry a tím, co uvidí', function () {
    [$said, $error] = ($this->offer)();
    [$card] = ($this->cards)();

    expect($error)->toBeFalse()
        ->and($said)->toContain(OfferAccessTool::OFFERED)
        ->and(($this->state)())->toBe('offered')
        ->and($card['subject'])->toBe([ConversationSubject::NAME, $this->worker])
        ->and($card['payload'])->toEqual(['kind' => 'access_offer', 'access' => 'calendar', 'text' => 'Termíny pak domluvím jen do volna.',
            'sees' => 'Bára uvidí jen, kdy máš v kalendáři telefonu obsazeno. Názvy, místa ani popisy událostí neuvidí.']);
});

it('„Teď ne“ zapíše odmítnutí na 14 dní a další nabídka téhož přístupu kartu nedá', function () {
    ($this->offer)();
    ($this->answer)(($this->cards)()[0]['id'], ['option' => AccessOfferContent::NOT_NOW]);
    $snoozed = CompanyContext::run($this->company->id, fn () => DB::table('access_grants')->where('kind', 'calendar')->value('snoozed_until'));

    test()->travelTo(Appointments::at('2026-11-19 10:00'));
    [$said] = ($this->offer)();

    expect(($this->state)())->toBe('declined')
        ->and(CarbonImmutable::parse($snoozed)->equalTo(Appointments::at('2026-11-23 10:00')))->toBeTrue()
        ->and($said)->toContain(OfferAccessTool::SNOOZED)
        ->and(($this->cards)())->toHaveCount(1);
});

it('„Povolit“ ťuknutím u kalendáře i kontaktů udělí přístup a kartu vyřídí', function (string $access) {
    ($this->offer)($access);
    ($this->answer)(($this->cards)()[0]['id'], ['option' => AccessOfferContent::ALLOW]);

    expect(($this->state)($access))->toBe('granted')
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Answered->value);
})->with(['calendar', 'contacts']);

it('„Povolit“ u oznámení a přesměrování karta nenabízí: odpověď je neplatná a Bára dostane, že povolit nejde', function (string $access) {
    [$said] = ($this->offer)($access);
    $answered = Proposals::answer($this->company, $this->worker, ($this->cards)()[0]['id'], ['option' => AccessOfferContent::ALLOW]);
    Turns::drainEvents();

    expect($said)->toContain(OfferAccessTool::OFFERED_NOT_ALLOWABLE)
        ->and($answered->rejectionCode(''))->toBe('invalid_answer')
        ->and(($this->state)($access))->toBe('offered')
        ->and(($this->cards)()[0]['outcome'])->toBeNull();
})->with(['notifications', 'call_forwarding']);

it('„teď ne“ větou zapíše totéž odmítnutí jako ťuknutí a kartu vyřídí', function () {
    ($this->offer)();
    // Fronta jako v `AnswerQuestionContentsTest`: výsledek karty (#1821) nespustí navazující tah uvnitř čekání nástroje.
    Queue::fake();
    $card = ($this->cards)()[0]['id'];

    [[, $error]] = SentenceAnswers::turn($this, $this->scene, 'Teď ne, díky.', Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'Teď ne', 'answer' => ['option' => AccessOfferContent::NOT_NOW]], id: 'call_answer'));

    expect($error)->toBeFalse()
        ->and(SentenceAnswers::command($this->company, $card))->toEqual([DeclineAccessCommand::NAME, ['access' => 'calendar']])
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Answered->value)
        ->and(($this->state)())->toBe('declined');
});

it('„povol“ větou nic neudělí: smí jen ťuknutí v telefonu, karta čeká a přístup zůstane nabídnutý', function () {
    ($this->offer)();
    $card = ($this->cards)()[0]['id'];

    [[$said, $error]] = SentenceAnswers::turn($this, $this->scene, 'Jo, povol si ho.', Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'povol si ho', 'answer' => ['option' => 'allow']], id: 'call_answer'));

    expect($error)->toBeTrue()
        ->and($said)->toBe(AnswerCardTool::INVALID_ANSWER)
        ->and(($this->cards)()[0]['outcome'])->toBeNull()
        ->and(($this->state)())->toBe('offered');
});

it('udělený přístup Bára nenabídne', function () {
    ($this->grant)('calendar');

    [$said] = ($this->offer)();

    // Povolený kalendář: fakt, že z něj Bára zatím nic nečte, je samostatná pravdivá věta (#1635).
    expect($said)->toContain(OfferAccessTool::GRANTED)->toContain('Kalendář zatím nečteš.')
        ->and(($this->cards)())->toBe([])
        ->and(($this->state)())->toBe('granted');
});

it('`allow` odpovězený jádrem jako věta Báry přístup neudělí: příkaz karty odmítne odpověď se značkou systému', function () {
    ($this->offer)();
    $card = ($this->cards)()[0]['id'];
    $answerAsSentence = new class($card) implements Action, ConcernsNoCustomer, FreeForUser
    {
        public function __construct(public string $proposalId) {}

        public function handle(ActionContext $context): array
        {
            return Decisions::answerForUser($context, $this->proposalId, ['option' => AccessOfferContent::ALLOW], 'Jo, povol si ho.', 'povol si ho');
        }
    };

    $answered = CompanyActions::run($this->company, $answerAsSentence, actor: Actor::assistantFor($this->company->id, $this->worker));
    Turns::drainEvents();

    // Jádro odpověď přijalo, ale příkaz karty ji odmítl: karta nevyšla a přístup se neudělil.
    expect($answered->reason ?? $answered->rejectionCode(''))->toBe('')
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Failed->value)
        ->and(($this->state)())->toBe('offered');
});

it('udělený kalendář a kontakty nesou fakt, že z nich zatím nic nechodí; ostatní druhy ne', function (string $access, bool $notUsedYet) {
    ($this->grant)($access);
    $overview = CompanyContext::run($this->company->id, fn () => app(AccessGrants::class)->overview($this->worker, CarbonImmutable::now()))[$access];

    expect($overview['state'])->toBe('granted')
        ->and(isset($overview['note']))->toBe($notUsedYet);
})->with([['calendar', true], ['contacts', true], ['call_forwarding', false], ['notifications', false]]);

it('blok přístupů v nejhorším stavu (dva udělené s fakty, dva odmítnuté) se vejde do 300 znaků', function () {
    foreach (['calendar', 'contacts'] as $access) {
        ($this->grant)($access);
    }
    foreach (['notifications', 'call_forwarding'] as $access) {
        CompanyActions::run($this->company, new OfferAccess($access, $this->worker), actor: Actor::assistantFor($this->company->id, $this->worker));
        CompanyActions::run($this->company, new DeclineAccess($access), actor: Actor::tradesman($this->company->id, $this->worker));
    }
    $access = CompanyContext::run($this->company->id, fn () => app(AccessGrants::class)->overview($this->worker, CarbonImmutable::now()));

    expect(array_map(fn (array $grant): string => $grant['state'], $access))->toBe(['notifications' => 'declined', 'calendar' => 'granted', 'contacts' => 'granted', 'call_forwarding' => 'declined'])
        ->and(mb_strlen((string) json_encode($access, JSON_UNESCAPED_UNICODE)))->toBeLessThanOrEqual(300);
});

it('táž nabídka podruhé kartu nezdvojí, jiný přístup dá vlastní kartu', function () {
    ($this->offer)();
    [$again] = ($this->offer)();
    ($this->offer)('contacts');

    expect($again)->toContain(OfferAccessTool::PENDING)
        ->and(array_map(fn (array $card) => $card['payload']['access'], ($this->cards)()))->toBe(['calendar', 'contacts']);
});

it('porada tutéž nabídku, která čeká z rozhovoru, nezdvojí', function () {
    ($this->offer)();
    WatcherThoughts::cue($this->scene);
    $model = WatcherThoughts::think($this->scene, Reply::withToolCall(OfferAccessTool::NAME, ['access' => 'calendar', 'text' => 'Termíny pak domluvím jen do volna.', 'user_id' => $this->worker], id: 'call_access'));
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[0][0])->toContain(OfferAccessTool::PENDING)
        ->and(($this->cards)())->toHaveCount(1);
});

it('„kalendář ti už nedám“: Bára přístup vypne hned, bez karty, s krokem v deníku a výsledkem jako fakt', function (bool $granted) {
    GrantedAreas::install($granted);
    ($this->grant)('calendar');

    [$said, $error] = ($this->revoke)('calendar');
    $step = CompanyContext::run($this->company->id, fn () => DB::table('assistant_steps')->where('kind', 'did')->sole());

    expect($error)->toBeFalse()
        ->and($said)->toBe(sprintf(RevokeAccessTool::REVOKED, 'ke kalendáři', ' a to, co jsi z něj měla, je smazané'))
        ->and(($this->state)())->toBe('revoked')
        ->and(($this->cards)('approval'))->toBe([])
        ->and(json_decode($step->result, true))->toEqual(['change' => 'access_revoked', 'access' => 'calendar'])
        ->and($step->action_invocation_id)->not->toBeNull();
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('po vypnutí další pokyn nic nevypne a druhý krok nevznikne', function () {
    ($this->grant)('calendar');
    ($this->revoke)('calendar');

    $model = TradesmanTurns::ask($this->scene, 'Kalendář ti už nedám.', [Reply::withToolCall(RevokeAccessTool::NAME, ['said' => 'Kalendář ti už nedám', 'access' => 'calendar'], id: 'call_access'), Reply::withText('Dobře.')]);
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[0][0])->toBe(RevokeAccessTool::NOT_GRANTED)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('assistant_steps')->where('kind', 'did')->count()))->toBe(1);
});

it('bez jeho slov v téhle zprávě se nic nevypne', function () {
    ($this->grant)('calendar');

    [$said, $error] = ($this->say)(RevokeAccessTool::NAME, ['said' => 'už mi nečti kalendář', 'access' => 'calendar'], 'Domluv mu středu.');

    expect($error)->toBeTrue()
        ->and($said)->toBe(HisWordsInTurn::NOT_HIS_WORDS)
        ->and(($this->state)())->toBe('granted');
});

it('slova odjinud než z jeho zpráv tohoto tahu nic nevypnou', function (string $where) {
    $words = 'Kalendář ti už nedám';
    match ($where) {
        // Řekl to dřív, když přístup ještě nebyl; teď přístup je a píše o něčem jiném.
        'dřívější tah' => TradesmanTurns::ask($this->scene, $words.'.', [Reply::withText('Dobře.')]),
        'SMS zákazníka' => Rooms::sms($this->company, '+420602111222', $words.'.'),
        'Bářina odpověď' => TradesmanTurns::ask($this->scene, 'Co mi čteš?', [Reply::withText($words.', napsal jsi minule?')]),
    };
    Turns::drainEvents();
    ($this->grant)('calendar');

    [$said, $error] = ($this->say)(RevokeAccessTool::NAME, ['said' => $words, 'access' => 'calendar'], 'Domluv mu středu.');

    expect($error)->toBeTrue()
        ->and($said)->toBe(HisWordsInTurn::NOT_HIS_WORDS)
        ->and(($this->state)())->toBe('granted');
})->with(['dřívější tah', 'SMS zákazníka', 'Bářina odpověď']);

it('smazání tvrdí výsledek jen u druhu, který data maže (značka ForgetsData)', function (string $access, bool $forgets) {
    ($this->grant)($access);

    [$said, $error] = ($this->revoke)($access);

    expect($error)->toBeFalse()
        ->and(app(AccessKinds::class)->get($access) instanceof ForgetsData)->toBe($forgets)
        ->and($said)->toBe(sprintf(RevokeAccessTool::REVOKED, Lang::get("access_grants.kinds.{$access}.to"), $forgets ? Lang::get("access_grants.kinds.{$access}.forgotten") : ''));
})->with(['kontakty' => ['contacts', true], 'oznámení bez značky' => ['notifications', false]]);

it('„kontakty ti nedám“: smažou se jen otisky z telefonu, ruční označení soukromého čísla zůstane a dál působí', function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    ManualPrivateMarks::mark($this->company->id, $this->worker, '+420602999888');
    ($this->grant)('contacts');

    [$said, $error] = ($this->revoke)('contacts');

    expect($error)->toBeFalse()
        ->and($said)->toBe(sprintf(RevokeAccessTool::REVOKED, 'ke kontaktům', ' a otisky čísel z jeho kontaktů jsou smazané; co ti sám řekl o soukromých číslech, platí dál'))
        ->and(ManualPrivateMarks::left($this->company->id, $this->worker))->toBe(['hashes' => 0, 'marks' => 1])
        ->and(ManualPrivateMarks::screenedBy($this->company->id, $this->worker, '+420602999888'))->toBe('private_contact');
});

it('vypnutí přístupu, který Bára nemá, nic nezmění', function (string $before) {
    if ($before === 'offered') {
        ($this->offer)();
    }

    [$said, $error] = ($this->revoke)('calendar');

    expect($error)->toBeFalse()
        ->and($said)->toBe(RevokeAccessTool::NOT_GRANTED)
        ->and(($this->state)())->toBe($before === 'offered' ? 'offered' : null)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('assistant_steps')->where('kind', 'did')->exists()))->toBeFalse();
})->with(['nic' => ['none'], 'jen nabídnutý' => ['offered']]);

it('kolega neodpoví na kartu nabídky v cizím rozhovoru', function () {
    $colleague = Companies::user();
    Companies::addMember($this->company, $colleague);
    ($this->offer)();

    // Kartu v cizím rozhovoru kolega nevidí: jako by neexistovala.
    expect(fn () => Proposals::answer($this->company, $colleague->id, ($this->cards)()[0]['id'], ['option' => AccessOfferContent::NOT_NOW]))->toThrow(ModelNotFoundException::class);
    Turns::drainEvents();

    expect(($this->state)())->toBe('offered');
});

it('přístup firmy vypne kterýkoli člen, přístup telefonu jen jeho držitel', function () {
    $colleague = Companies::user();
    Companies::addMember($this->company, $colleague);
    ($this->grant)('calendar');
    ($this->grant)('call_forwarding');
    $scene = new Appointments($this->company, $colleague->id, $this->scene->customerId, $this->scene->jobId);
    $revoke = function (string $access) use ($scene): array {
        $model = TradesmanTurns::ask($scene, 'Tohle ti už nedám.', [Reply::withToolCall(RevokeAccessTool::NAME, ['said' => 'Tohle ti už nedám', 'access' => $access], id: 'call_access'), Reply::withText('Dobře.')]);
        Turns::drainEvents();

        return ReplyTurns::results($model)[0];
    };

    [$calendar] = $revoke('calendar');
    [$forwarding, $error] = $revoke('call_forwarding');

    expect($calendar)->toBe(RevokeAccessTool::NOT_GRANTED)
        ->and($error)->toBeFalse()
        ->and($forwarding)->toBe(sprintf(RevokeAccessTool::REVOKED, 'k přesměrování hovorů', ''))
        ->and(($this->state)('call_forwarding'))->toBe('revoked')
        ->and(($this->state)())->toBe('granted');
});

it('složka porady nese chybějící přístupy po členech, bez uděleného a bez odmítnutého v klidu', function () {
    ($this->grant)('notifications');
    CompanyActions::run($this->company, new OfferAccess('contacts', $this->worker), actor: Actor::assistant($this->company->id));
    ($this->offer)('calendar');
    ($this->answer)(($this->cards)()[0]['id'], ['option' => AccessOfferContent::NOT_NOW]);

    expect(($this->missing)())->toBe([
        ['access' => 'contacts', 'state' => 'offered', 'since' => '2026-11-09T09:00:00Z', 'user_id' => $this->worker],
        ['access' => 'call_forwarding', 'state' => 'none'],
    ]);

    test()->travelTo(Appointments::at('2026-11-24 10:00'));

    expect(array_column(($this->missing)(), 'access'))->toBe(['calendar', 'contacts', 'call_forwarding']);
});

it('porada nabídne přístup členovi ze složky: karta je v jeho rozhovoru', function () {
    WatcherThoughts::cue($this->scene);
    $model = WatcherThoughts::think($this->scene, Reply::withToolCall(OfferAccessTool::NAME, ['access' => 'calendar', 'text' => 'Termíny pak domluvím jen do volna.', 'user_id' => $this->worker], id: 'call_access'));
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(($this->cards)()[0]['subject'])->toBe([ConversationSubject::NAME, $this->worker])
        ->and(($this->state)())->toBe('offered');
});

it('porada bez člena nebo s uživatelem cizí firmy nic nenabídne', function (string $who) {
    $userId = match ($who) {
        'cizí' => Appointments::scene(Companies::create('Novák instalace'), '777999888')->workerId,
        'neznámý' => (string) Str::uuid7(),
        default => null,
    };
    Turns::drainEvents();
    if ($userId !== null) {
        BlindFake::knows($userId, 'uživatel mimo složku: model ho poslat nemá, test ověřuje, že ho akce odmítne');
    }
    WatcherThoughts::cue($this->scene);
    $model = WatcherThoughts::think($this->scene, Reply::withToolCall(OfferAccessTool::NAME, ['access' => 'calendar', 'text' => 'Kalendář?', 'user_id' => $userId], id: 'call_access'));
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(($this->cards)())->toBe([])
        ->and(($this->state)())->toBeNull();
})->with(['bez user_id' => ['žádný'], 'cizí firma' => ['cizí'], 'neznámý uživatel' => ['neznámý']]);

it('v rozhovoru řemeslníka nabídka kolegovi nevznikne', function () {
    $colleague = Companies::user();
    Companies::addMember($this->company, $colleague);
    BlindFake::knows($colleague->id, 'kolega mimo rozhovor: test ověřuje, že ho nástroj odmítne');

    [$said, $error] = ($this->say)(OfferAccessTool::NAME, ['access' => 'calendar', 'text' => 'Kalendář?', 'user_id' => $colleague->id]);

    expect($error)->toBeTrue()
        ->and($said)->toContain(OfferAccessTool::NO_MEMBER)
        ->and(($this->cards)())->toBe([])
        ->and(($this->state)())->toBeNull();
});

it('zákazník a hovor nástroje nemají, vypnutí přístupu jen v rozhovoru s řemeslníkem', function () {
    expect(app(OfferAccessTool::class)->modes())->toBe([AssistantMode::Tradesman, AssistantMode::Watcher])
        ->and(app(RevokeAccessTool::class)->modes())->toBe([AssistantMode::Tradesman]);
});

it('tah řemeslníka nese stav přístupů a jestli je smí nabídnout, z téže definice jako složka', function () {
    ($this->grant)('contacts');
    ($this->offer)('calendar');
    ($this->answer)(($this->cards)()[0]['id'], ['option' => AccessOfferContent::NOT_NOW]);
    ($this->offer)('notifications');

    $prompt = TradesmanTurns::ask($this->scene, 'Domluv mu středu.', [Reply::withText('Dobře.')])->prompts()[0];
    $line = strtok(strstr($prompt->system, '{"known_so_far":') ?: '', "\n");
    $access = json_decode((string) $line, true, flags: JSON_THROW_ON_ERROR)['access'];
    $offerable = array_keys(array_filter($access, fn (array $grant): bool => $grant['can_offer']));

    expect($access)->toBe([
        'notifications' => ['state' => 'offered', 'can_offer' => false],
        'calendar' => ['state' => 'declined', 'can_offer' => false],
        'contacts' => ['state' => 'granted', 'can_offer' => false, 'note' => 'kontakty zatím nečteš'],
        'call_forwarding' => ['state' => 'none', 'can_offer' => true],
    ])
        // Složka nese i čekající nabídku (`since`), nabídnout znovu ale nejde.
        ->and($offerable)->toBe(array_column(array_filter(($this->missing)(), fn (array $item): bool => $item['state'] !== 'offered'), 'access'))
        ->and(mb_strlen((string) json_encode($access, JSON_UNESCAPED_UNICODE)))->toBeLessThanOrEqual(300);
    test()->travel(AccessGrants::SNOOZE_DAYS + 1)->days();
    $later = TradesmanTurns::ask($this->scene, 'A teď?', [Reply::withText('Dobře.')])->prompts()[0];

    expect($later->system)->toContain('"calendar":{"state":"declined","can_offer":true}');
});

it('zákazník a hovor stav přístupů nedostanou', function (AssistantMode $mode) {
    Turns::registerTestModules();
    if ($mode === AssistantMode::Phone) {
        PhoneTestMode::register();
    }
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    ($this->grant)('calendar');
    $room = ReplyTurns::room($this->company);
    $model = FakeModel::swap([ReplyTurns::call('Dobrý den, kde se oprava bude dělat?'), ReplyTurns::checkPasses()]);

    // Jak tah dopadne, tu nehraje roli: hlídá se jen, co model dostal v prvním volání.
    rescue(fn () => Turns::run($this->company, $room, $mode), report: false);

    expect($model->prompts()[0]->system)->not->toBe('')
        ->and($model->prompts()[0]->system)->not->toContain('"can_offer"');
})->with(['zákazník' => [AssistantMode::Customer], 'hovor' => [AssistantMode::Phone]]);

it('přístupy druhé firmy ve složce nejsou', function () {
    $other = Appointments::scene(Companies::create('Novák instalace'), '777999888');
    CompanyActions::run($other->company, new GrantAccess('call_forwarding'), actor: Actor::tradesman($other->company->id, $other->workerId));

    expect(array_column(($this->missing)(), 'user_id'))->each->toBe($this->worker)
        ->and(array_column(($this->missing)(), 'access'))->toContain('call_forwarding');
});

it('každý druh přístupu má text „k …“ a co Bára uvidí, co se smazalo jen druh, který data maže', function () {
    foreach (app(AccessKinds::class)->all() as $kind) {
        /** @var AccessKind $kind */
        expect(Lang::has("access_grants.kinds.{$kind->name()}.to"))->toBeTrue()
            ->and(Lang::has("access_grants.kinds.{$kind->name()}.forgotten"))->toBe($kind instanceof ForgetsData)
            ->and(AccessOfferContent::sees($kind->name()))->not->toBe('');
    }
});
