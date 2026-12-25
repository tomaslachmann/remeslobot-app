<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Facts\TradesmanWords;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Sources\Cue\CueSource;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\TextQuestion\OneCardPerTopic;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Question\Contents\AppointmentTime\TimeContent;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Rules;

/*
 * Slova řemeslníka z vyřízené karty jako podklad kontroly vlastního textu z myšlení (#1281 A3; zakladatel
 * 21. 11. 2026: „Předá to sama (Recommended)“), šev 3 s fake modelem a konzumenty podnětů, šev 1 jako záznam odchozí
 * zprávy. Hlídač se nad místností zeptal, řemeslník odpověděl a odpověď probudila myšlení (#1178):
 *
 * | Situace | Výsledek |
 * |---|---|
 * | myšlení po odpovědi řemeslníka předá jeho slova zákazníkovi | kontrola dostane podklad `tradesman_words` se slovy, otázkou a časem odpovědi; zpráva odejde bez další karty i bez oznámení (slova zná) |
 * | totéž, když u zákazníka platí dohoda o zprávách „zeptej se“ | zpráva odejde: dohoda drží jen to, co Bára zahajuje sama, tohle je jeho pokyn (#2023 B1) |
 * | řemeslník odpoví večer a myšlení běží až ráno | podklad nese den a čas odpovědi v pásmu firmy, ne čas zamyšlení; tutéž hodnotu má model ve složce |
 * | otázka s příkazem, který po odpovědi neprošel (`failed`), slova na kartě má | myšlení se probudí, podklad `tradesman_words` se nedá |
 * | otázka Hlídače z dřívějšího zamyšlení u řemeslníka pořád čeká | podklad `tradesman_question` s jejím zněním: „zeptala jsem se, ozvu se“ má oporu; otázku z tahu zákazníka podklad nenese |
 * | otázka položená v témž zamyšlení a další z dřívějška | každá v podkladech jednou |
 * | tah se zeptá k tématu, ke kterému karta z dřívějška čeká (odkaz místo nové karty) | karta je v podkladech jednou |
 * | karta myšlení, kterou tah nesmí nahradit (založená nad jiným místem) | podklad nese `question` (znění pro člověka), žádné možnosti |
 * | otázka myšlení v místnosti spojené s místností tahu | je v podkladu taky |
 * | texty pro model (popis nástroje, instrukce kontroly) | říkají, že zpráva může odejít později; nález je jen holý relativní den bez dne v týdnu i data |
 * | karta s časem (`appointment_time`) zodpovězená vlastními slovy | `question` v podkladu je znění pro člověka (`plainQuestion`), bez „confirm“ a ID termínu |
 * | řemeslník ťukl na možnost z karty | podklad nese možnost i otázku, na kterou odpovídal |
 * | kontrola najde, co řemeslník neřekl | nic neodejde |
 * | další zamyšlení z jiného podnětu po téže odpovědi | podklad `tradesman_words` dostane taky, s časem odpovědi; zpráva odejde (#1989: slova smí Bára zopakovat kdykoli) |
 * | zamyšlení z běžného podnětu, žádná odpověď | podklad `tradesman_words` kontrola nedostane |
 * | řemeslník zrušil jinou kartu (vyřízení bez odpovědi) | myšlení se probudí, ale podklad `tradesman_words` kontrola nedostane |
 *
 * Konzumenti vidí jen commitnuté události, proto čistá databáze. „Teď“ je pondělí 9. 11. 2026 10:00 na hodinách PHP
 * i databáze (čas odpovědi na kartu je z hodin databáze).
 */

uses(CleanDatabase::class);

const RELAYED = 'Pan Hájek přijede ve čtvrtek dopoledne.';

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    Outbound::at('2026-11-09 10:00');
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
    $this->company = Companies::create('Hájek podlahy');
    // Výchozí dohoda nové firmy: zprávy, které Bára zahajuje sama, smí (#2023).
    Rules::messagesDefault($this->company);
    $this->room = ReplyTurns::room($this->company);
    $this->tradesman = Proposals::tradesman($this->company);
    // Otázka z myšlení nad místností: jen její odpověď myšlení probudí (#1178).
    $turn = Turns::finished($this->company, AssistantMode::Watcher, $this->room);
    $this->question = Proposals::id(Proposals::send($this->company, Proposals::make('question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 've čtvrtek dopoledne']], $this->room, turnId: $turn)));
    Turns::drainEvents();
});

/** Myslící tah nad místností z čekajících podnětů; odpovědi modelu v pořadí volání (tah, kontrola…). @param list<Reply> $replies */
function relayThought(Company $company, string $room, array $replies): FakeModel
{
    $model = FakeModel::swap($replies);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

function relayCall(string $text = RELAYED): Reply
{
    return Reply::withToolCall(WriteCustomerTool::NAME, ['text' => $text, 'topic' => 'messages'], id: 'call_write');
}

/** Podklady `tradesman_words`, které dostalo první kontrolní volání zahajované zprávy. @return list<array<string, mixed>> */
function relayedWords(FakeModel $model): array
{
    return checkFactsOf($model, ClaimCheck::TRADESMAN_WORDS);
}

/** Podklady druhu `$kind`, které dostalo první kontrolní volání zahajované zprávy. @return list<array<string, mixed>> */
function checkFactsOf(FakeModel $model, string $kind): array
{
    $checks = ReplyTurns::checkCalls($model, InitiatedMessageCheck::NAME);
    expect($checks)->not->toBe([]);

    return array_column(array_values(array_filter(ReplyTurns::checkInput($checks[0])['facts'], fn (array $fact) => $fact['kind'] === $kind)), 'content');
}

/** Běžný podnět nad místností, který s kartou nesouvisí. */
function plainCue(Company $company, string $room): void
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
}

it('myšlení po odpovědi řemeslníka předá jeho slova zákazníkovi: opora jsou jeho slova a další karta nevznikne', function () {
    expect(Proposals::answer($this->company, $this->tradesman, $this->question, ['text' => 'Přijedu ve čtvrtek dopoledne.'])->ok())->toBeTrue();
    Turns::drainEvents();

    $model = relayThought($this->company, $this->room, [relayCall(), ReplyTurns::checkPasses()]);

    expect(relayedWords($model))->toBe([['said' => 'Přijedu ve čtvrtek dopoledne.', 'question' => 'Kdy můžeš k Novákům?', 'answered' => ['date' => '2026-11-09', 'weekday' => 'pondělí', 'time' => '10:00']]])
        // Komu zpráva jde, dostane kontrola i od myšlení (#1819).
        ->and(array_column(checkFactsOf($model, ClaimCheck::RECIPIENT), ClaimCheck::ROLE))->toBe([ClaimCheck::ROLE_CUSTOMER])
        ->and(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::$sent[0]['message']->initiatedBy)->toBe(InitiatedBy::Assistant)
        ->and(array_column(Turns::outbound($this->company, $this->room), 'body')[0])->toEndWith(RELAYED)
        ->and(array_map(fn ($card) => $card->id, Outbound::proposals($this->company)))->toBe([$this->question]);

    // Text ze 21:00 „přijedu zítra“ odešel až druhý den po tichých hodinách (živé ověření #1350); jazyk kód nečte,
    // pravidlo je jen v textech pro model.
    $turn = array_find($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN);
    $write = collect($turn->tools)->sole('name', WriteCustomerTool::NAME);
    $check = collect(ReplyTurns::checkCalls($model, InitiatedMessageCheck::NAME))->sole();

    expect(ReplyTurns::checkInstructions($check))
        ->toContain('večer a v noci čeká do rána')
        ->toContain('stačí den v týdnu nebo datum, jedno z nich')
        ->toContain('Nález je jen holý den řečený vůči dnešku (dnes, zítra, pozítří, včera), u kterého není den v týdnu ani datum')
        ->toContain('Relativní slovo vedle dne v týdnu nebo data nález není')
        ->and($write->description)
        ->toContain('nepiš „dnes“ ani „zítra“: den jmenuj dnem v týdnu nebo datem');
});

it('dohoda o zprávách „zeptej se“: po odpovědi řemeslníka na kartu jeho slova zákazníkovi odejdou a oznámení nevznikne (#2023)', function () {
    $person = Outbound::roomPerson($this->company, $this->room);
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $person, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));
    expect(Proposals::answer($this->company, $this->tradesman, $this->question, ['text' => 'Napiš mu, že přijedu ve čtvrtek dopoledne.'])->ok())->toBeTrue();
    Turns::drainEvents();

    relayThought($this->company, $this->room, [relayCall(), ReplyTurns::checkPasses()]);

    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(array_column(Turns::outbound($this->company, $this->room), 'body')[0])->toEndWith(RELAYED)
        ->and(array_map(fn ($card) => $card->id, Outbound::proposals($this->company)))->toBe([$this->question]);
});

it('řemeslník ťukl na možnost z karty: podklad nese možnost i otázku, na kterou odpovídal', function () {
    expect(Proposals::answer($this->company, $this->tradesman, $this->question, ['option' => 've čtvrtek dopoledne'])->ok())->toBeTrue();
    Turns::drainEvents();

    $model = relayThought($this->company, $this->room, [relayCall(), ReplyTurns::checkPasses()]);

    expect(relayedWords($model))->toBe([['said' => 've čtvrtek dopoledne', 'question' => 'Kdy můžeš k Novákům?', 'answered' => ['date' => '2026-11-09', 'weekday' => 'pondělí', 'time' => '10:00']]])
        ->and(RecordingOutbound::$sent)->toHaveCount(1);
});

it('kontrola najde, co řemeslník neřekl: nic neodejde', function () {
    expect(Proposals::answer($this->company, $this->tradesman, $this->question, ['text' => 'Přijedu ve čtvrtek dopoledne.'])->ok())->toBeTrue();
    Turns::drainEvents();

    $model = relayThought($this->company, $this->room, [relayCall('Pan Hájek přijede ve čtvrtek dopoledne a udělá to za 5 000 Kč.'), ReplyTurns::checkFinds('udělá to za 5 000 Kč'), ReplyTurns::repeatWouldPass(ReplyTurns::silent())]);

    expect(relayedWords($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith('Zpráva neodešla, tohle v ní nemá oporu: „udělá to za 5 000 Kč“')
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('cena s oporou pod tématem messages: nález, že téma nesedí, je o penězích, takže zpráva neodejde, i kdyby ho opakování nenašlo (#2381)', function () {
    expect(Proposals::answer($this->company, $this->tradesman, $this->question, ['text' => 'Přijedu ve čtvrtek dopoledne za 5 000 Kč.'])->ok())->toBeTrue();
    Turns::drainEvents();
    $verdict = Reply::withText(json_encode(['checked' => [ReplyTurns::finding('udělá to za 5 000 Kč', 'oblast nesedí: zpráva je i o penězích')]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

    relayThought($this->company, $this->room, [relayCall('Pan Hájek přijede ve čtvrtek dopoledne a udělá to za 5 000 Kč.'), $verdict, ReplyTurns::repeatWouldPass(ReplyTurns::silent())]);

    expect(RecordingOutbound::$sent)->toBe([]);
});

it('podklad platí i v dalším zamyšlení z jiného podnětu po téže odpovědi, s časem odpovědi (#1989)', function () {
    expect(Proposals::answer($this->company, $this->tradesman, $this->question, ['text' => 'Přijedu ve čtvrtek dopoledne.'])->ok())->toBeTrue();
    Turns::drainEvents();
    relayThought($this->company, $this->room, [ReplyTurns::silent()]);
    Turns::startAt(Outbound::at('2026-11-09 12:00'));
    plainCue($this->company, $this->room);

    $model = relayThought($this->company, $this->room, [relayCall(), ReplyTurns::checkPasses()]);

    expect(relayedWords($model))->toBe([['said' => 'Přijedu ve čtvrtek dopoledne.', 'question' => 'Kdy můžeš k Novákům?', 'answered' => ['date' => '2026-11-09', 'weekday' => 'pondělí', 'time' => '10:00']]])
        ->and(RecordingOutbound::$sent)->toHaveCount(1);
});

it('zamyšlení bez odpovědi řemeslníka podklad jeho slov nemá', function (bool $withdrawn) {
    if ($withdrawn) {
        Proposals::registerTestModules();
        Proposals::cancelledByTradesman($this->company, $this->room);
        Turns::drainEvents();
    } else {
        plainCue($this->company, $this->room);
    }

    $model = relayThought($this->company, $this->room, [relayCall(), ReplyTurns::checkFinds(RELAYED), ReplyTurns::silent()]);

    expect(relayedWords($model))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
})->with(['běžný podnět' => false, 'řemeslník zrušil jinou kartu' => true]);

it('řemeslník odpoví večer a myšlení běží až ráno: podklad nese den a čas odpovědi v pásmu firmy', function () {
    Outbound::at('2026-11-09 21:00');
    expect(Proposals::answer($this->company, $this->tradesman, $this->question, ['text' => 'Přijedu zítra v osm.'])->ok())->toBeTrue();
    Turns::drainEvents();
    Turns::startAt(Outbound::at('2026-11-10 08:30'));

    $model = relayThought($this->company, $this->room, [relayCall('Pan Hájek přijede v úterý 10. listopadu v osm.'), ReplyTurns::checkPasses()]);

    $answered = ['date' => '2026-11-09', 'weekday' => 'pondělí', 'time' => '21:00'];
    $turnPrompt = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))[0];
    expect(relayedWords($model))->toBe([['said' => 'Přijedu zítra v osm.', 'question' => 'Kdy můžeš k Novákům?', 'answered' => $answered]])
        // Tutéž hodnotu má model ve složce u odpovědi, jinak by „zítra“ převedl podle chvíle zamyšlení.
        ->and($turnPrompt->system)->toContain('"answered":'.json_encode($answered, JSON_UNESCAPED_UNICODE))
        ->and(RecordingOutbound::$sent)->toHaveCount(1);
});

it('otázka s příkazem, který po odpovědi neprošel: slova na kartě zůstala, ale podklad se nedá', function () {
    // Poznámka od zákazníka z místnosti bez člověka: „Zapamatovat“ nemá ke komu zapsat, karta skončí `failed`.
    $room = (string) Rooms::hiddenCall($this->company, 'call-1')->roomId;
    $note = Proposals::id(Proposals::raise($this->company, 'question', ['kind' => 'customer_note', 'text' => 'Zvoňte dvakrát, máme psa.'], $room));
    Turns::drainEvents();
    expect(Proposals::answer($this->company, $this->tradesman, $note, ['option' => 'remember'])->ok())->toBeTrue();
    Turns::drainEvents();

    relayThought($this->company, $room, [ReplyTurns::silent()]);
    $card = Proposals::load($this->company, $note);
    $facts = CompanyContext::run($this->company->id, function () use ($room): array {
        $turn = TurnRecord::query()->where('subject_id', $room)->where('mode', AssistantMode::Watcher)->sole()->turn();

        return [AssistantCue::query()->where('turn_id', $turn->id)->count(), app(CueSource::class)->checkFacts($turn)];
    });

    expect($card->outcome)->toBe(SettlementOutcome::Failed)
        ->and($card->answerWords())->toBe('remember')
        ->and($facts)->toBe([1, []]);
});

it('otázka v podkladu je znění pro člověka: u karty s časem bez pokynů pro Báru a bez ID termínu', function () {
    $appointment = '0190a0a0-0000-7000-8000-000000000001';
    $payload = ['kind' => TimeContent::NAME, 'appointment_id' => $appointment, 'version' => 1, 'parts' => [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']], 'held_parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]];
    $card = Proposals::id(Proposals::send($this->company, Proposals::make('question', $payload, $this->room)));
    expect(Proposals::answer($this->company, $this->tradesman, $card, ['text' => 'Radši ve čtvrtek v deset.'])->ok())->toBeTrue();

    $words = CompanyContext::run($this->company->id, fn () => app(TradesmanWords::class)->of(Proposals::load($this->company, $card)));
    $plain = (new TimeContent)->plainQuestion($payload);

    expect($plain)->not->toBeNull()
        ->and($words['content'] ?? null)->toBe(['said' => 'Radši ve čtvrtek v deset.', 'question' => $plain])
        ->and($plain)->not->toContain('confirm')->not->toContain($appointment);
});

it('otázka Hlídače z dřívějšího zamyšlení pořád čeká: kontrola dostane, že se Bára zeptala a na co; otázku z tahu zákazníka ne', function () {
    $customerTurn = Turns::finished($this->company, AssistantMode::Customer, $this->room);
    Proposals::send($this->company, Proposals::make('question', ['kind' => 'text', 'text' => 'Bereš i obklady?', 'options' => ['ano', 'ne']], $this->room, turnId: $customerTurn));
    plainCue($this->company, $this->room);

    $model = relayThought($this->company, $this->room, [relayCall('Zeptala jsem se pana Hájka a ozvu se vám.'), ReplyTurns::checkPasses()]);

    $asked = checkFactsOf($model, ClaimCheck::TRADESMAN_QUESTION);
    // Stejný tvar a klíče jako u otázky z téhož tahu; čas založení karty v pásmu firmy, možnosti karty ne.
    expect($asked)->toBe([['id' => $this->question, 'created_at' => '2026-11-09T10:00:00+01:00', 'text' => 'Kdy můžeš k Novákům?']])
        ->and(RecordingOutbound::$sent)->toHaveCount(1);
});

it('otázka položená v témž zamyšlení a další z dřívějška: každá je v podkladech jednou', function () {
    plainCue($this->company, $this->room);

    $model = relayThought($this->company, $this->room, [
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám Novákovi slíbit čtvrtek?'], id: 'call_ask'),
        relayCall('Zeptala jsem se pana Hájka a ozvu se vám.'), ReplyTurns::checkPasses(),
    ]);

    $asked = checkFactsOf($model, ClaimCheck::TRADESMAN_QUESTION);
    expect($asked)->toHaveCount(2)
        ->and(array_unique(array_column($asked, 'id')))->toHaveCount(2)
        ->and(array_column($asked, 'text'))->toEqualCanonicalizing(['Mám Novákovi slíbit čtvrtek?', 'Kdy můžeš k Novákům?']);
});

it('otázka k tématu, ke kterému karta z dřívějška už čeká: tah na ni odkáže a v podkladech je jednou', function () {
    plainCue($this->company, $this->room);
    relayThought($this->company, $this->room, [
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'discount', 'question' => 'Mám Novákovi dát slevu deset procent?'], id: 'call_ask'),
        Reply::withText('Zeptala jsem se.'),
    ]);
    $discount = array_values(array_filter(Outbound::proposals($this->company), fn ($card) => ($card->payload['topic_kind'] ?? null) === 'discount'))[0]->id;
    Outbound::at('2026-11-09 12:00');
    plainCue($this->company, $this->room);

    $model = relayThought($this->company, $this->room, [
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'discount', 'question' => 'Dáme Novákovi tu slevu?'], id: 'call_again'),
        relayCall('Zeptala jsem se pana Hájka a ozvu se vám.'), ReplyTurns::checkPasses(),
    ]);

    $ids = array_column(checkFactsOf($model, ClaimCheck::TRADESMAN_QUESTION), 'id');
    expect(ReplyTurns::results($model)[0][0])->toStartWith(Str::before(OneCardPerTopic::ALREADY_DECIDING, '%s'))
        ->and($ids)->toEqualCanonicalizing([$this->question, $discount])
        ->and(array_filter(Outbound::proposals($this->company), fn ($card) => ($card->payload['topic_kind'] ?? null) === 'discount'))->toHaveCount(1);
});

it('karta myšlení, kterou tah nesmí nahradit, nese v podkladu znění pro člověka a žádné možnosti', function () {
    // Myšlení nad jiným místem založilo kartu k téhle místnosti: text karty tah nevidí (není „replaceable“),
    // znění dá obsah karty (`question`); možnosti by mohly podepřít cenu nebo termín, proto v podkladu nejsou.
    $elsewhere = Turns::finished($this->company, AssistantMode::Watcher, (string) Rooms::hiddenCall($this->company, 'call-9')->roomId);
    $card = Proposals::id(Proposals::send($this->company, Proposals::make('question', ['kind' => 'text', 'text' => 'Bereš i obklady?', 'options' => ['ano, za 500 Kč', 'ne']], $this->room, turnId: $elsewhere)));
    plainCue($this->company, $this->room);

    $model = relayThought($this->company, $this->room, [relayCall('Zeptala jsem se pana Hájka a ozvu se vám.'), ReplyTurns::checkPasses()]);

    $asked = array_column(checkFactsOf($model, ClaimCheck::TRADESMAN_QUESTION), null, 'id');
    expect(array_keys($asked))->toEqualCanonicalizing([$this->question, $card])
        ->and($asked[$card])->toBe(['id' => $card, 'created_at' => '2026-11-09T10:00:00+01:00', 'question' => 'Bereš i obklady?'])
        ->and($asked[$this->question])->toHaveKey('text')->not->toHaveKey('question');
});

it('otázka myšlení čekající v místnosti spojené s místností tahu je v podkladu taky', function () {
    $joined = (string) Rooms::hiddenCall($this->company, 'call-7')->roomId;
    $card = Proposals::id(Proposals::send($this->company, Proposals::make('question', ['kind' => 'text', 'text' => 'Mám mu zavolat zpátky?'], $joined, turnId: Turns::finished($this->company, AssistantMode::Watcher, $joined))));
    DB::connection(Connections::OWNER)->table('rooms')->where('id', $joined)->update(['assigned_room_id' => $this->room]);
    plainCue($this->company, $this->room);

    $model = relayThought($this->company, $this->room, [relayCall('Zeptala jsem se pana Hájka a ozvu se vám.'), ReplyTurns::checkPasses()]);

    expect(array_column(checkFactsOf($model, ClaimCheck::TRADESMAN_QUESTION), 'id'))->toEqualCanonicalizing([$this->question, $card]);
});
