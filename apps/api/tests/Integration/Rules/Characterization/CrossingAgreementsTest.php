<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\AgreementReasons\AgreementReasons;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\WriteCustomer\CardNote\OwnTextCardNote;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2536, epik #2533; scénáře 12, 13 a 34 přílohy ADR 0051): čtyři dohody naráz
 * a vlastní zpráva o nabídce z myšlení nad zakázkou. Dvojice dohod drží `WatcherOwnTextAgreementsTest`
 * a `AutonomyAgreementsTest` (úroveň), zákaz na zakázce `NeverInitiateJobScopeTest`.
 *
 * Dohody: zprávy vlastními slovy „sama“ bez oznámení (firma), peníze „zeptej se“ (firma), Novákovi nabídky připomínej
 * „sama“ s oznámením (člověk) a u scénáře 12 zákaz psát na jeho zakázce. Sloupec „Dnes“ je stav před etapou 2, kdy ticho
 * nesla úroveň `alone` a oznámení úroveň `do_and_tell`; od etapy 2 (#2537) ho nese dohoda o komunikaci (`notify`).
 *
 * | Scénář | Dnes | Cíl | Etapa |
 * |---|---|---|---|
 * | 12: se zákazem na zakázce | nic neodejde, Bára dostane větu zákazu a k ní všechny čtyři dohody; kontrola neběží, karta nevznikne (do etapy 2 jen větu zákazu) | `deny`; důvody jmenují všechny čtyři dohody (HOTOVO) | 2 (#2537) |
 * | 13: bez zákazu | odejde hned; oznámení ano, protože přísnější z křížících se dohod je Novákova „dej vědět“ | `allow`, `alert` (DRŽÍ) | 2 (#2537) |
 * | 13, Novák „sama“ | odejde bez oznámení (obě křížící se dohody jsou „sama“) | stejně: obě převedené dohody nesou `notify` `log` (DRŽÍ) | 2 (#2537) |
 * | 13, bez Novákovy dohody | karta: v penězích platí firemní „zeptej se“; od etapy 2 ji karta jmenuje jako důvod | `require_approval` (DRŽÍ) | 2 (#2537) |
 * | 34: „u peněz se ptej“, „nabídky připomínej sama“, „o penězích nepiš“ (vše pro celou firmu) | připomenutí neodejde ani na kartu: zákaz drží i povolenou užší oblast, a nikdo to neřekne (#2548) | odeslání stejně (DRŽÍ): na témž rozsahu platí poslední slovo; karta nové dohody řekne, co ukončuje | 2 (#2537) |
 * | 34 mezi rozsahy: firma „o penězích nepiš“, u Nováka „nabídky připomínej sama“ | připomenutí neodejde (mezi druhy vyhrával zákaz) | odejde: přesnější dohoda vyhraje i mezi druhy (HOTOVO, zakladatel 27. 12. 2026: „Přesnější vyhraje i tady“) | 2 (#2537) |
 * | totéž, u Nováka „na nabídky se ptej“ | připomenutí neodejde ani na kartu | karta; po schválení odejde (HOTOVO) | 2 (#2537) |
 * | firma „o penězích nepiš“ a potom firma „nabídky připomínej sama“ | připomenutí neodejde | odejde: užší oblast řečená později (HOTOVO) | 2 (#2537) |
 * | 34 mezi rozsahy, vlastní text o nabídce | neodejde | stejně (DRŽÍ): téma vlastního textu určil model, drží ho každý zákaz (invariant 3) | 2 (#2537) |
 */

uses(CleanDatabase::class);

const CROSSING_TEXT = 'Dobrý den, připomínám nabídku na podlahu. Hodí se vám?';

beforeEach(function () {
    ['company' => $this->company, 'agreed' => $this->agreed, 'novak' => $this->novak, 'room' => $this->room, 'job' => $this->job] = QuoteFollowUps::scene();
    $this->quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    // Zprávy „sama“ bez oznámení a peníze „zeptej se“ pro celou firmu; peníze tím ukončí výchozí „nabídky připomínej sama“.
    // Po převodu (etapa 2, #2537) nese ticho zúžená dohoda o komunikaci, dřív ho nesla úroveň `alone`.
    QuoteFollowUps::agree($this->company, $this->agreed, ['messages' => 'act', 'money' => 'ask']);
    Rules::agreeInitiatedNotify($this->company, 'log', 'messages');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Myšlení nad zakázkou `$job`, ve kterém Bára napíše vlastní text o připomenutí nabídky; `$stopped` = pojistka ho odmítne dřív, než běží kontrola. */
function crossingOwnText(Company $company, string $job, bool $stopped = false): FakeModel
{
    CompanyActions::run($company, new RecordCue('job', $job, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $write = Reply::withToolCall(WriteCustomerTool::NAME, ['text' => CROSSING_TEXT, 'topic' => 'quote_follow_ups'], id: 'call_write');
    $model = FakeModel::swap($stopped ? [$write, ReplyTurns::silent('agreement_forbids')] : [$write, ReplyTurns::checkPasses(), ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($company->id, 'job', $job, AssistantMode::Watcher);

    return $model;
}

/** @return list<string> těla zpráv, které Bára v místnosti zařadila vlastními slovy */
function crossingSent(Company $company, string $room): array
{
    return array_values(array_map(fn ($message) => $message->body, array_filter(Outbound::outgoing($company, $room), fn ($message) => $message->template === null)));
}

// Od etapy 2 (#2537): odmítnutí jmenuje všechny čtyři dohody, které se u zprávy potkaly, ne jen tu, která zastavila.
it('scénář 12: zákaz na zakázce zastaví vlastní zprávu o její nabídce, i když ji ostatní dohody dovolují, a odmítnutí jmenuje všechny čtyři dohody', function () {
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups']));
    Rules::id(Rules::agree($this->company, 'never_initiate', 'job', $this->job, Rules::COMPOSED, ['forbids' => true]));

    $model = crossingOwnText($this->company, $this->job, stopped: true);

    $met = sprintf(AgreementReasons::MET, implode(', ', [
        sprintf(AgreementReasons::ITEM, 'Ve věcech o připomínání odeslaných nabídek zákazníkům jednej sama.', 'Jan Novák, +420 777 123 456'),
        sprintf(AgreementReasons::OVERRULED, 'Ve věcech o vystavení faktur, jejich odeslání zákazníkovi, připomínání nabídek a zprávách o penězích vlastními slovy se nejdřív zeptej.', 'celá firma'),
        sprintf(AgreementReasons::ITEM, 'Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv jednej sama.', 'celá firma'),
    ]));
    expect(ReplyTurns::results($model)[0])->toBe([sprintf(TemplateGuards::AGREEMENT, 'Sama nezahajuj zprávy.').$met, true])
        ->and(crossingSent($this->company, $this->room))->toBe([])
        ->and(QuoteFollowUps::cards($this->company))->toBe([]);
})->group('agreements-kept');

// DRŽÍ i po etapě 2 (#2537): o oznámení dnes rozhoduje přísnější z křížících se úrovní, po převodu `notify`; výsledky stejné.
it('scénář 13: bez zákazu na zakázce rozhodne v penězích Novákova dohoda, se zprávami se kříží a platí přísnější z obou', function (?string $notify, array $sent, array $cards) {
    if ($notify !== null) {
        Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups']));
        Rules::agreeInitiatedNotify($this->company, $notify, 'quote_follow_ups', 'person', $this->novak);
    }

    crossingOwnText($this->company, $this->job);

    expect(crossingSent($this->company, $this->room))->toBe($sent)
        ->and(QuoteFollowUps::cards($this->company))->toBe($cards);
})->with([
    'Novákovi nabídky „sama“ a „dávej vědět“' => ['alert', [CROSSING_TEXT], [['notice', sprintf(TemplateNotice::SENT[0], CROSSING_TEXT)]]],
    'Novákovi nabídky „sama“ a „nedávej vědět“' => ['log', [CROSSING_TEXT], []],
    'Novák bez vlastní dohody: firemní „u peněz se ptej“' => [null, [], [['approval', 'Komu: Jan Novák, +420 777 123 456. Napsala bych takhle. Můžu to poslat?'.sprintf(OwnTextCardNote::ASKED, '„Ve věcech o vystavení faktur, jejich odeslání zákazníkovi, připomínání nabídek a zprávách o penězích vlastními slovy se nejdřív zeptej.“')]]],
])->group('agreements-kept');

// DRŽÍ i po etapě 2 (#2537): zákaz drží i výslovně povolenou užší oblast. Že to řemeslníkovi nikdo neřekne, je chyba #2548.
it('scénář 34: „u peněz se ptej“, potom „nabídky připomínej sama“ a nakonec „o penězích nepiš“: připomenutí neodejde ani na kartu', function (bool $banned, int $sent) {
    Outbound::at('2026-11-23 10:05');
    QuoteFollowUps::agree($this->company, [], ['quote_follow_ups' => 'act']);
    Rules::agreeInitiatedNotify($this->company, 'log', 'quote_follow_ups');
    if ($banned) {
        Outbound::at('2026-11-23 10:10');
        Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']));
    }

    QuoteFollowUps::thought($this->company, $this->job, $this->quote);

    expect(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount($sent)
        ->and(QuoteFollowUps::cards($this->company))->toBe([]);
})->with(['po druhé větě' => [false, 1], 'po třetí větě' => [true, 0]])->group('agreements-kept');

// Od etapy 2 (#2537): přesnější dohoda vyhraje i mezi druhy (zakladatel 27. 12. 2026: „Přesnější vyhraje i tady“). Zákaz pro
// celou firmu u jednoho člověka zruší jeho dohoda o samostatnosti v užší oblasti; šablona nese téma z kódu.
it('scénář 34 mezi rozsahy: firemní „o penězích nepiš“ přebije u Nováka jeho přesnější dohoda o nabídkách', function (?string $level, int $sent, int $cards) {
    Outbound::at('2026-11-23 10:05');
    Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']));
    if ($level !== null) {
        Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => $level, 'area' => 'quote_follow_ups']));
        Rules::agreeInitiatedNotify($this->company, 'log', 'quote_follow_ups', 'person', $this->novak);
    }

    QuoteFollowUps::thought($this->company, $this->job, $this->quote);

    expect(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount($sent)
        ->and(array_column(QuoteFollowUps::cards($this->company), 0))->toBe(array_fill(0, $cards, 'approval'));
})->with([
    'u Nováka „nabídky připomínej sama“: odejde' => ['act', 1, 0],
    'u Nováka „na nabídky se ptej“: karta' => ['ask', 0, 1],
    'Novák bez vlastní dohody: zákaz drží' => [null, 0, 0],
])->group('agreements-kept');

it('scénář 34 mezi rozsahy: připomenutí, které přesnější dohoda pustila, fronta nezastaví, ani po schválení karty', function (string $level) {
    Outbound::at('2026-11-23 10:05');
    Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']));
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => $level, 'area' => 'quote_follow_ups']));
    QuoteFollowUps::thought($this->company, $this->job, $this->quote);
    if ($level === 'ask') {
        QuoteFollowUps::approve($this->company);
    }

    Outbound::dispatch('2026-11-23 10:10');

    expect(array_map(fn ($message) => $message->status, QuoteFollowUps::sent($this->company, $this->room)))->toBe([OutboundStatus::Sent]);
})->with(['„jednej sama“' => ['act'], '„zeptej se“ a schválená karta' => ['ask']])->group('agreements-kept');

it('scénář 34 na témž rozsahu: „nabídky připomínej sama“ řečené po „o penězích nepiš“ připomenutí pustí', function () {
    Outbound::at('2026-11-23 10:05');
    Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']));
    Outbound::at('2026-11-23 10:10');
    QuoteFollowUps::agree($this->company, [], ['quote_follow_ups' => 'act']);
    Rules::agreeInitiatedNotify($this->company, 'log', 'quote_follow_ups');

    QuoteFollowUps::thought($this->company, $this->job, $this->quote);

    expect(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount(1)
        ->and(QuoteFollowUps::cards($this->company))->toBe([]);
})->group('agreements-kept');

// DRŽÍ (ADR 0051, invariant 3): téma vlastního textu určil model, povolení „nabídky připomínej“ nedokazuje, že text je o nabídce.
it('scénář 34 mezi rozsahy: vlastní text o nabídce firemní „o penězích nepiš“ drží dál, i když má Novák nabídky „sama“', function () {
    Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']));
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups']));

    $model = crossingOwnText($this->company, $this->job, stopped: true);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(sprintf(TemplateGuards::AGREEMENT, 'Sama nezahajuj zprávy o penězích.'))
        ->and(crossingSent($this->company, $this->room))->toBe([])
        ->and(QuoteFollowUps::cards($this->company))->toBe([]);
})->group('agreements-kept');
