<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\Observations\DeclinedOffers\DeclinedOffers;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\ProposeRule\Learning\LearningOffer;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventCause;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Events\ProposalWithdrawn;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Proposals\Types\Question\Contents\Learning\LearningContent;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;
use Tests\TestCase;

/*
 * Nabídka z pozorování (#1214, kritéria v komentáři #1214, návrh #1207 §2.4–2.7): `propose_rule` s důkazem dá kartu
 * `learning` s volbou rozsahu; dohoda vznikne až po volbě řemeslníka. Šev tahu s fake modelem.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | rozhovor, důkaz z jedné odpovědi (`answer`, 1 karta), dva rozsahy | karta `learning`: věta, co se změní, rozsahy s popiskem, „Ne“, důkaz; žádná dohoda |
 * | řemeslník vybere rozsah | dohoda na něm, původ `proposal`, odkaz na kartu, potvrdil on |
 * | vzor (`pattern`) se dvěma různými kartami (třetí je opakování) | chyba, nic se nenavrhne; se třemi karta |
 * | adresa neplatná, cizí firmy, neexistující, neznámého druhu; karta čekající, odpovězená bez doběhnutého vyřízení, stažená Bárou | stejná chyba, nic se nenavrhne |
 * | řemeslník vybere rozsah | v jeho rozhovoru je jeho zpráva s popiskem rozsahu, ne kód |
 * | myšlení (Hlídač) s důkazem | karta `learning` |
 * | myšlení bez důkazu | chyba, nic se nenavrhne (karta z věty jen v rozhovoru) |
 * | s důkazem o cenách nebo slevách | `NO_PRICE_RULES`, nic |
 * | bez `basis`, bez `change`, bez rozsahů, rozsah dvakrát, nahrazení se dvěma rozsahy | chyba, nic |
 * | tah spadne po položení karty, mezitím začne platit tón firmy | obnovený tah vrátí čekající kartu, návrh znovu neskládá |
 * | „Ne“ na kartě druhu s pevným cílem (tón) | do měsíce tatáž nabídka skončí chybou a žádná karta nevznikne; nový rozsah projde; po měsíci projde |
 * | „Ne“ na volné dohodě | nabídka projde (kód ji nečte), odmítnutí vidí model ve složce `declined_offers` i po 14 dnech |
 * | tón, na firmě už platí | výpis platné dohody; se `supersedes` karta, která řekne, kterou dohodu nahradí; po volbě nahradí |
 *
 * „Ne“ a vlastní slova na kartě testuje LearningContentTest. Režim zákazníka nástroj nemá (ToolCatalogTest). Že si Bára všimne dobře, měří eval (TODO(#746)).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

const LEARNED = 'Malování neděláme, jen podlahy.';

const LEARNED_CHANGE = 'Příště zákazníkům řeknu, že maluješ jen po svých podlahách.';

/**
 * `$count` otázek v rozhovoru s řemeslníkem firmy jako adresy důkazu (bez zprávy zákazníka, ať se nespustí jeho tah).
 * Důkazem je jen karta vyřízená člověkem, proto na ně řemeslník odpoví a vyřízení doběhne (`settled`). Jinak:
 * `pending` je nechá čekat, `answered` odpoví bez doběhnutí vyřízení, `withdrawn` je stáhne Bára a `customer` je po
 * Báře stáhne ještě zákazník přes odkaz ({@see learningCustomerWithdrawal()}). S `$room` jsou karty o té místnosti zákazníka
 * (tak je vidí Hlídač v `settled_cards`), jinak v rozhovoru řemeslníka.
 */
function learningEvidence(Company $company, int $count, ?string $userId = null, string $state = 'settled', ?string $room = null): array
{
    $userId ??= Proposals::tradesman($company);
    $subject = $room === null ? ['id' => $userId, 'type' => 'conversation'] : ['id' => $room, 'type' => 'room'];
    $cards = array_map(fn () => Proposals::id(Proposals::raise($company, 'question', ['kind' => 'text', 'text' => 'Malujete i stěny?'], $subject['id'], subjectType: $subject['type'])), range(1, $count));
    Turns::drainEvents();
    foreach ($cards as $card) {
        match ($state) {
            'settled', 'answered' => Proposals::answer($company, $userId, $card, ['text' => 'Stěny ne, jen podlahy.']),
            'withdrawn', 'customer' => app(DomainProposals::class)->withdraw(Actor::assistant($company->id), $card, (string) Str::uuid7()),
            default => null,
        };
    }
    if ($state !== 'answered') {
        Turns::drainEvents();
    }
    if ($state === 'customer') {
        array_map(fn (string $card) => learningCustomerWithdrawal($company, $card), $cards);
    }

    return array_map(fn (string $card) => "proposals/{$card}", $cards);
}

/**
 * Stažení karty zákazníkem přes odkaz: dnes ho žádný příkaz nezapíše (stahuje jen Bára, kód a řemeslník), proto je to
 * událost `proposal.withdrawn` s aktérem `customer_link` přímo v logu (zápis jako v akci, RLS), se stejným příkazem jako
 * předchozí stažení.
 */
function learningCustomerWithdrawal(Company $company, string $card): void
{
    CompanyContext::run($company->id, fn () => DB::transaction(function () use ($company, $card) {
        $withdrawal = DB::table('domain_events')->where('aggregate_id', $card)->where('type', 'proposal.withdrawn')->sole();
        DB::select("select set_config('app.in_action', ?, true)", [$company->id]);
        app(EventLog::class)->append(new EventCause($company->id, ActorKind::CustomerLink->value, (string) Str::uuid7(), $withdrawal->causation_id), ProposalWithdrawn::class, $card, json_decode($withdrawal->payload, true));
    }));
}

/** Zákazník scény jako rozsah nabídky: ID z přípravy testu, které slepý fake smí poslat (důvod v `knows`). */
function learningCustomer(Appointments $scene): string
{
    BlindFake::knows($scene->customerId, 'zákazník scény z přípravy testu; v rozhovoru ho Bára najde přes search_records, test ten krok vynechává');

    return $scene->customerId;
}

/** Vstup nabídky z jedné odpovědi pro celou firmu a zákazníka scény, přebitý `$input` (`null` pole vynechá). */
function learningInput(Appointments $scene, array $input = []): array
{
    return array_filter([
        'kind' => 'free', 'sentence' => LEARNED, 'about_price_or_discount' => false, 'basis' => 'answer', 'change' => LEARNED_CHANGE,
        // Vlastní důkaz ze vstupu nechá stát: výchozí by doběhnutím vyřízení vyřídil i ten.
        'evidence' => array_key_exists('evidence', $input) ? null : learningEvidence($scene->company, 1, $scene->workerId),
        'scopes' => array_key_exists('scopes', $input) ? null : [['scope' => 'company'], ['scope' => 'person', 'scope_id' => learningCustomer($scene)]],
        ...$input,
    ], fn (mixed $value) => $value !== null);
}

/**
 * V rozhovoru s řemeslníkem Bára zavolá `propose_rule` s `$input` (nebo se vstupem, který odvozený fake složí z promptu);
 * vrátí výsledek pro model `[text, chyba]`.
 *
 * @param  array<string, mixed>|Closure(Prompt): array<string, mixed>  $input
 */
function learningOffer(Appointments $scene, array|Closure $input): array
{
    $call = $input instanceof Closure ? fn (Prompt $prompt) => Reply::withToolCall(ProposeRuleTool::NAME, $input($prompt), id: 'call_learning') : Reply::withToolCall(ProposeRuleTool::NAME, $input, id: 'call_learning');
    $model = TradesmanTurns::ask($scene, 'Malování neděláme.', [$call, Reply::withText('Potvrď to na kartě.')]);
    // Výsledek z tahu nabídky: doběhnutí vyřízení karet důkazu může spustit další tah.
    [$text, $error] = ReplyTurns::results($model)[0];
    Turns::drainEvents();

    return [explode("\n\nV tomto tahu", $text)[0], $error];
}

/** @return list<array{id: string, subject: string, status: string, payload: array<string, mixed>}> */
function learningCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->>'kind' = ?", [LearningContent::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'subject' => "{$card->subject_type}:{$card->subject_id}", 'status' => $card->status, 'payload' => json_decode($card->payload, true)])->all());
}

function learningAnswer(Appointments $scene, array $answer): string
{
    $card = learningCards($scene->company)[0]['id'];
    Proposals::answer($scene->company, $scene->workerId, $card, $answer);
    Turns::drainEvents();

    return $card;
}

it('nabídka z jedné odpovědi: karta s větou, co se změní, rozsahy, „Ne“ a důkazem; bez volby žádná dohoda', function () {
    $input = learningInput($this->scene);
    $result = learningOffer($this->scene, $input);
    [$card] = learningCards($this->scene->company);
    $content = app(QuestionContents::class)->of($card['payload'], 'invalid_payload');

    expect($result)->toBe([LearningOffer::ASKED, false])
        ->and($card['subject'])->toBe("conversation:{$this->scene->workerId}")
        ->and($card['status'])->toBe('pending')
        ->and($card['payload'])->toEqual([
            'kind' => LearningContent::NAME, 'change' => LEARNED_CHANGE, 'rule_kind' => 'free', 'sentence' => LEARNED,
            'scopes' => [['scope_type' => 'company', 'label' => 'celá firma'], ['scope_type' => 'person', 'scope_id' => $this->scene->customerId, 'label' => $card['payload']['scopes'][1]['label']]],
            'evidence' => $input['evidence'],
        ])
        ->and($card['payload']['scopes'][1]['label'])->not->toBe('')
        ->and($content->options($card['payload']))->toBe(['company', 'person', LearningContent::DISCARD])
        ->and($content->spokenQuestion($card['payload']))->toBe(LEARNED_CHANGE.' Mám si to pamatovat pro příště?')
        ->and(Rules::count($this->scene->company))->toBe(0);
});

it('po volbě rozsahu vznikne dohoda na něm s původem proposal a odkazem na kartu, potvrdil ji řemeslník', function () {
    learningOffer($this->scene, learningInput($this->scene));
    $label = learningCards($this->scene->company)[0]['payload']['scopes'][1]['label'];
    $card = learningAnswer($this->scene, ['option' => 'person']);
    $rule = CompanyContext::run($this->scene->company->id, fn () => (array) DB::table('rule_versions')->sole());

    expect($rule)->toMatchArray([
        'kind' => 'free', 'scope_type' => 'person', 'scope_id' => $this->scene->customerId, 'canonical_sentence' => LEARNED,
        'origin' => 'proposal', 'origin_ref' => $card, 'confirmed_by' => $this->scene->workerId,
    ])
        ->and(TradesmanTurns::entries($this->scene))->toContain(['proposal_outcome', ['starts_turn' => true]])
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(ProposalWording::class)->answer(Proposals::load($this->scene->company, $card))))->toBe($label);
});

it('vzor potřebuje tři různé záznamy: opakovaná adresa se nepočítá', function () {
    [$first, $second, $third] = learningEvidence($this->scene->company, 3, $this->scene->workerId);
    $few = learningOffer($this->scene, learningInput($this->scene, ['basis' => 'pattern', 'evidence' => [$first, $second, strtoupper($second)]]));

    expect($few)->toBe([sprintf(LearningOffer::TOO_FEW, 'pattern', 3, 2), true])
        ->and(learningCards($this->scene->company))->toBe([]);

    expect(learningOffer($this->scene, learningInput($this->scene, ['basis' => 'pattern', 'evidence' => [$first, $second, $third]])))->toBe([LearningOffer::ASKED, false])
        ->and(learningCards($this->scene->company))->toHaveCount(1);
});

it('neplatná, cizí, neexistující a neznámá adresa i karta, kterou nevyřídil člověk, skončí stejně: nic se nenavrhne', function (Closure $address) {
    $evidence = $address($this->scene);
    BlindFake::knows(Str::after($evidence, '/'), 'test chyby: adresa důkazu, kterou nástroj má odmítnout; test ji posílá schválně');

    expect(learningOffer($this->scene, learningInput($this->scene, ['evidence' => [$evidence]])))->toBe([sprintf(LearningOffer::UNKNOWN_EVIDENCE, $evidence), true])
        ->and(learningCards($this->scene->company))->toBe([]);
})->with([
    'neplatná' => [fn () => 'proposals/123'],
    'cizí firmy' => [fn () => learningEvidence(Companies::create('Cizí podlahy'), 1)[0]],
    'neexistující' => [fn () => 'proposals/'.Str::uuid7()],
    'neznámý druh' => [fn (Appointments $scene) => "people/{$scene->customerId}"],
    'čekající karta' => [fn (Appointments $scene) => learningEvidence($scene->company, 1, $scene->workerId, 'pending')[0]],
    'odpověď, jejíž vyřízení nedoběhlo' => [fn (Appointments $scene) => learningEvidence($scene->company, 1, $scene->workerId, 'answered')[0]],
    'kartu stáhla Bára' => [fn (Appointments $scene) => learningEvidence($scene->company, 1, $scene->workerId, 'withdrawn')[0]],
    'kartu stáhl zákazník přes odkaz, ne člen firmy' => [fn (Appointments $scene) => learningEvidence($scene->company, 1, $scene->workerId, 'customer')[0]],
]);

it('s důkazem platí hranice z věty: ceny a slevy dohodou nejsou', function () {
    expect(learningOffer($this->scene, learningInput($this->scene, ['about_price_or_discount' => true])))->toBe([ProposeRuleTool::NO_PRICE_RULES, true])
        ->and(learningCards($this->scene->company))->toBe([]);
});

it('nabídka potřebuje basis, větu, co se změní, a rozsahy různých typů; nahradit jde jen s jedním rozsahem', function (array $input, string $error) {
    BlindFake::knows('0193a0f2-0000-7000-8000-000000000000', 'test chyby: vymyšlená dohoda k nahrazení; nabídku se dvěma rozsahy nástroj odmítne dřív, než ji hledá');
    expect(learningOffer($this->scene, learningInput($this->scene, $input)))->toBe([$error, true])
        ->and(learningCards($this->scene->company))->toBe([]);
})->with([
    'bez basis' => [['basis' => null], LearningOffer::ASK_BASIS],
    'bez změny' => [['change' => ' '], LearningOffer::ASK_CHANGE],
    'bez rozsahů' => [['scopes' => []], LearningOffer::ASK_SCOPES],
    'rozsah dvakrát' => [['scopes' => [['scope' => 'company'], ['scope' => 'company']]], LearningOffer::ASK_SCOPES],
    'nahrazení se dvěma rozsahy' => [['supersedes' => '0193a0f2-0000-7000-8000-000000000000'], LearningOffer::ONE_SCOPE_TO_REPLACE],
]);

// Odvozený fake: id platného tónu vezme Bára v další zprávě z výpisu v paměti nástrojů.
it('tón z oprav: platný tón firmy Bára nejdřív uvidí; se supersedes ho karta po volbě nahradí', function () {
    $old = Rules::id(Rules::agree($this->scene->company, 'tone', 'company', null, 'Zákazníkům tykej.'));
    $input = learningInput($this->scene, ['kind' => 'tone', 'sentence' => 'Zákazníkům vykej.', 'scopes' => [['scope' => 'company']]]);
    [$listing, $error] = learningOffer($this->scene, $input);

    expect($listing)->toContain($old)->toEndWith(ProposeRuleTool::SAME_SCOPE_SINGLE)
        ->and($error)->toBeFalse()
        ->and(learningCards($this->scene->company))->toBe([]);

    // Důkaz i id platného tónu má Bára v další zprávě z dřívějšího volání v paměti nástrojů (vstup a výpis).
    $again = function (Prompt $prompt) use ($input): array {
        $earlier = ToolMemories::remembered($prompt, ProposeRuleTool::NAME);

        return [...$input, 'evidence' => $earlier['input']['evidence'], 'supersedes' => Rules::listed($earlier['result'])[0]];
    };

    expect(learningOffer($this->scene, $again))->toBe([LearningOffer::ASKED, false])
        ->and(learningCards($this->scene->company)[0]['payload'])->toMatchArray(['replaces' => ['rule_id' => $old, 'sentence' => 'Zákazníkům tykej.']]);
    learningAnswer($this->scene, ['option' => 'company']);

    expect(Rules::inEffect($this->scene->company, 'tone', Rules::customer($this->scene->customerId))?->sentence)->toBe('Zákazníkům vykej.')
        ->and(Rules::version($this->scene->company, $old)->valid_until)->not->toBeNull();
});

it('obnovený tah po pádu před výsledkem nástroje vrátí položenou kartu a návrh znovu neskládá', function () {
    $input = learningInput($this->scene, ['kind' => 'tone', 'sentence' => 'Zákazníkům vykej.', 'scopes' => [['scope' => 'company']]]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    $model = FakeModel::swap([Reply::withToolCall(ProposeRuleTool::NAME, $input, id: 'call_learning'), Reply::withText('Potvrď to na kartě.')]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Zákazníkům vykej.']);

    expect(fn () => TradesmanTurns::run($this->scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Rules::agree($this->scene->company, 'tone', 'company', null, 'Zákazníkům tykej.');
    TradesmanTurns::run($this->scene);
    Turns::drainEvents();
    [$text, $error] = ReplyTurns::results($model)[0];

    expect([explode("\n\nV tomto tahu", $text)[0], $error])->toBe([ProposeDecision::PENDING, false])
        ->and(learningCards($this->scene->company))->toHaveCount(1);
});

/** Myslící tah nad místností zákazníka, ve kterém Hlídač zavolá `propose_rule` a pak mlčí; vrátí výsledek `[text, chyba]`. */
function learningInThinking(Company $company, string $room, array $input): array
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(ProposeRuleTool::NAME, $input, id: 'call_learning'), ReplyTurns::silent()]);
    Turns::run($company, $room, AssistantMode::Watcher);
    [$text, $error] = ReplyTurns::results($model)[0];

    return [explode("\n\nV tomto tahu", $text)[0], $error];
}

it('Hlídač nabídne v myšlení jen s důkazem: s ním karta learning, bez něj nic', function () {
    $room = (string) Rooms::sms($this->scene->company, '+420777555444', 'Malujete i stěny?')->roomId;
    // Hlídač vidí karty místnosti, o které přemýšlí (`settled_cards`), ne karty rozhovoru řemeslníka: důkaz patří k místnosti.
    $evidence = learningEvidence($this->scene->company, 1, $this->scene->workerId, room: $room);
    $input = [...learningInput($this->scene, ['evidence' => $evidence]), 'scopes' => [['scope' => 'company']]];
    [$without, $error] = learningInThinking($this->scene->company, $room, [...array_diff_key($input, ['evidence' => true, 'scopes' => true]), 'scope' => 'company']);

    expect([$without, $error])->toBe([ProposeRuleTool::EVIDENCE_IN_THINKING, true])
        ->and(learningCards($this->scene->company))->toBe([]);

    [$with, $error] = learningInThinking($this->scene->company, $room, $input);
    [$card] = learningCards($this->scene->company);

    expect([$with, $error])->toBe([LearningOffer::ASKED, false])
        ->and($card['subject'])->toBe("room:{$room}")
        ->and(Rules::count($this->scene->company))->toBe(0);
});

/**
 * Posune „teď“ testu i začátek tahů ({@see TimeTravel}): hodiny databáze s testem necestují, a tah založený časem databáze
 * by kartu důkazu, která vznikla v posunutém čase aplikace, v rozhovoru neviděl.
 */
function learningTravel(TestCase $test, CarbonInterface $at): void
{
    TimeTravel::to($test, $at->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i:s'));
}

/**
 * Důkaz pro nabídku po „Ne“ na kartě `learning`, oznámený slepému fake: adresu takové karty prompt řemeslníka v těchto
 * testech nenese (nález v #1675, produkční kód se tu nemění). Testy hlídají odmítnutí a lhůtu, ne původ důkazu.
 */
function learningDeclineEvidence(Appointments $scene): array
{
    $evidence = learningEvidence($scene->company, 1, $scene->workerId);
    BlindFake::knows(Str::after($evidence[0], '/'), 'nález #1675: karta důkazu po „Ne“ na kartě learning v promptu řemeslníka není; test hlídá odmítnutí, ne původ důkazu');

    return $evidence;
}

/** Nabídka tónu na `$scopes` v rozhovoru řemeslníka (s důkazem `$evidence`, jinak výchozím); vrátí vstup a výsledek nabídky. */
function learningToneOffer(Appointments $scene, array $scopes, ?array $evidence = null): array
{
    $input = learningInput($scene, ['kind' => 'tone', 'sentence' => 'Zákazníkům vykej.', 'scopes' => $scopes, ...($evidence === null ? [] : ['evidence' => $evidence])]);

    return [$input, learningOffer($scene, $input)];
}

it('„Ne“ na kartě s pevným cílem (tón): do měsíce se tatáž nabídka nezopakuje, nový rozsah i uplynulý měsíc ji pustí', function () {
    [$input, $first] = learningToneOffer($this->scene, [['scope' => 'company']], learningDeclineEvidence($this->scene));
    learningAnswer($this->scene, ['option' => 'discard']);
    $ref = 'proposals/'.learningCards($this->scene->company)[0]['id'];

    expect($first)->toBe([LearningOffer::ASKED, false])
        ->and(Rules::count($this->scene->company))->toBe(0);

    learningTravel($this, now()->addDays(20));
    $again = learningOffer($this->scene, [...$input, 'evidence' => learningDeclineEvidence($this->scene)]);

    expect($again)->toBe([sprintf(LearningOffer::DECLINED, $ref), true])
        ->and(learningCards($this->scene->company))->toHaveCount(1);

    $person = [...$input, 'evidence' => learningDeclineEvidence($this->scene), 'scopes' => [['scope' => 'person', 'scope_id' => learningCustomer($this->scene)]]];
    expect(learningOffer($this->scene, $person))->toBe([LearningOffer::ASKED, false])
        ->and(learningCards($this->scene->company))->toHaveCount(2);

    // Karta s jiným rozsahem čekala se stejným zněním; po volbě rozsahu (ne „Ne“) už nic nečeká.
    Proposals::answer($this->scene->company, $this->scene->workerId, learningCards($this->scene->company)[1]['id'], ['option' => 'person']);
    Turns::drainEvents();
    learningTravel($this, now()->addDays(15));

    expect(learningOffer($this->scene, [...$input, 'evidence' => learningDeclineEvidence($this->scene)]))->toBe([LearningOffer::ASKED, false])
        ->and(learningCards($this->scene->company))->toHaveCount(3);
});

it('„Ne“ na volné dohodě kód nezastaví, odmítnutí je ve složce měsíc, i když je starší než složka', function () {
    learningOffer($this->scene, learningInput($this->scene));
    learningAnswer($this->scene, ['option' => 'discard']);
    $ref = 'proposals/'.learningCards($this->scene->company)[0]['id'];
    learningTravel($this, now()->addDays(20));

    $rows = Dossiers::of($this->scene->company, CueSubject::COMPANY, $this->scene->company->id)['observations'][DeclinedOffers::NAME] ?? [];

    expect(learningOffer($this->scene, learningInput($this->scene, ['evidence' => learningDeclineEvidence($this->scene)])))->toBe([LearningOffer::ASKED, false])
        ->and($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['ref' => $ref, 'change' => LEARNED_CHANGE, 'rule_kind' => 'free', 'scopes' => ['company', 'person'], 'result' => 'declined']);

    learningTravel($this, now()->addDays(12));

    expect(Dossiers::of($this->scene->company, CueSubject::COMPANY, $this->scene->company->id)['observations'])->not->toHaveKey(DeclinedOffers::NAME);
});

it('nabídka se dvěma cíli, z nichž je odmítnutý jen jeden, projde; opačná nabídka na odmítnutém rozsahu ne', function () {
    [$input] = learningToneOffer($this->scene, [['scope' => 'company']]);
    // Důkaz druhé nabídky vznikne před „Ne“: karta pak předchází vstupům dalšího tahu, Bára ji vidí v historii rozhovoru.
    $evidence = learningEvidence($this->scene->company, 1, $this->scene->workerId);
    learningAnswer($this->scene, ['option' => 'discard']);
    $both = [...$input, 'evidence' => $evidence, 'scopes' => [['scope' => 'company'], ['scope' => 'person', 'scope_id' => learningCustomer($this->scene)]]];

    expect(learningOffer($this->scene, $both))->toBe([LearningOffer::ASKED, false])
        ->and(learningCards($this->scene->company))->toHaveCount(2);

    $opposite = [...$input, 'sentence' => 'Zákazníkům tykej.', 'evidence' => learningEvidence($this->scene->company, 1, $this->scene->workerId), 'scopes' => [['scope' => 'company']]];

    [$text, $error] = learningOffer($this->scene, $opposite);

    expect($error)->toBeTrue()
        ->and($text)->toStartWith('Nic se nenavrhlo: tohle ti řemeslník')
        ->and(learningCards($this->scene->company))->toHaveCount(2);
});

it('lhůta je kalendářní měsíc, ne 30 dní: vyřízení 31. 1. platí ještě 28. 2., 1. 3. už ne', function () {
    TimeTravel::to($this, '2027-01-31 10:00');
    [$input] = learningToneOffer($this->scene, [['scope' => 'company']], learningDeclineEvidence($this->scene));
    learningAnswer($this->scene, ['option' => 'discard']);
    $again = fn () => learningOffer($this->scene, [...$input, 'evidence' => learningDeclineEvidence($this->scene)]);

    TimeTravel::to($this, '2027-02-28 10:00');
    expect($again()[1])->toBeTrue();

    TimeTravel::to($this, '2027-03-01 10:00');
    expect($again())->toBe([LearningOffer::ASKED, false]);
});
