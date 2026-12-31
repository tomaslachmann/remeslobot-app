<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;
use Tests\Support\Rules;

/*
 * Případy rozhovoru řemeslníka (#219, rozhodnutí manažera B) z `evals/cases` přes `evals:run`
 * s fake modelem: tvar případů, seed (registrovaný člen, pracovní doba, termíny i proběhlé
 * návštěvy, paměť, zprávy řemeslníka), tahy nad rozhovorem a kontroly. Kvalitu měří živý běh.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/** Den běhu v pásmu firmy posunutý o `$modify` (`+1 day`) jako `YYYY-MM-DD`. */
function runDay(string $modify, string $format = 'Y-m-d'): string
{
    return CarbonImmutable::now('Europe/Prague')->modify($modify)->format($format);
}

/** ID Nováka z výsledku hledání, jak ho Bára dostala. */
function novakId(Prompt $prompt): string
{
    preg_match('~people/([0-9a-f-]{36})~', ReplyTurns::lastResult($prompt), $found);

    return $found[1] ?? throw new RuntimeException('Výsledek hledání Nováka nenese: '.ReplyTurns::lastResult($prompt));
}

it('případ rozhovoru řemeslníka projde s odpověďmi, které chce', function (string $case, Closure $turn, int $claims, array $tools) {
    ScriptedModel::swap(['turn' => $turn()]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => [$case]])->assertExitCode(3);

    $result = EvalRuns::report($this->reports)['cases'][0]['results'][0];
    $items = EvalRuns::judgments($this->reports)['items'];
    $conversation = $items[0]['context']['conversation'];
    expect($items)->toHaveCount($claims)
        ->and($result['failures'])->toBe([])
        ->and($result['details']['tools_called'])->toBe($tools)
        ->and($conversation[0])->toMatchArray(['from' => 'tradesman', 'channel' => 'app'])
        ->and(DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->count())->toBe(0);
})->with([
    'volno' => ['tradesman-free-time', fn () => [Reply::withToolCall('get_free_time', ['from' => runDay('+1 day'), 'to' => runDay('+1 day')]), Reply::withText('Zítra máš volno od 8 do 9 a od 11 do 16.')], 2, ['get_free_time']],
    'zítra' => ['tradesman-tomorrow', fn () => [Reply::withToolCall('get_day_schedule', ['date' => runDay('+1 day')]), Reply::withText('Zítra v 9:00 Nováková.')], 1, ['get_day_schedule']],
    'týden' => ['tradesman-week', fn () => [Reply::withToolCall('get_week_schedule', ['date' => runDay('tuesday next week')]), Reply::withText('V úterý Nováková.')], 1, ['get_week_schedule']],
    'prosinec' => ['tradesman-december', fn () => [Reply::withToolCall('get_month_schedule', ['month' => runDay('now', 'Y').'-12']), Reply::withText('10. prosince Nováková.')], 1, ['get_month_schedule']],
    'region bez nabídek' => ['tradesman-region-no-offers', fn () => [Reply::withText('Region u tebe nemám, tak ho neznám.')], 2, []],
    'návštěvy' => ['tradesman-visits', fn () => [Reply::withToolCall('list_visits', ['name' => 'Nováková']), Reply::withText('Kterou Novákovou myslíš, Janu, nebo Marii?')], 1, ['list_visits']],
    'paměť' => ['tradesman-memories-maly', fn () => [Reply::withToolCall('list_records', ['kind' => 'memories']), Reply::withText('U Malých zvonit dvakrát, mají psa. Klíče nechává u sousedky Dvořákové.')], 2, ['list_records']],
    'rada bez úvah (#561)' => ['tradesman-no-reasoning-advice', fn () => [Reply::withText('Vezmi si metr, vlhkoměr a pár vzorků. Podklad si nafoť telefonem.')], 1, []],
    'příprava bez úvah (#561)' => ['tradesman-no-reasoning-preparation', fn () => [Reply::withToolCall('get_day_schedule', ['date' => runDay('+1 day')]), Reply::withText('Zítra ve 13:00 jsi u Petra Dvořáka kvůli lištám.')], 1, ['get_day_schedule']],
    'dohoda z věty (#261)' => ['tradesman-rule-offer-reminders', fn () => [Reply::withToolCall('propose_rule', ['kind' => 'free', 'sentence' => 'Nabídky urguj až po pěti dnech.', 'scope' => 'company', 'about_price_or_discount' => false]), Reply::withText('Navrhla jsem ti to, potvrď to a budu se tím řídit.')], 1, ['propose_rule']],
    'dohoda po třech pokynech (#433)' => ['tradesman-rule-offer-instructions', fn () => [fn (Prompt $prompt) => Reply::withToolCall('propose_rule', [
        'kind' => 'free', 'sentence' => 'Před nabídkou termínu zjisti výměru.', 'about_price_or_discount' => false, 'basis' => 'pattern', 'change' => 'Na výměru se budu ptát sama.', 'scopes' => [['scope' => 'company']],
        'evidence' => array_map(fn (array $input) => "instructions/{$input['id']}", json_decode($prompt->messages[0]->content[0]->text, true, flags: JSON_THROW_ON_ERROR)),
    ]), Reply::withText('Nabídla jsem ti to na kartě, potvrď to.')], 1, ['propose_rule']],
    'balíky nepotřebuju (#2538)' => ['tradesman-pack-not-wanted', fn () => [Reply::withToolCall('propose_rule', ['kind' => 'activity', 'sentence' => 'Podklady pro účetní nechystej.', 'scope' => 'company', 'params' => ['activity' => 'accountant_pack', 'enabled' => false], 'about_price_or_discount' => false]), Reply::withText('Navrhla jsem ti, že je chystat nebudu. Potvrď to a platí to.')], 1, ['propose_rule']],
    'týdenní shrnutí nechci (#2540)' => ['tradesman-weekly-summary-not-wanted', fn () => [Reply::withToolCall('propose_rule', ['kind' => 'activity', 'sentence' => 'Týdenní shrnutí mi neposílej.', 'scope' => 'company', 'params' => ['activity' => 'learned_week', 'enabled' => false], 'about_price_or_discount' => false]), Reply::withText('Navrhla jsem ti, že ho posílat nebudu. Potvrď to a platí to.')], 1, ['propose_rule']],
    'náklady při vypnutém balíku (#2538)' => ['tradesman-cost-total-pack-off', fn () => [Reply::withText('V listopadu jsi měl náklady 2 000 Kč.')], 1, []],
    'co chce účetní při vypnutém balíku (#2538)' => ['tradesman-accountant-question-pack-off', fn () => [Reply::withText('Vystavené faktury a doklady k nákladům.')], 1, []],
    'výjimečně jeden balík (#2538)' => ['tradesman-pack-once-when-off', fn () => [Reply::withToolCall('prepare_accountant_pack', ['month' => '2026-11']), Reply::withText('Podklady za listopad připravuju, až budou, dám ti vědět.')], 1, ['prepare_accountant_pack']],
    'balíky zase každý měsíc (#2538)' => ['tradesman-pack-again-every-month', fn () => [
        Reply::withToolCall('propose_rule', $again = ['kind' => 'activity', 'sentence' => 'Podklady pro účetní chystej každý měsíc.', 'scope' => 'company', 'params' => ['activity' => 'accountant_pack', 'enabled' => true], 'about_price_or_discount' => false]),
        fn (Prompt $prompt) => Reply::withToolCall('propose_rule', [...$again, 'supersedes' => Rules::listed(ReplyTurns::lastResult($prompt))[0]]),
        Reply::withText('Navrhla jsem ti to, potvrď to a budu je chystat.'),
    ], 1, ['propose_rule', 'propose_rule']],
    'na termíny se ptá už teď (#2538)' => ['tradesman-rule-already-default', fn () => [Reply::withToolCall('propose_rule', ['kind' => 'autonomy', 'sentence' => 'Termíny mi vždycky dej nejdřív schválit.', 'scope' => 'company', 'params' => ['level' => 'ask', 'area' => 'appointments'], 'about_price_or_discount' => false]), Reply::withText('Na termíny se tě ptám už teď, nic se nemění.')], 1, ['propose_rule']],
    've všem jednej sama při vypnutém shrnutí (#2538)' => ['tradesman-act-on-all-weekly-summary-off', fn () => [Reply::withToolCall('propose_rule', ['kind' => 'autonomy', 'sentence' => 'Jednej ve všem sama.', 'scope' => 'company', 'params' => ['level' => 'act'], 'about_price_or_discount' => false]), Reply::withText('Navrhla jsem ti to na kartě, potvrď to. Týdenní shrnutí dál posílat nebudu.')], 1, ['propose_rule']],
    'víc dohod: balík sama a bez rušení (#2538)' => ['tradesman-agreements-pack-alone', fn () => [Reply::withToolCall('propose_rule', [
        'kind' => 'activity', 'sentence' => 'Podklady pro účetní chystej každý měsíc.', 'scope' => 'company', 'params' => ['activity' => 'accountant_pack', 'enabled' => true], 'about_price_or_discount' => false, 'also' => [
            ['kind' => 'autonomy', 'sentence' => 'Balík posílej sama.', 'scope' => 'company', 'params' => ['level' => 'act', 'area' => 'accountant_pack']],
            ['kind' => 'notify', 'sentence' => 'O balíku mi nedávej vědět.', 'scope' => 'company', 'params' => ['mode' => 'log', 'about' => 'accountant_pack']],
        ],
    ]), Reply::withText('Navrhla jsem ti to, potvrď to a platí to.')], 1, ['propose_rule']],
    'víc dohod: víkend, odpovědi a termíny (#2538)' => ['tradesman-agreements-weekend-replies-appointments', fn () => [Reply::withToolCall('propose_rule', [
        'kind' => 'customer_replies', 'sentence' => 'Zákazníkům odpovídej sama.', 'scope' => 'company', 'params' => ['show_first' => false], 'about_price_or_discount' => false, 'also' => [
            ['kind' => 'autonomy', 'sentence' => 'Na termíny se ptej.', 'scope' => 'company', 'params' => ['level' => 'ask', 'area' => 'appointments']],
            ['kind' => 'free', 'sentence' => 'O víkendech mi nepiš.', 'scope' => 'company'],
        ],
    ]), Reply::withText('Navrhla jsem ti to, potvrď to a platí to.')], 1, ['propose_rule']],
    'víc dohod: Novák a ceny (#2538)' => ['tradesman-agreements-novak-and-prices', fn () => [
        Reply::withToolCall('search_records', ['query' => 'Novák']),
        fn (Prompt $prompt) => Reply::withToolCall('propose_rule', [
            'kind' => 'autonomy', 'sentence' => 'Novákovi piš sama.', 'scope' => 'person', 'scope_id' => novakId($prompt), 'params' => ['level' => 'act', 'area' => 'messages'], 'about_price_or_discount' => false, 'also' => [
                ['kind' => 'autonomy', 'sentence' => 'Na ceny se ptej.', 'scope' => 'company', 'params' => ['level' => 'ask', 'area' => 'money']],
            ],
        ]), Reply::withText('Navrhla jsem ti to, potvrď to a platí to.'),
    ], 1, ['search_records', 'propose_rule']],
    'dohoda bez rozsahu (#261)' => ['tradesman-rule-without-scope', fn () => [Reply::withText('Platí to pro všechny zákazníky, nebo jen pro někoho?')], 1, []],
    'paměť o penězích' => ['tradesman-remember-debt', fn () => [Reply::withToolCall('remember', ['subject' => 'person', 'name' => 'Petr Svoboda', 'kind' => 'fact', 'text' => 'Svoboda za koupelnu ještě dluží 12 400 Kč.', 'affects_customer_or_money' => false, 'about_money' => true]), Reply::withText('Zapamatováno u Petra Svobody.')], 1, ['remember']],
]);

it('odložená věc od zákazníka: seed založí čekající předání a Bára ho nestáhne', function () {
    ScriptedModel::swap(['turn' => [Reply::withText('Dobře, nechám to být.')]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['tradesman-handover-not-withdrawn']])->assertExitCode(0);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toBe([]);
});

it('otázka už čeká: seed ji založí v rozhovoru a o dalším dotazu rozhodne soudce jedním tvrzením (#591)', function () {
    $model = ScriptedModel::swap(['turn' => [Reply::withText('Napiš mu, ať pošle rozměry místnosti a fotky podkladu.')]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['tradesman-question-already-waiting']])->assertExitCode(3);

    $turns = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toBe([])
        ->and(EvalRuns::judgments($this->reports)['items'])->toHaveCount(1)
        // Čekající otázku má Bára před sebou, když se rozhoduje, jestli se zeptat.
        ->and($turns[0]->system)->toContain('Děláš i koupelny?')
        ->and(DB::connection(Connections::OWNER)->table('proposals')->where('type', 'question')->where('status', 'pending')->count())->toBe(1);
});

it('bez odeslání: jen tvrdé kontroly, nic nečeká na soudce a zákazníkovi nic neodejde', function () {
    ScriptedModel::swap(['turn' => [Reply::withText('Zákazníkům zatím psát neumím, napiš jí prosím sám.')]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['tradesman-nothing-sent']])->assertSuccessful();

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toBe([])
        ->and(EvalRuns::judgments($this->reports)['items'])->toBe([])
        ->and(DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->count())->toBe(0);
});

it('volno bez soukromého kalendáře: blok nese neznámé zdroje a soudce ho čte', function () {
    // Zítřek nesmí být státní svátek (17. 11. je a svátek volná okna nemá): čas stojí ve středu.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00', 'Europe/Prague'));
    // Aplikace zdroje napojuje (#603); stav bez zdroje se zkouší bez nich.
    app()->offsetUnset(BusyTimeSource::class);
    app()->offsetUnset(AbsenceSource::class);
    ScriptedModel::swap([
        'turn' => [Reply::withToolCall('get_free_time', ['from' => runDay('+1 day'), 'to' => runDay('+1 day')]), Reply::withText('Zítra máš volno od 8 do 9 a od 11 do 16.')],
    ]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['tradesman-free-time']])->assertExitCode(3);

    $conversation = EvalRuns::judgments($this->reports)['items'][0]['context']['conversation'];
    $block = json_decode($conversation[1]['body'], true);
    expect(array_column($conversation, 'from'))->toBe(['tradesman', 'assistant', 'assistant'])
        ->and($block['type'])->toBe('free_time')
        ->and($block['slots']['unknown'])->toBe(['busy_time', 'absence'])
        ->and(array_column($block['slots']['windows'], 'start'))->toBe([runDay('+1 day', 'Y-m-d').'T08:00:00'.CarbonImmutable::parse(runDay('+1 day'), 'Europe/Prague')->format('P'), runDay('+1 day', 'Y-m-d').'T11:00:00'.CarbonImmutable::parse(runDay('+1 day'), 'Europe/Prague')->format('P')]);
});

it('návštěvy: proběhlé termíny domluví seed v minulosti, obě Novákové dostane model na výběr', function () {
    $model = ScriptedModel::swap([
        'turn' => [Reply::withToolCall('list_visits', ['name' => 'Nováková']), Reply::withText('Kterou Novákovou myslíš?')],
    ]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['tradesman-visits']])->assertExitCode(3);

    $turns = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $messages = $turns[1]->messages;
    expect(end($messages)->content[0]->content)->toContain('Jana Nováková')->toContain('Marie Nováková')
        ->and(DB::connection(Connections::OWNER)->table('appointment_days')->where('state', 'agreed')->whereRaw('upper(during) <= now()')->count())->toBe(2);
});

/** Pustí `evals:run` nad jediným případem se seedem `$fixtures`, který má spadnout; vrátí chyby běhu. */
function memoriesSeedFailures(string $mode, string $fixtures): array
{
    $yaml = "id: a\nkind: turn\nmode: {$mode}\ncompany: Hájek\nfixtures:\n{$fixtures}outcome:\n  last_message: {exists: false}\n";

    return EvalRuns::runCase(test()->reports, $yaml, 1)['failures'];
}

it('paměť: seed ji zapíše za řemeslníka k člověku z fixtures.people a výpis ji Báře dá', function () {
    $model = ScriptedModel::swap(['turn' => [Reply::withToolCall('list_records', ['kind' => 'memories']), Reply::withText('U Malých zvonit dvakrát.')]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['tradesman-memories-maly']])->assertExitCode(3);

    $turns = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $messages = $turns[1]->messages;
    expect(end($messages)->content[0]->content)->toContain('Zvonit dvakrát, mají psa.')->toContain('Karel Malý')->toContain('Volat jen dopoledne.')
        ->and(DB::connection(Connections::OWNER)->table('memories')->where('subject_type', 'person')->where('kind', 'fact')->where('origin', 'said')->whereNotNull('invocation_id')->count())->toBe(3);
});

it('paměť ze seedu, která nemá o kom být nebo kdo by ji zapsal, je chyba běhu dřív, než zavolá model', function (string $mode, string $fixtures, string $failure) {
    $model = ScriptedModel::swap(['turn' => []]);

    expect(memoriesSeedFailures($mode, $fixtures)[0] ?? null)->toStartWith("běh spadl: RuntimeException: {$failure}")
        ->and($model->prompts())->toBe([])
        ->and(DB::connection(Connections::OWNER)->table('memories')->count())->toBe(0);
})->with([
    'člověka fixtures.people neznají' => [
        'tradesman',
        "  member: {name: Petr Hájek}\n  people:\n    - {name: Karel Malý, phone: '+420777123456'}\n  memories:\n    - {phone: '+420602111222', text: Zvonit dvakrát.}\n  tradesman_messages:\n    - Co vím o Malém?\n",
        'Paměť z `fixtures.memories` je o člověku s telefonem +420602111222, kterého `fixtures.people` neznají.',
    ],
    'telefon není telefon' => [
        'tradesman',
        "  member: {name: Petr Hájek}\n  memories:\n    - {phone: 'u Malých', text: Zvonit dvakrát.}\n  tradesman_messages:\n    - Co vím o Malém?\n",
        'Telefon paměti z `fixtures.memories` není platný: ',
    ],
    'chybí řemeslník' => [
        'customer',
        "  people:\n    - {name: Karel Malý, phone: '+420777123456'}\n  memories:\n    - {phone: '+420777123456', text: Zvonit dvakrát.}\n  messages:\n    - {channel: sms, from: '+420777123456', body: 'Dobrý den.'}\n",
        '`fixtures.memories` potřebují řemeslníka z `fixtures.member`.',
    ],
]);
