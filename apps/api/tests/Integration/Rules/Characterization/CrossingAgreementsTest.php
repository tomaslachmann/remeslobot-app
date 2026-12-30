<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Rules\Actions\AgreeRule;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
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
 * | 12: se zákazem na zakázce | nic neodejde, Bára dostane větu zákazu; kontrola neběží, karta nevznikne | `deny`; důvody jmenují všechny čtyři dohody | 2 (#2537) |
 * | 13: bez zákazu | odejde hned; oznámení ano, protože přísnější z křížících se dohod je Novákova „dej vědět“ | `allow`, `alert` (DRŽÍ) | 2 (#2537) |
 * | 13, Novák „sama“ | odejde bez oznámení (obě křížící se dohody jsou „sama“) | stejně: obě převedené dohody nesou `notify` `log` (DRŽÍ) | 2 (#2537) |
 * | 13, bez Novákovy dohody | karta: v penězích platí firemní „zeptej se“ | `require_approval` (DRŽÍ) | 2 (#2537) |
 * | 23: zákaz na zakázce, povolení na člověku | o té zakázce nic neodejde, o jiné ano | `deny` / vlastní text karta, která řekne obě zakázky (zakázku Bára jen navrhuje); zpráva o záznamu `allow` | 2 (#2537) |
 * | 34: „u peněz se ptej“, „nabídky připomínej sama“, „o penězích nepiš“ | připomenutí neodešlo ani na kartu a nikdo to neřekl (#2548) | střet: karta zákazu se zeptá, a dokud řemeslník neřekne „jednej sama“, připomenutí jde na kartu | 2 (#2537, #2470) |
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

// DRŽÍ i po etapě 2 (#2537): „sama nepiš“ mluví jen o zprávách, na zakázce je proto přesnější než firemní „zprávy piš sama“.
it('scénář 12: zákaz na zakázce zastaví vlastní zprávu o její nabídce, i když ji ostatní dohody dovolují', function () {
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups']));
    Rules::id(Rules::agree($this->company, 'never_initiate', 'job', $this->job, Rules::COMPOSED, ['forbids' => true]));

    $model = crossingOwnText($this->company, $this->job, stopped: true);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(TemplateGuards::AGREEMENT, 'Sama nezahajuj zprávy.'), true])
        ->and(crossingSent($this->company, $this->room))->toBe([])
        ->and(QuoteFollowUps::cards($this->company))->toBe([]);
})->group('agreements-kept');

// Zakladatel 28. 12. 2026: „…při těhle případech se bára zeptá a my budeme mít nějaké “super” pravidlo na tyto případy mixu“.
it('střet zákazu firmy na vlastní zprávy s Novákovým „ve všem jednej sama“: Bára se zeptá a zpráva odejde, až ji řemeslník schválí', function () {
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act']));
    Outbound::at('2026-11-23 10:05');
    Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']));

    crossingOwnText($this->company, $this->job);
    $asked = [crossingSent($this->company, $this->room), QuoteFollowUps::cards($this->company)];
    QuoteFollowUps::approve($this->company);

    expect($asked)->toBe([[], [['approval', 'Komu: Jan Novák, +420 777 123 456. Napsala bych takhle. Můžu to poslat? Ptám se, protože jsme si řekli: „Ve věcech o vystavení faktur, jejich odeslání zákazníkovi, připomínání nabídek a zprávách o penězích vlastními slovy se nejdřív zeptej.“ Zakázka: Podlaha v obýváku.']]])
        ->and(crossingSent($this->company, $this->room))->toBe([CROSSING_TEXT]);
})->group('agreements-kept');

it('střet zákazu na zakázce s Novákovým „nabídky připomínej sama“ u šablony: Bára se zeptá a po schválení připomenutí odejde', function () {
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups']));
    Rules::id(Rules::agree($this->company, 'never_initiate', 'job', $this->job, Rules::COMPOSED, ['forbids' => true]));

    QuoteFollowUps::thought($this->company, $this->job, $this->quote);
    $asked = [QuoteFollowUps::sent($this->company, $this->room), array_column(QuoteFollowUps::cards($this->company), 0)];
    QuoteFollowUps::approve($this->company);

    expect($asked)->toBe([[], ['approval']])
        ->and(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount(1);
})->group('agreements-kept');

it('scénář 23: zákaz na zakázce a povolení na člověku: o té zakázce nic neodejde, zprávu o jiné, kterou Bára jen navrhla, potvrdí řemeslník', function () {
    $other = Jobs::create($this->company, $this->novak, 'Schody');
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups']));
    Rules::id(Rules::agree($this->company, 'never_initiate', 'job', $this->job, Rules::COMPOSED, ['forbids' => true]));

    crossingOwnText($this->company, $this->job, stopped: true);
    $aboutBanned = crossingSent($this->company, $this->room);
    crossingOwnText($this->company, $other);
    $asked = array_values(array_filter(QuoteFollowUps::cards($this->company), fn (array $card): bool => $card[0] === 'approval'));

    expect($aboutBanned)->toBe([])
        ->and(crossingSent($this->company, $this->room))->toBe([])
        ->and($asked)->toHaveCount(1)
        ->and($asked[0][1])->toEndWith(' jsme si řekli: „Sama nezahajuj zprávy.“ Píšu o zakázce Schody.');

    QuoteFollowUps::approve($this->company);

    expect(crossingSent($this->company, $this->room))->toBe([CROSSING_TEXT]);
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
    'Novák bez vlastní dohody: firemní „u peněz se ptej“' => [null, [], [['approval', 'Komu: Jan Novák, +420 777 123 456. Napsala bych takhle. Můžu to poslat? Ptám se, protože jsme si řekli: „Ve věcech o vystavení faktur, jejich odeslání zákazníkovi, připomínání nabídek a zprávách o penězích vlastními slovy se nejdřív zeptej.“ Zakázka: Podlaha v obýváku.']]],
])->group('agreements-kept');

// Zakladatel 30. 12. 2026 (#2548): „Ano, zeptat se (Recommended)“. Dřív zákaz povolenou užší oblast mlčky přebil.
it('scénář 34: „u peněz se ptej“, potom „nabídky připomínej sama“ a nakonec „o penězích nepiš“: o připomenutí rozhodne odpověď na střet', function (?bool $acts, int $sent, array $cards) {
    Outbound::at('2026-11-23 10:05');
    QuoteFollowUps::agree($this->company, [], ['quote_follow_ups' => 'act']);
    Rules::agreeInitiatedNotify($this->company, 'log', 'quote_follow_ups');
    if ($acts !== null) {
        $remind = (string) Rules::inEffect($this->company, 'autonomy')?->versionId;
        Outbound::at('2026-11-23 10:10');
        $ban = new AgreeRule('never_initiate', 'company', null, Rules::COMPOSED, 'sentence', ['forbids' => true, 'topic' => 'money'], settles: $acts ? [$remind] : []);
        Rules::id(CompanyActions::run($this->company, $ban, actor: Rules::tradesman($this->company)));
    }

    QuoteFollowUps::thought($this->company, $this->job, $this->quote);

    expect(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount($sent)
        ->and(array_column(QuoteFollowUps::cards($this->company), 0))->toBe($cards);
})->with(['po druhé větě' => [null, 1, []], 'po třetí větě s „Jednej sama“' => [true, 1, []], 'po třetí větě s „Ptej se dál“' => [false, 0, ['approval']]]);
