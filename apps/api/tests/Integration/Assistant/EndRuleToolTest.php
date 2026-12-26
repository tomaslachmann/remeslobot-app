<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\EndRule\EndRuleTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\People\Actions\MergePersons;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\Commands\EndRule\EndRuleCommand;
use App\Domain\Rules\Actions\DisableRule;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Book\RuleBook;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Ukončení dohody přes Báru (#1616, zakladatel 25. 11. 2026: „Přes Báru (Doporučeno)“, karta „Vždy s potvrzením“)
 * přes šev tahu s fake modelem: řemeslník řekne, že dohoda už neplatí, Bára si vypíše platné dohody (`end_rule` bez
 * ID), vybere tu jeho a z volání vznikne karta s příkazem `end_rule`. Bez souhlasu nic neskončí; po souhlasu dohodu
 * ukončí `EndRule` za řemeslníka. Samotné ukončení (stav, platnost, událost, šablony, nová vynucená dohoda po ukončené,
 * sloučení lidí) testují `EndRuleTest` a testy sloučení; že model vybere správnou dohodu a doptá se, měří eval.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „urgovat už nemusíš“ | výpis platných dohod s ID, pak karta „Přestanu se řídit: …“; po ano dohoda neplatí, v Šuplíku není |
 * | nejasné, kterou dohodu myslí | výpis říká, ať se zeptá; karta nevznikne |
 * | mezitím nahrazena | karta neprojde (`rule_version_not_current`), nic se nezapíše |
 * | dohoda už neplatí | karta nevznikne, Bára ví proč |
 * | ID dohody jiné firmy | stejná odpověď jako neexistující, karta nevznikne |
 * | osobní dohodu převezme firemní „jednej sama“ | karta i výsledek: „Pak platí: „…““ |
 * | mezi osobní a firemní je dohoda pro zákazníky | převezme ta |
 * | končí „nabídky připomínej“, platí zákaz o penězích | karta řekne zákaz o penězích; u samostatnosti stejně dohodu o penězích |
 * | končí „u peněz se ptej“ u člověka, firma má „nabídky připomínej sama“ | karta řekne, že o nabídkách začne platit ta |
 * | končí dohoda skupiny, platí jiná dohoda pro roli | karta dodá, že u člena s jinou dohodou role nebo skupiny platí ta |
 * | zákazník „mluvím jen já“ | karta nic nepřevezme (brána mu nepovolí nic) |
 * | firemní výchozí dohoda bez obecnější | „Pak se zeptám.“ |
 * | končí „zeptej se“, zprávy vlastními slovy pouští dohoda o zprávách | „Pak platí: „Ve věcech o zprávách…““ (#1617) |
 * | totéž, ale „zeptej se“ v oblasti platí dál obecněji, nebo se i na zprávy ptá | dohoda o zprávách na kartě není |
 * | končí dohoda o zprávách, potvrzení přijetí má vlastní | karta řekne tu o potvrzení, „Jinak se zeptám.“ |
 * | osobní dohoda bez oblasti | převezmou ji firemní dohody oblastí, ve zbytku „Jinak se zeptám.“ |
 * | okno zpráv (výchozí drží kód) | „Pak platí:“ výchozí okno větou dohody |
 * | výpis | řádky říkají původ (výchozí `default`) a jestli dohodu vynucuje kód |
 * | dohoda se sama vypnula (#1219) | ve výpisu není, karta na ni nevznikne; čekající karta neprojde bez zápisu |
 * | sloučení odmítnuté kvůli dvěma dohodám (`merge_rule_conflict`) | odmítnutí nabídne ukončení; po ukončení jedné sloučení projde |
 * | žádná dohoda neplatí | Bára to řekne, karta nevznikne |
 * | stejná karta podruhé | čeká jedna |
 * | zákazník | nástroj nemá |
 */

uses(CleanDatabase::class);

const END_OWN_TEXTS = '„Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv jednej sama a dej vědět.“';

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

const END_SAID = 'Nabídky už urgovat nemusíš.';

const END_OFFERS = 'Nabídky urguj po pěti dnech.';

/** Řemeslník řekne `$said` a Bára zavolá `end_rule` postupně se vstupy `$inputs`. */
function endCall(Appointments $scene, array $inputs, string $said = END_SAID): FakeModel
{
    $calls = array_map(fn (array $input, int $i) => Reply::withToolCall(EndRuleTool::NAME, $input, id: "call_end_{$i}"), $inputs, array_keys($inputs));
    $model = TradesmanTurns::ask($scene, $said, [...$calls, Reply::withText('Máš to ke schválení.')]);
    Turns::drainEvents();

    return $model;
}

/** @return list<array{0: string, 1: bool}> výsledky volání pro model bez poznámky tahu o zbývajících voláních */
function endResults(FakeModel $model): array
{
    return array_map(fn (array $result) => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model));
}

/** @return list<array{id: string, status: string, outcome: ?string, payload: array<string, mixed>}> karty ukončení firmy */
function endCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [EndRuleCommand::NAME])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());
}

function endAnswer(Appointments $scene): void
{
    Proposals::answer($scene->company, $scene->workerId, endCards($scene)[0]['id'], ['decision' => 'approve']);
    Turns::drainEvents();
}

/** Stav dohody verze `$versionId`. */
function endState(Appointments $scene, string $versionId): string
{
    return CompanyContext::run($scene->company->id, fn () => (string) DB::table('rules')->where('id', Rules::version($scene->company, $versionId)->rule_id)->value('state'));
}

it('„urgovat už nemusíš“: výpis dohod, karta s větou a rozsahem; bez souhlasu platí, po „ano“ skončí za řemeslníka a v Šuplíku není', function () {
    $offers = Rules::id(Rules::agree($this->scene->company, 'free', 'company', null, END_OFFERS));
    $tone = Rules::id(Rules::agree($this->scene->company, 'tone', 'company', null, 'Zákazníkům vykám.'));

    $model = endCall($this->scene, [[], ['rule_version_id' => $offers]]);
    [$listing, $carded] = endResults($model);
    [$card] = endCards($this->scene);

    expect($listing[1])->toBeFalse()
        ->and(Rules::listed($listing[0]))->toEqualCanonicalizing([$offers, $tone])
        ->and($listing[0])->toEndWith(EndRuleTool::CHOOSE)
        ->and($carded)->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['payload']['text'])->toBe('Přestanu se řídit: „'.END_OFFERS.'“ Platí pro: celá firma.')
        ->and($card['payload']['command'])->toEqual(['type' => EndRuleCommand::NAME, 'input' => ['rule_version_id' => $offers]])
        ->and(endState($this->scene, $offers))->toBe('active');

    endAnswer($this->scene);

    expect(endState($this->scene, $offers))->toBe('ended')
        ->and(endState($this->scene, $tone))->toBe('active')
        ->and(CompanyContext::run($this->scene->company->id, fn () => array_map(fn ($entry) => $entry->rule->versionId, app(RuleBook::class)->entries())))->toBe([$tone])
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('command_type', EndRule::class)->sole()))
        ->actor_kind->toBe('tradesman')
        ->actor_id->toBe($this->scene->workerId)
        ->outcome->toBe('ok');
});

it('dohoda pro člověka: karta řekne, pro koho platí, jménem z databáze', function () {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');
    $id = Rules::id(Rules::agree($this->scene->company, 'free', 'person', $novak, 'Novákovi volej jen odpoledne.'));

    endCall($this->scene, [[], ['rule_version_id' => $id]], 'U Nováka už to neplatí.');

    expect(endCards($this->scene)[0]['payload']['text'])->toBe('Přestanu se řídit: „Novákovi volej jen odpoledne.“ Platí pro: Jan Novák, +420 777 888 999.');
});

it('nejasné, kterou dohodu myslí: výpis řekne, ať se zeptá, a karta nevznikne', function () {
    Rules::agree($this->scene->company, 'free', 'company', null, END_OFFERS);

    $model = endCall($this->scene, [[]], 'Tu dohodu zruš.');

    expect(endResults($model)[0][0])->toContain(EndRuleTool::CHOOSE)
        ->and(endCards($this->scene))->toBe([]);
});

it('mezitím nahrazená dohoda: schválená karta neprojde (rule_version_not_current) a nic se nezapíše', function () {
    $offers = Rules::id(Rules::agree($this->scene->company, 'free', 'company', null, END_OFFERS));
    endCall($this->scene, [[], ['rule_version_id' => $offers]]);
    $newer = Rules::id(Rules::agree($this->scene->company, 'free', 'company', null, 'Nabídky urguj po týdnu.', supersedes: $offers));

    endAnswer($this->scene);

    expect(endCards($this->scene)[0]['status'])->not->toBe('pending')
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('command_type', EndRule::class)->sole()))
        ->outcome->toBe('rejected')
        ->reason->toBe('Tahle verze dohody už neplatí, mezitím se změnila.')
        ->and(endState($this->scene, $newer))->toBe('active')
        ->and(Rules::version($this->scene->company, $newer)->valid_until)->toBeNull()
        ->and(CompanyActions::events($this->scene->company, 'rule.ended'))->toBe([]);
});

it('dohoda, která už neplatí, kartu nezaloží a Bára ví proč', function () {
    $offers = Rules::id(Rules::agree($this->scene->company, 'free', 'company', null, END_OFFERS));
    Rules::agree($this->scene->company, 'tone', 'company', null, 'Zákazníkům vykám.');
    CompanyActions::run($this->scene->company, new EndRule($offers), actor: Rules::tradesman($this->scene->company));

    $model = endCall($this->scene, [['rule_version_id' => Rules::refused($offers)]]);

    expect(endResults($model)[0])->toBe([EndRuleTool::NOT_PROPOSED.'Taková platná dohoda ve firmě není: mezitím skončila, nebo ji nahradila jiná. Platné dohody dostaneš z end_rule bez rule_version_id.', true])
        ->and(endCards($this->scene))->toBe([]);
});

it('žádná dohoda neplatí: Bára to řekne a karta nevznikne', function () {
    $model = endCall($this->scene, [[]]);

    expect(endResults($model)[0])->toBe([EndRuleTool::NONE, false])
        ->and(endCards($this->scene))->toBe([]);
});

it('stejné ukončení podruhé, dokud karta čeká: čeká jedna karta', function () {
    $offers = Rules::id(Rules::agree($this->scene->company, 'free', 'company', null, END_OFFERS));

    endCall($this->scene, [[], ['rule_version_id' => $offers]]);
    endCall($this->scene, [['rule_version_id' => $offers]], 'Fakt, urgovat nemusíš.');

    expect(endCards($this->scene))->toHaveCount(1);
});

it('zákazník nástroj nemá; nástroj jen zakládá kartu', function () {
    $tool = app(TurnTools::class)->get(EndRuleTool::NAME);

    expect($tool->modes())->toBe([AssistantMode::Tradesman])
        ->and(ToolClasses::of($tool))->toBe('write_internal');
});

it('dohoda, která se sama vypnula: ve výpisu není a karta na ni nevznikne', function () {
    $offers = Rules::id(Rules::agree($this->scene->company, 'free', 'company', null, END_OFFERS));
    $tone = Rules::id(Rules::agree($this->scene->company, 'tone', 'company', null, 'Zákazníkům vykám.'));
    CompanyActions::run($this->scene->company, new DisableRule($offers));

    $model = endCall($this->scene, [[], ['rule_version_id' => Rules::refused($offers)]]);
    [$listing, $refused] = endResults($model);

    expect(endState($this->scene, $offers))->toBe('disabled_auto')
        ->and(Rules::listed($listing[0]))->toBe([$tone])
        ->and($refused)->toBe([EndRuleTool::NOT_PROPOSED.'Taková platná dohoda ve firmě není: mezitím skončila, nebo ji nahradila jiná. Platné dohody dostaneš z end_rule bez rule_version_id.', true])
        ->and(endCards($this->scene))->toBe([]);
});

it('čekající karta na dohodu, která se mezitím sama vypnula, po „ano“ neprojde a nic nezapíše', function () {
    $offers = Rules::id(Rules::agree($this->scene->company, 'free', 'company', null, END_OFFERS));
    endCall($this->scene, [[], ['rule_version_id' => $offers]]);
    CompanyActions::run($this->scene->company, new DisableRule($offers));

    endAnswer($this->scene);

    expect(CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('command_type', EndRule::class)->sole()))
        ->outcome->toBe('rejected')
        ->reason->toBe('Tahle dohoda už skončila.')
        ->and(endState($this->scene, $offers))->toBe('disabled_auto')
        ->and(CompanyActions::events($this->scene->company, 'rule.ended'))->toHaveCount(1);
});

it('sloučení odmítnuté kvůli dvěma dohodám nabídne ukončení; po ukončení jedné přes end_rule sloučení projde', function () {
    $company = $this->scene->company;
    $into = People::create($company, 'Jana Horáková', '+420602000111');
    Rules::agree($company, 'never_initiate', 'person', $this->scene->customerId, Rules::COMPOSED, ['forbids' => true]);
    $own = Rules::id(Rules::agree($company, 'never_initiate', 'person', $into, Rules::COMPOSED, ['forbids' => false]));
    $merge = fn () => CompanyActions::run($company, new MergePersons($this->scene->customerId, $into), actor: Actor::tradesman($company->id, (string) Str::uuid7()));

    $refused = $merge();
    endCall($this->scene, [[], ['rule_version_id' => $own]], 'Tak u Horákové tu dohodu zruš.');
    endAnswer($this->scene);

    expect($refused->rejectionCode(''))->toBe('merge_rule_conflict')
        ->and($refused->reason)->toBe('Oba mají vlastní dohodu stejného druhu s jiným nastavením. Sloučit je jde, až budou dohody stejné, nebo zůstane jen jedna z nich.')
        ->and(endState($this->scene, $own))->toBe('ended')
        ->and($merge()->outcome)->toBe(Outcome::Ok);
});

const END_REFUSED = EndRuleTool::NOT_PROPOSED.'Taková platná dohoda ve firmě není: mezitím skončila, nebo ji nahradila jiná. Platné dohody dostaneš z end_rule bez rule_version_id.';

/** Dohoda o samostatnosti s úrovní `$level`, v oblasti `$area` (bez ní ve všem). */
function endAutonomy(Appointments $scene, string $scopeType, ?string $scopeId, string $level, ?string $area, string $origin = 'sentence'): string
{
    $params = $area === null ? ['level' => $level] : ['level' => $level, 'area' => $area];

    return Rules::id(Rules::agree($scene->company, 'autonomy', $scopeType, $scopeId, Rules::COMPOSED, $params, origin: $origin));
}

it('ID dohody jiné firmy: stejná odpověď jako neexistující dohoda, karta nevznikne', function () {
    Rules::agree($this->scene->company, 'free', 'company', null, END_OFFERS);
    $foreign = Rules::id(Rules::agree(Companies::create('Cizí firma'), 'free', 'company', null, 'Cizí firma: urguj denně.'));

    $model = endCall($this->scene, [['rule_version_id' => Rules::refused($foreign)]]);

    expect(endResults($model)[0])->toBe([END_REFUSED, true])
        ->and(endCards($this->scene))->toBe([]);
});

it('osobní dohodu převezme firemní „jednej sama a dej vědět“: karta i výsledek to řeknou', function () {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');
    endAutonomy($this->scene, 'company', null, 'do_and_tell', 'appointments', 'default');
    $own = endAutonomy($this->scene, 'person', $novak, 'ask', 'appointments');

    $model = endCall($this->scene, [[], ['rule_version_id' => $own]], 'U Nováka už se mě na termíny neptej.');
    [$card] = endCards($this->scene);

    expect($card['payload']['text'])->toBe('Přestanu se řídit: „Ve věcech o termínech se nejdřív zeptej.“ Platí pro: Jan Novák, +420 777 888 999. Pak platí: „Ve věcech o termínech jednej sama a dej vědět.“')
        ->and(endResults($model)[1])->toBe([CardInResults::said($card['payload']['text']), false]);
});

it('osobní dohodu převezme nejbližší obecnější vrstva: dohoda pro zákazníky před firemní', function () {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');
    endAutonomy($this->scene, 'company', null, 'do_and_tell', 'appointments', 'default');
    endAutonomy($this->scene, 'role', 'customer', 'alone', 'appointments');
    $own = endAutonomy($this->scene, 'person', $novak, 'ask', 'appointments');

    endCall($this->scene, [[], ['rule_version_id' => $own]], 'U Nováka už se mě na termíny neptej.');

    expect(endCards($this->scene)[0]['payload']['text'])->toEndWith('Pak platí: „Ve věcech o termínech jednej sama.“');
});

it('firemní výchozí dohoda, nad kterou nic obecnějšího není: pak se Bára zeptá', function () {
    $default = endAutonomy($this->scene, 'company', null, 'do_and_tell', 'appointments', 'default');
    endAutonomy($this->scene, 'company', null, 'do_and_tell', 'messages', 'default');

    endCall($this->scene, [[], ['rule_version_id' => $default]], 'Termíny mi už sama nepotvrzuj.');

    expect(endCards($this->scene)[0]['payload']['text'])->toBe('Přestanu se řídit: „Ve věcech o termínech jednej sama a dej vědět.“ Platí pro: celá firma. Pak se zeptám.');
});

it('končí dohoda o zprávách a potvrzení přijetí má vlastní: karta řekne, že ta platí dál', function () {
    $messages = endAutonomy($this->scene, 'company', null, 'do_and_tell', 'messages', 'default');
    endAutonomy($this->scene, 'company', null, 'do_and_tell', 'message_receipts', 'default');

    endCall($this->scene, [[], ['rule_version_id' => $messages]], 'Zákazníkům už sama nepiš.');

    expect(endCards($this->scene)[0]['payload']['text'])->toEndWith('Platí pro: celá firma. Pak platí: „Ve věcech o potvrzení, že jsi zprávu od zákazníka předala, jednej sama a dej vědět.“ Jinak se zeptám.');
});

it('končí „u peněz se ptej“ a na nabídky se ptá vlastní dohoda: karta řekne obě, zprávy o penězích pustí dohoda o zprávách', function () {
    endAutonomy($this->scene, 'company', null, 'do_and_tell', 'messages', 'default');
    $money = endAutonomy($this->scene, 'company', null, 'ask', 'money');
    endAutonomy($this->scene, 'company', null, 'ask', 'quote_follow_ups');

    endCall($this->scene, [[], ['rule_version_id' => $money]], 'Na peníze už se mě neptej.');

    expect(endCards($this->scene)[0]['payload']['text'])->toEndWith('Pak platí: „Ve věcech o připomínání odeslaných nabídek zákazníkům se nejdřív zeptej.“ '.END_OWN_TEXTS.' Jinak se zeptám.');
});

it('osobní dohoda bez oblasti: převezmou ji firemní dohody oblastí, ve zbytku se Bára zeptá', function () {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');
    endAutonomy($this->scene, 'company', null, 'do_and_tell', 'appointments', 'default');
    endAutonomy($this->scene, 'company', null, 'alone', 'messages', 'default');
    $own = endAutonomy($this->scene, 'person', $novak, 'ask', null);

    endCall($this->scene, [[], ['rule_version_id' => $own]], 'U Nováka už se mě na všechno neptej.');

    expect(endCards($this->scene)[0]['payload']['text'])->toBe('Přestanu se řídit: „Ve všem se nejdřív zeptej.“ Platí pro: Jan Novák, +420 777 888 999. '
        .'Pak platí: „Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv jednej sama.“ „Ve věcech o termínech jednej sama a dej vědět.“ Jinak se zeptám.');
});

it('okno zpráv: po ukončení platí výchozí okno z kódu, karta ho řekne větou dohody', function () {
    $window = Rules::id(Rules::agree($this->scene->company, 'initiation_window', 'company', null, Rules::COMPOSED, ['week' => [1 => [['09:00', '12:00']]]]));

    endCall($this->scene, [[], ['rule_version_id' => $window]], 'Zákazníkům piš zase kdykoli přes den.');

    expect(endCards($this->scene)[0]['payload']['text'])->toBe('Přestanu se řídit: „Zákazníkům sama piš jen po 09:00–12:00; jindy ne.“ Platí pro: celá firma. '
        .'Pak platí: „Zákazníkům sama piš jen po 08:00–18:00, út 08:00–18:00, st 08:00–18:00, čt 08:00–18:00, pá 08:00–18:00; jindy ne.“');
});

it('výpis řekne, která dohoda je výchozí a která vynucená', function () {
    $default = endAutonomy($this->scene, 'company', null, 'do_and_tell', 'appointments', 'default');
    $offers = Rules::id(Rules::agree($this->scene->company, 'free', 'company', null, END_OFFERS));

    $model = endCall($this->scene, [[]]);
    $rows = array_column(json_decode(explode("\n\n", endResults($model)[0][0], 2)[0], true)['body']['in_force'], null, 'id');

    expect([$rows[$default]['origin'], $rows[$default]['enforced']])->toBe(['default', true])
        ->and([$rows[$offers]['origin'], $rows[$offers]['enforced']])->toBe(['sentence', false]);
});

it('končí dohoda skupiny a pro roli platí jiná: karta i výsledek řeknou, že u takového člena platí ta', function () {
    $regular = endAutonomy($this->scene, 'group', 'regular', 'ask', 'appointments');
    endAutonomy($this->scene, 'role', 'customer', 'alone', 'appointments');

    $model = endCall($this->scene, [[], ['rule_version_id' => $regular]], 'Stálých se na termíny už neptej.');
    [$card] = endCards($this->scene);

    expect($card['payload']['text'])->toStartWith('Přestanu se řídit: „Ve věcech o termínech se nejdřív zeptej.“ Platí pro: ')
        ->toEndWith('. Pak se zeptám. Kdo má jinou dohodu pro svou roli nebo skupinu, u toho platí ta.')
        ->and(endResults($model)[1])->toBe([CardInResults::said($card['payload']['text']), false]);
});

it('dohoda skupiny bez jiné dohody pro roli nebo skupinu: věta o členech na kartě není', function () {
    $regular = endAutonomy($this->scene, 'group', 'regular', 'ask', 'appointments');
    endAutonomy($this->scene, 'role', 'customer', 'alone', 'money');

    endCall($this->scene, [[], ['rule_version_id' => $regular]], 'Stálých se na termíny už neptej.');

    expect(endCards($this->scene)[0]['payload']['text'])->toEndWith('. Pak se zeptám.');
});

it('zákazník „mluvím jen já“: karta nic nepřevezme, brána mu jednat sama nedovolí', function () {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');
    Appointments::ok(CompanyActions::run($this->scene->company, new SetReplyMode($novak, ReplyMode::Silent)));
    endAutonomy($this->scene, 'company', null, 'do_and_tell', 'appointments', 'default');
    $own = endAutonomy($this->scene, 'person', $novak, 'ask', 'appointments');

    endCall($this->scene, [[], ['rule_version_id' => $own]], 'U Nováka už se mě na termíny neptej.');

    expect(endCards($this->scene)[0]['payload']['text'])->toBe('Přestanu se řídit: „Ve věcech o termínech se nejdřív zeptej.“ Platí pro: Jan Novák, +420 777 888 999.');
});

// „Zeptej se“ v oblasti drží i zprávy vlastními slovy; po jejím konci je pustí dohoda o zprávách (review #2185 kolo 3 S1).
it('končí „zeptej se“ v oblasti: karta řekne dohodu o zprávách, která zprávy vlastními slovy pustí', function (string $area, ?string $messages, string $ends) {
    if ($messages !== null) {
        endAutonomy($this->scene, 'company', null, $messages, 'messages', 'default');
    }
    $asking = endAutonomy($this->scene, 'company', null, 'ask', $area);

    endCall($this->scene, [[], ['rule_version_id' => $asking]], 'Na tohle už se mě neptej.');

    expect(endCards($this->scene)[0]['payload']['text'])->toEndWith("se nejdřív zeptej.“ Platí pro: celá firma.{$ends}");
})->with([
    'peníze, zprávy sama' => ['money', 'do_and_tell', ' Pak platí: '.END_OWN_TEXTS.' Jinak se zeptám.'],
    'termíny, zprávy sama' => ['appointments', 'do_and_tell', ' Pak platí: '.END_OWN_TEXTS.' Jinak se zeptám.'],
    'peníze, bez dohody o zprávách' => ['money', null, ' Pak se zeptám.'],
    'peníze, i na zprávy se ptá' => ['money', 'ask', ' Pak se zeptám.'],
]);

it('končí osobní „zeptej se“: obecnější „zeptej se“ zprávy drží dál, povolení je pustí a karta řekne obě dohody', function (string $company, string $ends) {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');
    endAutonomy($this->scene, 'company', null, 'do_and_tell', 'messages', 'default');
    endAutonomy($this->scene, 'company', null, $company, 'appointments');
    $own = endAutonomy($this->scene, 'person', $novak, 'ask', 'appointments');

    endCall($this->scene, [[], ['rule_version_id' => $own]], 'U Nováka už se mě na termíny neptej.');

    expect(endCards($this->scene)[0]['payload']['text'])->toEndWith("+420 777 888 999. Pak platí: {$ends}");
})->with([
    'firma se ptá' => ['ask', '„Ve věcech o termínech se nejdřív zeptej.“'],
    'firma jedná sama' => ['do_and_tell', '„Ve věcech o termínech jednej sama a dej vědět.“ '.END_OWN_TEXTS],
]);

it('končí „zeptej se“ pro zákazníky a stálí mají vlastní dohodu o zprávách: karta řekne, že u nich platí ta', function () {
    endAutonomy($this->scene, 'group', 'regular', 'alone', 'messages');
    $asking = endAutonomy($this->scene, 'role', 'customer', 'ask', 'money');

    endCall($this->scene, [[], ['rule_version_id' => $asking]], 'Na peníze už se mě neptej.');

    expect(endCards($this->scene)[0]['payload']['text'])->toEndWith('. Pak se zeptám. Kdo má jinou dohodu pro svou roli nebo skupinu, u toho platí ta.');
});

/** Dohoda „nikdy nezahajuj“ v oblasti `$topic`: zákaz, nebo jeho zrušení. */
function endInitiation(Appointments $scene, string $scopeType, ?string $scopeId, bool $forbids, string $topic): string
{
    return Rules::id(Rules::agree($scene->company, 'never_initiate', $scopeType, $scopeId, Rules::COMPOSED, ['forbids' => $forbids, 'topic' => $topic]));
}

// Připomínání nabídek je i o penězích (#56): po konci výjimky o něm rozhodne zákaz o penězích.
it('končí „nabídky připomínej“: karta řekne zákaz o penězích, který o nich začne platit', function () {
    endInitiation($this->scene, 'company', null, true, 'money');
    $exception = endInitiation($this->scene, 'company', null, false, 'quote_follow_ups');

    endCall($this->scene, [[], ['rule_version_id' => $exception]], 'Nabídky už sama nepřipomínej.');

    expect(endCards($this->scene)[0]['payload']['text'])->toBe('Přestanu se řídit: „Zákaz zahajovat zprávy o připomínání odeslaných nabídek zákazníkům tu neplatí.“ Platí pro: celá firma. Pak platí: „Sama nezahajuj zprávy o penězích.“');
});

it('končí „nabídky připomínej“ pro stálé a zákazníci mají zákaz o penězích: karta řekne, že u nich platí ten', function () {
    endInitiation($this->scene, 'role', 'customer', true, 'money');
    $exception = endInitiation($this->scene, 'group', 'regular', false, 'quote_follow_ups');

    endCall($this->scene, [[], ['rule_version_id' => $exception]], 'Stálým už nabídky sama nepřipomínej.');

    expect(endCards($this->scene)[0]['payload']['text'])->toEndWith('Kdo má jinou dohodu pro svou roli nebo skupinu, u toho platí ta.');
});

it('končí samostatnost v připomínání nabídek: převezme ji dohoda o penězích, karta ji řekne', function () {
    endAutonomy($this->scene, 'company', null, 'do_and_tell', 'money');
    $own = endAutonomy($this->scene, 'company', null, 'do_and_tell', 'quote_follow_ups', 'default');

    endCall($this->scene, [[], ['rule_version_id' => $own]], 'Na nabídky se mě zase ptej.');

    expect(endCards($this->scene)[0]['payload']['text'])->toEndWith('Platí pro: celá firma. Pak platí: „Ve věcech o vystavení faktur, jejich odeslání zákazníkovi a připomínání nabídek jednej sama a dej vědět.“');
});

it('končí „u peněz se ptej“ u Nováka: karta řekne, že připomínat nabídky mu Bára zase začne sama', function () {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');
    endAutonomy($this->scene, 'company', null, 'do_and_tell', 'quote_follow_ups', 'default');
    $asking = endAutonomy($this->scene, 'person', $novak, 'ask', 'money');

    endCall($this->scene, [[], ['rule_version_id' => $asking]], 'U Nováka už se mě na peníze neptej.');

    expect(endCards($this->scene)[0]['payload']['text'])->toEndWith('+420 777 888 999. Pak platí: „Ve věcech o připomínání odeslaných nabídek zákazníkům jednej sama a dej vědět.“ Jinak se zeptám.');
});
