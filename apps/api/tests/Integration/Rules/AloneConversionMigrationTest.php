<?php

use App\Domain\Actions\Rejection;
use App\Domain\Company\Actions\ChooseAssistantPair;
use App\Domain\Company\Company;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Withdrawals\System\SystemWithdrawal;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\Kinds\Notify\NotifyKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\InsertRow;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
/*
 * Převod úrovně `alone` (ADR 0051, oddíl Převod `alone`; scénář 50; #2537). Dohody v původním tvaru jsou surové řádky
 * pod schématem před migrací; po migraci o nich rozhoduje dnešní kód. Sloupec „Dnes“ tabulky v ADR je chování před
 * převodem (drží ho charakterizační testy z #2536), tady se ověřuje, že po převodu rozhodnutí vyjde stejně. Tytéž
 * dohody v novém tvaru posílají skutečnou zprávu a oznámení v `CombinedScopeTemplateNoticeTest`,
 * `CombinedScopeGateNoticeTest` a `QuoteFollowUpTest`.
 *
 * Firma A: nabídky a termíny `alone`, Novák nabídky `do_and_tell`, Dvořák nabídky `ask`, ostatní výchozí dohody.
 * Firma B: `alone` ve všem a novější užší výchozí dohody `do_and_tell`. Firma C: bez `alone`.
 *
 * | Případ | Před převodem | Po převodu |
 * |---|---|---|
 * | A, zpráva o nabídce zahájená Bárou, zákazník bez vlastní dohody | odejde, bez oznámení | povoleno, jen deník |
 * | A, Novák `do_and_tell` | odejde, oznámení | povoleno, oznámení (výslovné `notify` `alert`) |
 * | A, Dvořák `ask` | karta s push | zeptá se, oznámení |
 * | A, úkon z brány o termínech | provede se, oznámení i přes `alone` | povoleno, oznámení (zúžená dohoda se ho netýká) |
 * | B, zpráva v oblasti s užší novější `do_and_tell` | odejde, oznámení | povoleno, oznámení |
 * | B, zpráva v oblasti bez vlastní dohody | odejde, bez oznámení | povoleno, jen deník |
 * | B, úkon z brány o termínech | oznámení | povoleno, oznámení |
 * | C | `do_and_tell` dá vědět | `act`, žádná dohoda `notify`, oznámení |
 */

use Tests\Support\CompanyActions;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;

uses(CleanDatabase::class);

const TWO_LEVELS = '2027_02_28_100000_two_autonomy_levels_and_notify';

const OLD_LEVEL_CARDS = '2027_02_28_100100_withdraw_rule_cards_with_old_autonomy_levels';

/** Firma s výchozími dohodami, jak je zapíše registrace. */
function companyWithDefaults(string $name): Company
{
    $company = Companies::create($name);
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        Rules::id(CompanyActions::run($company, $agreement, actor: Rules::tradesman($company)));
    }

    return $company;
}

/** Přepíše platnou dohodu o samostatnosti firmy v oblasti `$area` na úroveň a větu ze starého schématu. */
function oldCompanyLevel(Company $company, string $area, string $level, string $sentence): void
{
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('alter table rule_versions disable trigger user');
    $owner->update("update rule_versions set params = jsonb_set(params, '{level}', to_jsonb(?::text)), canonical_sentence = ? where company_id = ? and kind = 'autonomy' and params->>'topic' = ?", [$level, $sentence, $company->id, $area]);
    $owner->statement('alter table rule_versions enable trigger user');
}

/** Surová dohoda o samostatnosti ve starém tvaru; `$area` `null` je „ve všem“. */
function oldAutonomy(Company $company, string $level, ?string $area, string $sentence, string $scopeType = 'company', ?string $scopeId = null, string $since = '2026-11-01 00:00+00', ?string $signedBy = null): string
{
    $row = [...Rules::row($company, Rules::identity($company), 'autonomy', $sentence, "[{$since},)", $scopeType, $scopeId), 'params' => json_encode(['level' => $level, ...($area === null ? [] : ['topic' => $area])]), ...($signedBy === null ? [] : ['signed_key_fingerprint' => $signedBy])];
    Rules::run($company, new InsertRow('rule_versions', $row));

    return $row['id'];
}

/** @return list<array{string, string, ?string, string, string}> druh, rozsah, oblast, úroveň nebo hodnota (se zúžením), věta */
function agreementsAfter(Company $company): array
{
    $rows = DB::connection(Connections::OWNER)->select("select kind, scope_type, params, canonical_sentence from rule_versions where company_id = ? and kind in ('autonomy', 'notify') and upper_inf(valid_during) order by kind, scope_type, params->>'topic' nulls first", [$company->id]);

    return array_map(function (object $row): array {
        $params = json_decode((string) $row->params, true);

        return [$row->kind, $row->scope_type, $params['topic'] ?? null, ($params['level'] ?? $params['mode']).(($params['initiated_only'] ?? false) ? ' initiated_only' : ''), $row->canonical_sentence];
    }, $rows);
}

function convertedDecision(Company $company, Act $act): Decision
{
    return CompanyContext::run($company->id, fn (): Decision => app(Authorization::class)->decide($act));
}

// Test, který spadne mezi návratem migrace a jejím novým během, nesmí nechat staré schéma dalším testům.
afterEach(function () {
    if (! str_contains((string) DB::connection(Connections::OWNER)->scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'rule_versions_enforced_overlap'"), 'notify')) {
        OwnerMigration::up(TWO_LEVELS);
    }
});

it('firma s alone: po převodu rozhoduje každý řádek tabulky stejně jako před ním', function () {
    $a = companyWithDefaults('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '+420601000001');
    $dvorak = People::create($a, 'Petr Dvořák', '+420601000002');
    $svoboda = People::create($a, 'Eva Svobodová', '+420601000003');
    OwnerMigration::down(TWO_LEVELS);
    oldCompanyLevel($a, 'quote_follow_ups', 'alone', 'Ve věcech o připomínání odeslaných nabídek zákazníkům jednej sama.');
    oldCompanyLevel($a, 'appointments', 'alone', 'Ve věcech o termínech jednej sama.');
    oldAutonomy($a, 'do_and_tell', 'quote_follow_ups', 'Ve věcech o připomínání odeslaných nabídek zákazníkům jednej sama a dej vědět.', 'person', $novak);
    oldAutonomy($a, 'ask', 'quote_follow_ups', 'Ve věcech o připomínání odeslaných nabídek zákazníkům se nejdřív zeptej.', 'person', $dvorak);

    OwnerMigration::up(TWO_LEVELS);

    $offer = fn (string $person): Decision => convertedDecision($a, Rules::initiatedMessage('quote_follow_ups', null, false, $person));
    $hold = fn (string $person): Decision => convertedDecision($a, Rules::ofArea('appointments', $person));
    expect([$offer($svoboda)->execution, $offer($svoboda)->inform])->toBe([Execution::Allow, Inform::Log])
        ->and([$offer($novak)->execution, $offer($novak)->inform])->toBe([Execution::Allow, Inform::Alert])
        ->and([$offer($dvorak)->execution, $offer($dvorak)->inform])->toBe([Execution::RequireApproval, Inform::Alert])
        ->and([$hold($svoboda)->execution, $hold($svoboda)->inform])->toBe([Execution::Allow, Inform::Alert])
        ->and([$hold($novak)->execution, $hold($novak)->inform])->toBe([Execution::Allow, Inform::Alert])
        // Zpráva o termínu zahájená Bárou: firma měla termíny `alone`.
        ->and(convertedDecision($a, Rules::initiatedMessage('appointments', null, false, $svoboda))->inform)->toBe(Inform::Log)
        ->and(agreementsAfter($a))->toContain(
            ['autonomy', 'company', 'appointments', 'act', 'Ve věcech o termínech jednej sama.'],
            ['autonomy', 'company', 'quote_follow_ups', 'act', 'Ve věcech o připomínání odeslaných nabídek zákazníkům jednej sama.'],
            ['autonomy', 'person', 'quote_follow_ups', 'act', 'Ve věcech o připomínání odeslaných nabídek zákazníkům jednej sama.'],
            ['autonomy', 'person', 'quote_follow_ups', 'ask', 'Ve věcech o připomínání odeslaných nabídek zákazníkům se nejdřív zeptej.'],
            ['notify', 'company', 'appointments', 'log initiated_only', 'O zprávách o termínech, které zákazníkům píšeš sama, mi nedávej vědět.'],
            ['notify', 'company', 'quote_follow_ups', 'log initiated_only', 'O připomínkách nabídek, které zákazníkům píšeš sama, mi nedávej vědět.'],
            ['notify', 'company', 'messages', 'alert initiated_only', 'O ostatních zprávách, které zákazníkům píšeš sama, mi dávej vědět.'],
            ['notify', 'person', 'quote_follow_ups', 'alert initiated_only', 'O připomínkách nabídek, které zákazníkům píšeš sama, mi dávej vědět.'],
        )
        // Každá platná dohoda o samostatnosti má právě jednu dohodu o komunikaci na témž rozsahu a oblasti.
        ->and(array_map(fn (array $row): array => [$row[1], $row[2]], array_values(array_filter(agreementsAfter($a), fn (array $row): bool => $row[0] === 'notify'))))
        ->toBe(array_map(fn (array $row): array => [$row[1], $row[2]], array_values(array_filter(agreementsAfter($a), fn (array $row): bool => $row[0] === 'autonomy'))));
});

it('nová dohoda o komunikaci přebírá původ a potvrzení dohody, ze které vznikla, a platí stejně dlouho jako ona', function () {
    $a = Companies::create('Hájek podlahy');
    OwnerMigration::down(TWO_LEVELS);
    $source = oldAutonomy($a, 'alone', 'money', 'Ve věcech o vystavení faktur, jejich odeslání zákazníkovi a připomínání nabídek jednej sama.');
    // Ukončená verze o jiné oblasti: dohodu o komunikaci dostane jen to, co při převodu platí.
    $ended = [...Rules::row($a, Rules::identity($a), 'autonomy', 'Ve věcech o termínech jednej sama a dej vědět.', '[2026-10-01 00:00+00,2026-10-02 00:00+00)'), 'params' => json_encode(['level' => 'do_and_tell', 'topic' => 'appointments'])];
    Rules::run($a, new InsertRow('rule_versions', $ended));

    OwnerMigration::up(TWO_LEVELS);

    $owner = DB::connection(Connections::OWNER);
    $old = $owner->selectOne('select origin, confirmed_by, confirmed_at, params from rule_versions where id = ?', [$source]);
    $twin = $owner->selectOne("select v.origin, v.confirmed_by, v.confirmed_at, v.params, v.supersedes_id, v.valid_during = (select o.valid_during from rule_versions o where o.id = ?) as same_validity, r.state, r.version from rule_versions v join rules r on r.id = v.rule_id where v.company_id = ? and v.kind = 'notify' and v.params->>'topic' = 'money'", [$source, $a->id]);
    expect([$twin->origin, $twin->confirmed_by, $twin->confirmed_at])->toBe([$old->origin, $old->confirmed_by, $old->confirmed_at])
        ->and(json_decode((string) $twin->params, true))->toEqual(['mode' => 'log', 'topic' => 'money', 'initiated_only' => true])
        ->and(json_decode((string) $old->params, true))->toEqual(['level' => 'act', 'topic' => 'money'])
        ->and([$twin->supersedes_id, $twin->same_validity, $twin->state, $twin->version])->toBe([null, true, 'active', 1])
        ->and($owner->table('rule_versions')->where('company_id', $a->id)->where('kind', 'notify')->count())->toBe(1);
});

// Review kolo 1, S1: u těchhle tří tříd samostatnost před převodem mlčela, Bára se ptala a řemeslník o kartě věděl.
// Informování u „zeptej se“ dnes nikdo nečte; push ho začne číst v etapě 4 (#2539) a karta nesmí ztichnout.
it('zeptej se a převedené ticho: řemeslník se dozví dál', function (Closure $act) {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '+420601000001');
    $silent = People::create($a, 'Petr Dvořák', '+420601000002');
    CompanyActions::run($a, new SetReplyMode($silent, ReplyMode::Silent));
    OwnerMigration::down(TWO_LEVELS);
    oldAutonomy($a, 'alone', 'quote_follow_ups', 'Ve věcech o připomínání odeslaných nabídek zákazníkům jednej sama.');

    OwnerMigration::up(TWO_LEVELS);

    $offer = fn (string $person, bool $signature = false): Decision => convertedDecision($a, Rules::initiatedMessage('quote_follow_ups', null, false, $person, needsSignedAgreement: $signature));
    $decision = $act($offer, $novak, $silent);
    expect([$decision->execution, $decision->inform])->toBe([Execution::RequireApproval, Inform::Alert])
        // Tatáž zpráva zákazníkovi firmy bez podpisu: Bára píše sama a převedené ticho platí.
        ->and([$offer($novak)->execution, $offer($novak)->inform])->toBe([Execution::Allow, Inform::Log]);
})->with([
    'zákazník „mluvím jen já“' => [fn (Closure $offer, string $novak, string $silent): Decision => $offer($silent)],
    'člověk mimo firmu' => [fn (Closure $offer): Decision => $offer(People::create(Companies::create('Svoboda stavby'), 'Petr Svoboda', '+420602111222'))],
    'úkon s podpisem při nepodepsané dohodě' => [fn (Closure $offer, string $novak): Decision => $offer($novak, true)],
]);

it('podepsaná alone: nová dohoda o komunikaci nese její podpis a úkon s podpisem ztiší dál', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '+420601000001');
    $key = hash('sha256', 'klíč zařízení');
    OwnerMigration::down(TWO_LEVELS);
    oldAutonomy($a, 'alone', 'quote_follow_ups', 'Ve věcech o připomínání odeslaných nabídek zákazníkům jednej sama.', signedBy: $key);

    OwnerMigration::up(TWO_LEVELS);

    $decision = convertedDecision($a, Rules::initiatedMessage('quote_follow_ups', null, false, $novak, needsSignedAgreement: true));
    expect([$decision->execution, $decision->inform])->toBe([Execution::Allow, Inform::Log])
        ->and(DB::connection(Connections::OWNER)->scalar("select signed_key_fingerprint from rule_versions where company_id = ? and kind = 'notify'", [$a->id]))->toBe($key);
});

// Převod skládá větu v SQL; tady se drží u znění, které pro tytéž parametry skládá druh (review #2562 B1).
it('věta z převodu je v každé oblasti i bez ní stejná, jakou pro tytéž parametry složí druh', function () {
    $a = Companies::create('Hájek podlahy');
    $areas = app(MessageAreas::class)->names();
    OwnerMigration::down(TWO_LEVELS);
    oldAutonomy($a, 'alone', null, 'Ve všem jednej sama.');
    foreach ($areas as $index => $area) {
        oldAutonomy($a, $index % 2 === 0 ? 'alone' : 'do_and_tell', $area, 'Ve věcech jednej sama.');
    }

    OwnerMigration::up(TWO_LEVELS);

    $converted = array_values(array_filter(agreementsAfter($a), fn (array $row): bool => $row[0] === 'notify'));
    $composed = CompanyContext::run($a->id, fn (): array => array_map(fn (array $row): string => app(NotifyKind::class)->sentence(['mode' => explode(' ', $row[3])[0], 'initiated_only' => true, ...($row[2] === null ? [] : ['topic' => $row[2]])]), $converted));
    expect(array_column($converted, 4))->toBe($composed)
        ->and($converted)->toHaveCount(count($areas) + 1)
        ->and($composed)->toContain('O zprávách s podklady, které účetní píšeš sama, mi dávej vědět.', 'O zprávách, které zákazníkům píšeš sama, mi nedávej vědět.');
});

it('firma s alone ve všem a novější užší dohodou: v užší oblasti oznámení, jinde jen deník, úkon z brány oznámení', function () {
    $b = companyWithDefaults('Novotný elektro');
    $person = People::create($b, 'Jan Novák', '+420601000001');
    OwnerMigration::down(TWO_LEVELS);
    oldAutonomy($b, 'alone', null, 'Ve všem jednej sama.', since: '2026-10-01 00:00+00');

    OwnerMigration::up(TWO_LEVELS);

    $message = fn (string $area): Decision => convertedDecision($b, Rules::initiatedMessage($area, null, false, $person));
    expect([$message('quote_follow_ups')->execution, $message('quote_follow_ups')->inform])->toBe([Execution::Allow, Inform::Alert])
        ->and([$message('accountant_pack')->execution, $message('accountant_pack')->inform])->toBe([Execution::Allow, Inform::Log])
        ->and(convertedDecision($b, Rules::ofArea('appointments', $person))->inform)->toBe(Inform::Alert)
        ->and(convertedDecision($b, Rules::ofArea('accountant_pack', $person))->inform)->toBe(Inform::Alert)
        ->and(agreementsAfter($b))->toContain(
            ['autonomy', 'company', null, 'act', 'Ve všem jednej sama.'],
            ['notify', 'company', null, 'log initiated_only', 'O zprávách, které zákazníkům píšeš sama, mi nedávej vědět.'],
            ['notify', 'company', 'quote_follow_ups', 'alert initiated_only', 'O připomínkách nabídek, které zákazníkům píšeš sama, mi dávej vědět.'],
        );
});

it('firma bez alone: do_and_tell je act bez „a dej vědět“, dohoda o komunikaci nevznikne a ukončené verze se převedou taky', function () {
    $c = companyWithDefaults('Veselý malby');
    $with = Companies::create('Hájek podlahy');
    OwnerMigration::down(TWO_LEVELS);
    $before = agreementsAfter($c);
    oldAutonomy($with, 'alone', 'money', 'Ve věcech o vystavení faktur, jejich odeslání zákazníkovi a připomínání nabídek jednej sama.');
    $ended = [...Rules::row($c, Rules::identity($c), 'autonomy', 'Ve věcech o penězích jednej sama.', '[2026-10-01 00:00+00,2026-10-02 00:00+00)'), 'params' => json_encode(['level' => 'alone', 'topic' => 'money'])];
    Rules::run($c, new InsertRow('rule_versions', $ended));

    OwnerMigration::up(TWO_LEVELS);

    $levels = array_column(DB::connection(Connections::OWNER)->select("select distinct params->>'level' as level from rule_versions where kind = 'autonomy' order by 1"), 'level');
    expect($before)->toContain(['autonomy', 'company', 'appointments', 'do_and_tell', 'Ve věcech o termínech jednej sama a dej vědět.'])
        ->and(agreementsAfter($c))->toContain(['autonomy', 'company', 'appointments', 'act', 'Ve věcech o termínech jednej sama.'])
        ->and(array_filter(agreementsAfter($c), fn (array $row): bool => $row[0] === 'notify'))->toBe([])
        ->and($levels)->toBe(['act', 'ask']);
});

it('věta nové dohody mluví o parťákovi v jeho rodě', function () {
    $a = Companies::create('Hájek podlahy');
    CompanyActions::run($a, new ChooseAssistantPair('tomas'), actor: Rules::tradesman($a));
    OwnerMigration::down(TWO_LEVELS);
    oldAutonomy($a, 'alone', 'money', 'Ve věcech o vystavení faktur, jejich odeslání zákazníkovi a připomínání nabídek jednej sama.');

    OwnerMigration::up(TWO_LEVELS);

    expect(agreementsAfter($a))->toContain(['notify', 'company', 'money', 'log initiated_only', 'O zprávách o penězích, které zákazníkům píšeš sám, mi nedávej vědět.']);
});

it('návrat migrace vrátí alone i do_and_tell s větami a dohody o komunikaci smaže', function () {
    $a = Companies::create('Hájek podlahy');
    OwnerMigration::down(TWO_LEVELS);
    oldAutonomy($a, 'alone', 'money', 'Ve věcech o vystavení faktur, jejich odeslání zákazníkovi a připomínání nabídek jednej sama.');
    $everything = Companies::create('Novotný elektro');
    oldAutonomy($everything, 'alone', null, 'Ve všem jednej sama.');
    $before = agreementsAfter($a);
    OwnerMigration::up(TWO_LEVELS);

    OwnerMigration::down(TWO_LEVELS);

    expect(agreementsAfter($a))->toBe($before)
        ->and(agreementsAfter($everything))->toBe([['autonomy', 'company', null, 'alone', 'Ve všem jednej sama.']])
        ->and($before)->toContain(['autonomy', 'company', 'money', 'alone', 'Ve věcech o vystavení faktur, jejich odeslání zákazníkovi a připomínání nabídek jednej sama.'])
        ->and(DB::connection(Connections::OWNER)->table('rule_versions')->where('kind', 'notify')->count())->toBe(0)
        ->and((string) DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'rule_versions_enforced_overlap'"))->not->toContain('notify');
});

// Zakladatel 27. 12. 2026: „Stáhnout při převodu (Recommended)“.
it('čekající karta s návrhem dohody na staré úrovni se při převodu stáhne; karta s úrovní, kterou kód zná, čeká dál', function (string $level) {
    $company = Companies::create('Hájek podlahy');
    $card = fn (array $params): string => Proposals::approval($company, Proposals::room($company), ['type' => AgreeRuleCommand::NAME, 'input' => ['kind' => 'autonomy', 'scope_type' => 'company', 'sentence' => 'Dělej to sama.', 'params' => $params]], text: null);
    $old = $card(['level' => 'act', 'area' => 'appointments']);
    $known = $card(['level' => 'act', 'area' => 'messages']);
    $decided = $card(['level' => 'act', 'area' => 'papers']);
    $owner = DB::connection(Connections::OWNER);
    $owner->update("update proposals set payload = jsonb_set(payload, '{command,input,params,level}', to_jsonb(?::text)) where id in (?, ?)", [$level, $old, $decided]);
    Proposals::answer($company, Proposals::tradesman($company), $decided, ['decision' => 'decline']);

    OwnerMigration::up(OLD_LEVEL_CARDS);
    OwnerMigration::up(OLD_LEVEL_CARDS);

    $after = fn (string $id): array => [Proposals::load($company, $id)->status, Proposals::load($company, $id)->withdrawal['reason'] ?? null];
    expect($after($old))->toBe([ProposalStatus::Withdrawn, SystemWithdrawal::NAME])
        ->and($after($known))->toBe([ProposalStatus::Pending, null])
        ->and($after($decided)[0])->not->toBe(ProposalStatus::Withdrawn)
        ->and((string) $owner->scalar("select relforcerowsecurity from pg_class where relname = 'proposals'"))->toBe('1');
})->with(['„sama“ bez oznámení' => ['alone'], '„udělej a dej vědět“' => ['do_and_tell']]);

// Review kolo 1, L5: migrace čte výsledek akce. Odmítnutí akce tu vyvolá čtení karty uvnitř akce.
it('stažení karty, které akce odmítne, převod zastaví a karta čeká na další běh; kartu rozhodnutou mezitím přeskočí', function () {
    $company = Companies::create('Hájek podlahy');
    $card = Proposals::approval($company, Proposals::room($company), ['type' => AgreeRuleCommand::NAME, 'input' => ['kind' => 'autonomy', 'scope_type' => 'company', 'sentence' => 'Dělej to sama.', 'params' => ['level' => 'act', 'area' => 'appointments']]], text: null);
    DB::connection(Connections::OWNER)->update("update proposals set payload = jsonb_set(payload, '{command,input,params,level}', '\"alone\"') where id = ?", [$card]);
    $refuse = fn (string $code) => Proposal::retrieved(fn () => throw new Rejection($code, 'Tenhle návrh teď stáhnout nejde.'));

    $refuse('withdraw_not_allowed');
    expect(fn () => OwnerMigration::up(OLD_LEVEL_CARDS))->toThrow(RuntimeException::class, "Kartu {$card} s návrhem dohody na staré úrovni se nepodařilo stáhnout: Tenhle návrh teď stáhnout nejde.");
    Proposal::flushEventListeners();
    $refuse('already_decided');
    OwnerMigration::up(OLD_LEVEL_CARDS);
    Proposal::flushEventListeners();

    expect(Proposals::load($company, $card)->status)->toBe(ProposalStatus::Pending);
    OwnerMigration::up(OLD_LEVEL_CARDS);
    expect(Proposals::load($company, $card)->status)->toBe(ProposalStatus::Withdrawn);
});
