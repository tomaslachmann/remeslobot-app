<?php

use App\Domain\AccessGrants\Actions\GrantAccess;
use App\Domain\AccessGrants\Actions\OfferAccess;
use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\OfferAccess\OfferAccessTool;
use App\Domain\Assistant\Tools\ProposeAccessRevoke\ProposeAccessRevokeTool;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Types\Question\Contents\AccessOffer\AccessOfferContent;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Nabídka a vypnutí přístupu přes Báru (#1634, story #82 UC-3 a UC-4) šev tahu s fake modelem nad záznamem přístupů (#77).
 * Kdy přístup nabídnout a který přístup řemeslník větou myslí, je porozumění modelu a měří ho eval (TODO(#1638)); samotné
 * akce a REST z telefonu ověřuje `AccessGrantsTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | Bára v rozhovoru nabídne kalendář | stav „nabídnuto“, karta Povolit / Teď ne v rozhovoru řemeslníka s větou Báry a tím, co uvidí |
 * | „Teď ne“ na kartě | stav „odmítnuto“ s klidem 14 dní; další nabídka téhož přístupu se odmítne, karta nevznikne |
 * | „Povolit“ na kartě | stav se nezmění: udělit přístup smí jen telefon (HTTP, #1635) |
 * | přístup už udělen | věta pro Báru, karta nevznikne |
 * | táž nabídka podruhé, dokud čeká | věta pro Báru, druhá karta nevznikne; jiný přístup dá vlastní kartu |
 * | „kalendář ti už nedám“ | karta „Vypnout přístup ke kalendáři?“ bez podpisu; do souhlasu udělený, po souhlasu „odebráno“ a krok v deníku |
 * | složka porady | chybějící přístupy po členech, bez uděleného a bez odmítnutého v klidu |
 * | porada nabídne přístup členovi ze složky | karta v rozhovoru toho člena |
 * | porada bez `user_id` / s uživatelem cizí firmy | nic se nenabídne |
 * | v rozhovoru řemeslníka `user_id` kolegy | nic se nenabídne: v rozhovoru jen jemu samému |
 * | zákazník a hovor | nástroje nemají; vypnutí přístupu jen v rozhovoru s řemeslníkem |
 * | druhá firma | její přístupy ve složce nejsou |
 * | každý druh přístupu | má text „k …“ a co Bára uvidí |
 */

uses(CleanDatabase::class);

beforeEach(function () {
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

it('nabídka kalendáře: stav nabídnuto a karta Povolit / Teď ne v rozhovoru řemeslníka s větou Báry a tím, co uvidí', function () {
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

it('„Povolit“ na kartě přístup neudělí, udělit ho smí jen telefon', function () {
    ($this->offer)();
    ($this->answer)(($this->cards)()[0]['id'], ['option' => AccessOfferContent::ALLOW]);

    expect(($this->state)())->toBe('offered');
});

it('udělený přístup Bára nenabídne', function () {
    ($this->grant)('calendar');

    [$said] = ($this->offer)();

    expect($said)->toContain(OfferAccessTool::GRANTED)
        ->and(($this->cards)())->toBe([])
        ->and(($this->state)())->toBe('granted');
});

it('táž nabídka podruhé kartu nezdvojí, jiný přístup dá vlastní kartu', function () {
    ($this->offer)();
    [$again] = ($this->offer)();
    ($this->offer)('contacts');

    expect($again)->toContain(OfferAccessTool::PENDING)
        ->and(array_map(fn (array $card) => $card['payload']['access'], ($this->cards)()))->toBe(['calendar', 'contacts']);
});

it('„kalendář ti už nedám“: karta bez podpisu, do souhlasu přístup trvá, po souhlasu odebráno s krokem v deníku', function (bool $granted) {
    GrantedAreas::install($granted);
    ($this->grant)('calendar');

    [$said, $error] = ($this->say)(ProposeAccessRevokeTool::NAME, ['access' => 'calendar'], 'Kalendář ti už nedám.');
    [$card] = ($this->cards)('approval');
    $before = ($this->state)();
    ($this->answer)($card['id'], ['decision' => 'approve']);

    expect($error)->toBeFalse()
        ->and($card['payload']['text'])->toBe('Vypnout přístup ke kalendáři? Smaže se i to, co se z něj už načetlo.')
        ->and($card['signed'])->toBeFalse()
        ->and($card['subject'])->toBe([ConversationSubject::NAME, $this->worker])
        ->and($before)->toBe('granted')
        ->and(($this->state)())->toBe('revoked')
        ->and(($this->cards)('approval')[0]['outcome'])->toBe(SettlementOutcome::Approved->value)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('assistant_steps')->where('proposal_id', $card['id'])->whereNotNull('result')->exists()))->toBeTrue();
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('složka porady nese chybějící přístupy po členech, bez uděleného a bez odmítnutého v klidu', function () {
    ($this->grant)('notifications');
    CompanyActions::run($this->company, new OfferAccess('contacts', $this->worker), actor: Actor::assistant($this->company->id));
    ($this->offer)('calendar');
    ($this->answer)(($this->cards)()[0]['id'], ['option' => AccessOfferContent::NOT_NOW]);

    expect(($this->missing)())->toBe([
        ['access' => 'contacts', 'state' => 'offered', 'user_id' => $this->worker],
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
        ->and(app(ProposeAccessRevokeTool::class)->modes())->toBe([AssistantMode::Tradesman]);
});

it('přístupy druhé firmy ve složce nejsou', function () {
    $other = Appointments::scene(Companies::create('Novák instalace'), '777999888');
    CompanyActions::run($other->company, new GrantAccess('call_forwarding'), actor: Actor::tradesman($other->company->id, $other->workerId));

    expect(array_column(($this->missing)(), 'user_id'))->each->toBe($this->worker)
        ->and(array_column(($this->missing)(), 'access'))->toContain('call_forwarding');
});

it('každý druh přístupu má text „k …“ a co Bára uvidí', function () {
    foreach (app(AccessKinds::class)->all() as $kind) {
        /** @var AccessKind $kind */
        expect(Lang::has("access_grants.kinds.{$kind->name()}.to"))->toBeTrue()
            ->and(AccessOfferContent::sees($kind->name()))->not->toBe('');
    }
});
