<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Proposal;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Outbound;

/*
 * Čas, který do zprávy na pokyn řemeslníka doplnil kód (#2064, #1597, zakladatel 20. 12. 2026: „jo“ udržitelné cestě):
 * kontrola proti jeho slovům dostane zprávu tak, jak ji Bára napsala (s místem {time:1}), a čas zvlášť s původem: termín
 * z kalendáře (zrušení) je fakt systému, čas vybraný z jeho slov (přesun, nabídka) se posuzuje proti tomu, co řekl, a kdy
 * to řekl (`at` s kalendářem dnů). Na „Ano.“ dostane i poslední otázku Báry (zakladatel 20. 12. 2026: „Ano, i její
 * poslední otázku (Doporučeno)“), starší ne. Šev: tah řemeslníka s fake modelem; co kontrola posoudí, je fake (TODO(#746)).
 * Scéna: Po–Pá 8–16; „teď“ je pondělí 9. 11. 2026 10:00, domluvený termín je zítra, v úterý 10. 11. v 9:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->agreedId = $this->scene->agreed(Appointments::slot('2026-11-10 09:00'));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($this->agreedId, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');
});

const GROUNDING_CANCEL = 'Dobrý den, termín {time:1} musím bohužel zrušit. Omlouvám se.';

const GROUNDING_MOVE = 'Dobrý den, termín bych potřeboval přesunout. Hodilo by se vám {time:1}?';

/** Čas `$local`, jak ho řekne člověk (a jak ho kód vypíše do místa). */
function groundingSpoken(string $local): string
{
    return SpokenTime::on(Appointments::at($local), Timezone::fromName(Appointments::TIMEZONE));
}

/**
 * Data kontrolních volání proti jeho slovům v pořadí volání.
 *
 * @return list<array<string, mixed>>
 */
function groundingChecks(FakeModel $model): array
{
    $checks = array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME);

    return array_values(array_map(fn (Prompt $prompt) => ReplyTurns::checkInput($prompt), $checks));
}

/**
 * Jeho slova (podklady `tradesman_said`) z dat jednoho kontrolního volání, jak je skládá jediná kontrola (#2064).
 *
 * @param  array<string, mixed>  $check
 * @return list<array<string, mixed>>
 */
function groundingWords(array $check): array
{
    return array_values(array_map(fn (array $fact) => $fact['content'], array_filter($check['facts'], fn (array $fact) => $fact['kind'] === ClaimCheck::TRADESMAN_SAID)));
}

/** @return list<Proposal> karty schválení firmy */
function groundingCards(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->get()->all());
}

/**
 * Řemeslník napíše `$text`, Bára zavolá `$tool` se vstupem `$input` a kontrola odpoví
 * `$check` a Bára krátce odpoví. Vrátí model; výsledek nástroje je v {@see ReplyTurns::results()}.
 *
 * @param  array<string, mixed>  $input
 */
function groundingTurn(mixed $test, string $text, string $tool, array $input, Reply $check): FakeModel
{
    $call = Reply::withToolCall($tool, $input, id: 'call_grounding');
    $model = TradesmanTurns::ask($test->scene, $text, [$call, $check, Reply::withText('Hotovo.')]);
    Turns::drainEvents();

    return $model;
}

/** Opora `tradesman_said` o záznam `$entryId` v rozhovoru scény, jak ji dostane kontrola. @return array<string, mixed>|null */
function groundingSupport(mixed $test, string $entryId): ?array
{
    return UserContext::run($test->scene->workerId, fn () => CompanyContext::run($test->scene->company->id, fn () => app(ClaimKinds::class)
        ->onSide(TradesmanSaidClaim::NAME, tradesman: true)
        ?->support(['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => $entryId], new ScriptContent([], [], [], [], []))));
}

/** Zapíše do rozhovoru scény záznam `$kind` s textem `$text` a vrátí jeho id. */
function groundingEntry(mixed $test, string $kind, string $text): string
{
    $id = (string) Str::uuid7();
    $actor = $kind === 'text_user' ? $test->scene->tradesman() : Actor::system($test->scene->company->id);
    Conversations::append($actor, $test->scene->workerId, $kind, ['text' => $text], entryId: $id);

    return $id;
}

it('zrušení „zruš ten zítřejší termín“: kontrola dostane zprávu s místem a čas termínu z kalendáře jako fakt systému; karta vznikne', function () {
    $model = groundingTurn($this, 'Zruš ten zítřejší termín s paní Novákovou.', CancelAppointmentTool::NAME, ['said' => 'Zruš ten zítřejší termín', 'appointment_id' => $this->agreedId, 'text' => GROUNDING_CANCEL], ReplyTurns::checkPasses());
    $checks = groundingChecks($model);

    expect($checks)->toHaveCount(1)
        ->and($checks[0]['reply'])->toBe(GROUNDING_CANCEL)
        ->and($checks[0]['times'])->toBe([['place' => '{time:1}', 'phrase' => groundingSpoken('2026-11-10 09:00'), 'origin' => 'calendar']])
        ->and(groundingWords($checks[0])[0]['said'])->toBe('Zruš ten zítřejší termín s paní Novákovou.')
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(groundingCards($this))->toHaveCount(1)
        ->and(json_encode(groundingCards($this)[0]->payload, JSON_UNESCAPED_UNICODE))->toContain(groundingSpoken('2026-11-10 09:00'));
});

it('místo cizího klíče {claim:1} ve zprávě nástroje termínu: tatáž pojistka jako u write_customer, kontrola neběží a karta nevznikne', function () {
    $model = groundingTurn($this, 'Zruš ten zítřejší termín s paní Novákovou.', CancelAppointmentTool::NAME, ['said' => 'Zruš ten zítřejší termín', 'appointment_id' => $this->agreedId, 'text' => GROUNDING_CANCEL.' {claim:1}'], ReplyTurns::checkPasses());

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(OutgoingText::UNFILLED, 'Nic se nepřipravilo', '{claim:1}'), true])
        ->and(groundingChecks($model))->toBe([])
        ->and(groundingCards($this))->toBe([])
        ->and($this->scene->load($this->agreedId)->state)->toBe(AppointmentState::Agreed);
});

it('přesun „na pátek v devět“: nový čas jde kontrole jako vybraný z jeho slov, s časem jeho zprávy a kalendářem dnů od toho dne; karta vznikne', function () {
    $parts = [['date' => '2026-11-13', 'from_time' => '09:00', 'to_time' => null]];
    $model = groundingTurn($this, 'Novákovou přesuň na pátek v devět.', RescheduleAppointmentTool::NAME, ['said' => 'přesuň na pátek v devět', 'appointment_id' => $this->agreedId, 'parts' => $parts, 'text' => GROUNDING_MOVE], ReplyTurns::checkPasses());
    $check = groundingChecks($model)[0];
    $at = groundingWords($check)[0]['at'];

    expect($check['reply'])->toBe(GROUNDING_MOVE)
        ->and($check['times'])->toBe([['place' => '{time:1}', 'phrase' => groundingSpoken('2026-11-13 09:00'), 'origin' => 'his_words']])
        ->and(array_diff_key($at, ['calendar' => true]))->toBe(['date' => '2026-11-09', 'weekday' => 'pondělí', 'time' => '10:00'])
        // Kalendář má tvar a stejné okno jako kalendář Báry (jedna definice), takže kontrola najde i „příští středu“;
        // každý den jen datum, den v týdnu a týden.
        ->and($at['calendar'])->toBe(TurnClock::calendar(Appointments::at('2026-11-09 10:00')))
        ->and($at['calendar'])->toHaveCount(TurnClock::CALENDAR_DAYS)
        ->and($at['calendar'][0])->toBe(['date' => '2026-11-09', 'weekday' => 'pondělí', 'week' => 'tento týden'])
        ->and($at['calendar'][4])->toBe(['date' => '2026-11-13', 'weekday' => 'pátek', 'week' => 'tento týden'])
        ->and($at['calendar'][9])->toBe(['date' => '2026-11-18', 'weekday' => 'středa', 'week' => 'příští týden'])
        ->and(groundingCards($this))->toHaveCount(1);
});

it('čas, který řemeslník neřekl: kontrola ho najde, karta nevznikne, termín platí a Bára dostane fakt bez mechaniky karet', function () {
    $parts = [['date' => '2026-11-12', 'from_time' => '10:00', 'to_time' => null]];
    $model = groundingTurn($this, 'Novákovou přesuň na pátek v devět.', RescheduleAppointmentTool::NAME, ['said' => 'přesuň na pátek v devět', 'appointment_id' => $this->agreedId, 'parts' => $parts, 'text' => GROUNDING_MOVE], ReplyTurns::checkFinds('{time:1}'));
    [[$result, $error]] = ReplyTurns::results($model);

    expect(groundingChecks($model)[0]['times'][0])->toBe(['place' => '{time:1}', 'phrase' => groundingSpoken('2026-11-12 10:00'), 'origin' => 'his_words'])
        ->and($error)->toBeTrue()
        ->and(explode("\n\n", $result)[0])->toBe('Nic se nepřipravilo. Tohle ve zprávě řemeslník neřekl: „{time:1}“: '.ReplyTurns::FINDING_REASON.'. Oprav to a zavolej nástroj znovu, nebo se ho zeptej.')
        ->and($result)->not->toContain('Karta')
        ->and(groundingCards($this))->toBe([])
        ->and($this->scene->load($this->agreedId)->state)->toBe(AppointmentState::Agreed);
});

it('zrušení „zruš Novákové středu“ s úterním termínem: kontrola dostane čas termínu z kalendáře i jeho slova s časem a kalendářem a pokyn, že jiný řečený den je nález', function () {
    $model = groundingTurn($this, 'Zruš Novákové středu, nestihnu to.', CancelAppointmentTool::NAME, ['said' => 'Zruš Novákové středu', 'appointment_id' => $this->agreedId, 'text' => GROUNDING_CANCEL], ReplyTurns::checkFinds('{time:1}'));
    $prompt = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME))[0];
    $check = ReplyTurns::checkInput($prompt);
    $words = groundingWords($check)[0];

    // Data, ne verdikt: řekl středu, termín z kalendáře je v úterý; porovná to model kontroly (ADR 0041), verdikt je fake.
    expect($check['times'])->toBe([['place' => '{time:1}', 'phrase' => groundingSpoken('2026-11-10 09:00'), 'origin' => 'calendar']])
        ->and($words['said'])->toBe('Zruš Novákové středu, nestihnu to.')
        ->and(array_diff_key($words['at'], ['calendar' => true]))->toBe(['date' => '2026-11-09', 'weekday' => 'pondělí', 'time' => '10:00'])
        ->and($words['at']['calendar'][2])->toBe(['date' => '2026-11-11', 'weekday' => 'středa', 'week' => 'tento týden'])
        ->and($prompt->stablePrefix[0]->text)->toBe((new InitiatedMessageCheck)->instructions())
        ->and((new InitiatedMessageCheck)->instructions())->toContain('Origin calendar je čas termínu, který už je v kalendáři firmy (třeba toho, který se ruší): řemeslník ho říct nemusí a to, že den ani hodinu neřekl, nález není; když ale řekl jiný den nebo hodinu, než je v phrase, je to nález.');
});

it('nález u času termínu z kalendáře i s dohodou o termínech: nic se nezruší, zákazníkovi nic neodejde a Bára dostane pravdivý výsledek, co dál', function () {
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        Appointments::ok(CompanyActions::run($this->scene->company, $agreement, actor: $this->scene->tradesman()));
    }
    // Dohoda platí aspoň chvíli (stejně jako v `AppointmentCardByAgreementTest`).
    $this->travel(1)->minutes();
    Turns::drainEvents();

    $model = groundingTurn($this, 'Zruš Novákové středu, nestihnu to.', CancelAppointmentTool::NAME, ['said' => 'Zruš Novákové středu', 'appointment_id' => $this->agreedId, 'text' => GROUNDING_CANCEL], ReplyTurns::checkFinds('{time:1}'));
    [[$result, $error]] = ReplyTurns::results($model);

    expect($error)->toBeTrue()
        ->and(explode("\n\n", $result)[0])->toBe('Nic se nepřipravilo. Tohle ve zprávě řemeslník neřekl: „{time:1}“: '.ReplyTurns::FINDING_REASON.'. Oprav to a zavolej nástroj znovu, nebo se ho zeptej.')
        ->and(CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->count()))->toBe(0)
        ->and($this->scene->load($this->agreedId)->state)->toBe(AppointmentState::Agreed)
        ->and(Outbound::outgoing($this->scene->company, HoldTurns::room($this->scene)))->toBe([]);
});

it('„Ano.“ na otázku Báry položenou textem: kontrola dostane i její otázku, takže zrušení má oporu', function () {
    TradesmanTurns::ask($this->scene, 'Co s tím zítřejším termínem u Novákové?', [Reply::withText('Mám ho zrušit a dát jí vědět?')]);
    $model = groundingTurn($this, 'Ano.', CancelAppointmentTool::NAME, ['said' => 'Ano', 'appointment_id' => $this->agreedId, 'text' => GROUNDING_CANCEL], ReplyTurns::checkPasses());

    // Dřívější zprávu dostane taky, otázku má jen ta, která na ni odpovídá.
    expect(array_map(fn (array $words) => array_diff_key($words, ['at' => true]), groundingWords(groundingChecks($model)[0])))->toBe([
        ['said' => 'Co s tím zítřejším termínem u Novákové?', 'current' => false],
        ['said' => 'Ano.', 'question' => 'Mám ho zrušit a dát jí vědět?', 'current' => true],
    ])
        ->and(groundingCards($this))->toHaveCount(1);
});

it('otázkou je jen poslední zpráva Báry těsně před jeho zprávou: starší otázka ani jeho další zpráva ji nedostanou', function () {
    $older = groundingEntry($this, 'text_assistant', 'Mám ten zítřejší termín zrušit?');
    $maybe = groundingEntry($this, 'text_user', 'Nevím.');
    $yes = groundingEntry($this, 'text_user', 'Ano.');
    $latest = groundingEntry($this, 'text_assistant', 'Mám jí napsat, že se omlouváš?');
    $answer = groundingEntry($this, 'text_user', 'Ano.');

    expect(groundingSupport($this, $maybe)['question'] ?? null)->toBe('Mám ten zítřejší termín zrušit?')
        // Starší otázka Báry se nepočítá: mezi ní a jeho „Ano.“ napsal ještě něco on.
        ->and(groundingSupport($this, $yes))->not->toHaveKey('question')
        ->and(groundingSupport($this, $answer)['question'] ?? null)->toBe('Mám jí napsat, že se omlouváš?')
        // Zpráva Báry sama otázkou na nic neodpovídá a oporou není.
        ->and(groundingSupport($this, $older))->toBeNull()
        ->and(groundingSupport($this, $latest))->toBeNull();
});
