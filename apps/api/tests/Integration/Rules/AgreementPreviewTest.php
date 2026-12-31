<?php

use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Jobs\Job;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Crossings;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Initiator;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Authorization\Topic;
use App\Domain\Rules\Kinds\Activity\ActivityKind;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Kinds\BriefingTime\BriefingTimeKind;
use App\Domain\Rules\Kinds\CustomerReplies\CustomerRepliesKind;
use App\Domain\Rules\Kinds\Free\FreeKind;
use App\Domain\Rules\Kinds\InitiationWindow\InitiationWindowKind;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateKind;
use App\Domain\Rules\Kinds\Notify\NotifyKind;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Kinds\Tone\ToneKind;
use App\Domain\Rules\Kinds\WeekendReminders\WeekendRemindersKind;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Arr;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Náhled dohody slibuje jen to, co po zápisu opravdu platí (ADR 0051, #2538): pro stejný výchozí stav rozhodne
 * `Authorization` nad náhledem totéž, co po skutečném zápisu, a platí tytéž dohody.
 *
 * Dohody jsou náhodné ze všech druhů v registru a na všech jejich rozsazích; semínko je pevné a při pádu se vypíše i
 * s dohodou, u které se výsledek rozešel. Jiné semínko: `PREVIEW_SEED`. Nový druh bez parametrů v `previewParams()` test shodí.
 */

uses(CleanDatabase::class);

/** @return array<string, mixed> náhodné parametry druhu, jak je pošle volající */
function previewParams(RuleKind $kind): array
{
    $pick = fn (array $values): mixed => $values[mt_rand(0, count($values) - 1)];
    // Polovina bez oblasti: ukončit odporující dohodu umí jen širší.
    $area = $pick([true, false]) ? null : $pick(app(MessageAreas::class)->names());
    $yes = $pick([true, false]);

    return match ($kind->name()) {
        ActivityKind::NAME => ['activity' => 'accountant_pack', 'enabled' => $yes],
        AutonomyKind::NAME => ['level' => $pick(['act', 'ask']), ...($area === null ? [] : ['area' => $area])],
        BriefingTimeKind::NAME => ['morning' => $pick(['06:00', '07:30']), 'evening' => $pick(['17:00', '19:00'])],
        CustomerRepliesKind::NAME => ['show_first' => $yes],
        InitiationWindowKind::NAME => ['week' => [$pick([1, 5]) => [['09:00', '17:00']]]],
        NeverInitiateKind::NAME => ['forbids' => $yes, ...($area === null ? [] : ['topic' => $area])],
        NotifyKind::NAME => ['mode' => $pick(['alert', 'quiet', 'log']), 'initiated_only' => $yes, ...($area === null ? [] : ['about' => $area])],
        WeekendRemindersKind::NAME => ['allowed' => $yes],
        FreeKind::NAME, ToneKind::NAME => [],
        default => throw new LogicException("Druh {$kind->name()} nemá v testu náhledu parametry, doplň je."),
    };
}

/**
 * Rozhodnutí o všem, co Bára sama od sebe dělá, nad dohodami `$rules`: v každé oblasti a pro každý cíl, k tomu skutečné
 * zprávy do každé místnosti, jak je skládá odesílání (každá šablona z registru, vlastní slova, odpověď), i s dohodami, které
 * o tom mluvily, a seznam platných dohod.
 *
 * @param  list<Target|null>  $targets
 * @param  list<string>  $rooms
 * @return array{decisions: array<string, mixed>, agreements: list<string>}
 */
function previewBehavior(RulesInEffect $rules, array $targets, array $rooms, EntityRef $job): array
{
    $areas = app(MessageAreas::class);
    $acts = [];
    foreach ($targets as $at => $target) {
        $on = $target === null ? [] : [$target];
        foreach ($areas->names() as $area) {
            foreach (Effect::cases() as $effect) {
                $acts["{$at} {$area} {$effect->value}"] = new Act($effect, Initiator::Assistant, $area, $effect === Effect::Outward ? [new Topic($area, trusted: true)] : [], $on, $areas->autonomySigned($area));
            }
            $acts["{$at} {$area} vlastní slova"] = new Act(Effect::Outward, Initiator::Assistant, $areas->ownTexts(), [new Topic($area, trusted: false)], $on);
        }
        $acts["{$at} odpověď"] = new Act(Effect::Outward, Initiator::Customer, null, [], $on);
    }
    $messages = app(MessageActs::class);
    foreach ($rooms as $at => $room) {
        // Zakázka patří zákazníkovi první místnosti.
        foreach (['bez zakázky' => null, ...($at === 0 ? ['se zakázkou' => $job] : [])] as $with => $about) {
            foreach (array_keys(app(MessageTemplates::class)->all()) as $template) {
                $acts["místnost {$at} {$template} {$with}"] = $messages->initiated($room, [], (string) $template, null, $about, false);
            }
            foreach ([null, ...$areas->names()] as $topic) {
                $acts["místnost {$at} vlastní slova {$topic} {$with}"] = $messages->initiated($room, [], null, $topic, $about, true);
            }
        }
        $acts["místnost {$at} složená bez šablony"] = $messages->initiated($room, [], null, null, null, false);
        $acts["místnost {$at} odpověď"] = $messages->reply($room, []);
    }
    // `jsonb` klíče parametrů přerovná.
    $said = fn (RuleInEffect $rule): string => "{$rule->kind} {$rule->scopeType}:{$rule->scopeId} {$rule->sentence} ".json_encode([Arr::sortRecursive($rule->params), $rule->signed, $rule->settles]);
    $told = fn (Decision $decision): array => [$decision->execution->value, $decision->inform->value, array_map(
        fn (Reason $reason): array => [$said($reason->rule), $reason->overruled, $reason->conflicts], $decision->reasons)];
    // Stejný úkon stačí jednou: šablony téže oblasti a tématu se neliší.
    $acts = array_filter($acts, function (Act $act) use (&$seen): bool {
        $key = serialize($act);

        return ! isset($seen[$key]) && $seen[$key] = true;
    });
    // `decideAll` čte cíle jen prvního úkonu: najednou jdou jen úkony s týmiž cíli.
    $decided = [];
    foreach (collect(array_keys($acts))->groupBy(fn (string $name): string => serialize($acts[$name]->targets))->toArray() as $names) {
        $decided += array_combine($names, array_map($told, app(Authorization::class, ['rules' => $rules])->decideAll(array_map(fn (string $name): Act => $acts[$name], $names))));
    }
    $agreements = array_map($said, $rules->ranked());
    sort($agreements);

    return ['decisions' => $decided, 'agreements' => $agreements];
}

/** @return list<array{RuleKind, string}> každý druh v registru s každým typem svého rozsahu */
function previewPairs(): array
{
    return array_merge(...array_map(fn (RuleKind $kind): array => array_map(fn (string $type): array => [$kind, $type], $kind->scopeTypes()), array_values(app(RuleKinds::class)->all())));
}

/**
 * Dohoda z registru druhů s náhodnými parametry: postupně každý druh na každém svém rozsahu. Každá druhá je náhodná o tom, co Bára smí, a jen pro firmu nebo
 * jednoho člověka, ať se dohody potkávají: nahrazují se, ukončují a kříží.
 *
 * @param  array<string, non-empty-list<string|null>>  $scopes
 */
function previewRandom(array $scopes, int $case): AgreeRule
{
    $close = $case % 2 === 1;
    $pairs = array_values(array_filter(previewPairs(), fn (array $pair): bool => ! $close
        || (in_array($pair[0]->name(), [AutonomyKind::NAME, NeverInitiateKind::NAME, NotifyKind::NAME], true) && in_array($pair[1], ['company', 'person'], true))));
    [$kind, $type] = $pairs[$close ? mt_rand(0, count($pairs) - 1) : intdiv($case, 2) % count($pairs)];

    return new AgreeRule($kind->name(), $type, $scopes[$type][$close ? 0 : mt_rand(0, count($scopes[$type]) - 1)], 'Věta '.($case % 7).'.', 'sentence', previewParams($kind));
}

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->novak = People::create($this->company, 'Jan Novák', '+420601000001');
    $dvorak = People::create($this->company, 'Petr Dvořák', '+420601000002');
    // „Mluvím jen já“: povolení pro něj neplatí (`grantable: false`), zákaz ano.
    $silent = People::create($this->company, 'Eva Tichá', '+420601000003');
    expect(CompanyActions::run($this->company, new SetReplyMode($silent, ReplyMode::Silent))->ok())->toBeTrue();
    $this->job = Jobs::create($this->company, $this->novak, 'Koupelna');
    $this->scopes = ['company' => [null], 'role' => ['customer', 'shop'], 'group' => ['new', 'regular'], 'person' => [$this->novak, $dvorak, $silent], 'job' => [$this->job]];
    $this->rooms = array_map(fn (string $phone): string => (string) Rooms::sms($this->company, $phone, 'Dobrý den.')->roomId, ['+420601000001', '+420601000003']);
    $this->targets = [null, new Target(Person::ref($this->novak), Relation::Recipient), new Target(Person::ref($dvorak), Relation::Recipient), new Target(Person::ref($silent), Relation::Recipient), new Target(Job::ref($this->job), Relation::Subject)];
});

it('Bára po zápisu rozhoduje přesně tak, jak řekl náhled', function () {
    $seed = (int) (getenv('PREVIEW_SEED') ?: 2538);
    mt_srand($seed);
    $happened = ['nahradila' => 0, 'ukončila' => 0, 'střet rozhodnutý' => 0, 'nic nezměnila' => 0];

    for ($case = 0; $case < 200; $case++) {
        $this->travel(1)->minutes();
        $rule = previewRandom($this->scopes, $case);
        [$rule, $preview, $promised, $before, $was, $nothing] = CompanyContext::run($this->company->id, function () use ($rule): array {
            $before = app(RulesInEffect::class)->everything();
            $first = AgreementPreview::of([$rule])->agreements[0];
            $kept = $first->same === null ? [] : app(RulesInEffect::class)->settledWith($first->same);
            $nothing = $first->ended === [] && app(Crossings::class)->changesNothing($rule, app(RulesInEffect::class), $first->same);
            $was = ! $nothing ? null : previewBehavior(app(RulesInEffect::class), $this->targets, $this->rooms, Job::ref($this->job));
            // Nesčítaný druh platnou dohodu nahradit musí, volná věta jen někdy; u střetu řemeslník někdy řekne „jednej sama“.
            $supersedes = $first->replaceable !== [] && (! $first->kind->stacks() || mt_rand(0, 1) === 1) ? $first->replaceable[0]->versionId : null;
            $rule = new AgreeRule($rule->kind, $rule->scopeType, $rule->scopeId, $rule->canonicalSentence, $rule->origin, $rule->params, supersedes: $supersedes);
            $crossed = mt_rand(0, 1) === 1 ? app(Crossings::class)->of(AgreementPreview::of([$rule])->then) : null;
            $rule = new AgreeRule($rule->kind, $rule->scopeType, $rule->scopeId, $rule->canonicalSentence, $rule->origin, $rule->params, supersedes: $supersedes, settles: [...$kept, ...($crossed === null ? [] : [(string) $crossed->versionId])], ends: array_map(fn (RuleInEffect $ended): string => (string) $ended->versionId, $first->ended));
            $preview = AgreementPreview::of([$rule]);

            return [$rule, $preview->agreements[0], previewBehavior($preview->then, $this->targets, $this->rooms, Job::ref($this->job)), $before, $was, $nothing];
        });

        $id = Rules::id(Rules::agree($this->company, $rule->kind, $rule->scopeType, $rule->scopeId, $rule->canonicalSentence, $rule->params, $rule->supersedes, ends: $rule->ends, settles: $rule->settles));
        $happened['nahradila'] += $preview->replaced === null ? 0 : 1;
        $happened['ukončila'] += $preview->ended === [] ? 0 : 1;
        $happened['střet rozhodnutý'] += count($rule->settles);
        $happened['nic nezměnila'] += $nothing ? 1 : 0;

        [$real, $after] = CompanyContext::run($this->company->id, fn (): array => [previewBehavior(app(RulesInEffect::class), $this->targets, $this->rooms, Job::ref($this->job)), app(RulesInEffect::class)->everything()]);
        $where = "PREVIEW_SEED={$seed}, případ {$case}: ".json_encode($rule, JSON_UNESCAPED_UNICODE);
        $ids = fn (array $rules): array => array_map(fn (RuleInEffect $each): string => (string) $each->versionId, $rules);
        $gone = array_values(array_diff($ids($before), $ids($after)));
        $said = $ids([...($preview->replaced === null ? [] : [$preview->replaced]), ...$preview->ended]);
        sort($gone);
        sort($said);
        expect($promised)->toBe($real, $where)
            // Karta řekne každou dohodu, která zápisem skončila, a větu, která se zapsala.
            ->and($said)->toBe($gone, $where)
            ->and($preview->sentence)->toBe(array_find($after, fn (RuleInEffect $each): bool => $each->versionId === $id)?->sentence, $where);

        // Kde Bára řekne „nic by se nezměnilo“, se po zápisu nesmí změnit žádné rozhodnutí; čím je doložené, smí.
        $outcome = fn (array $behavior): array => array_map(fn (array $decision): array => [$decision[0], $decision[1]], $behavior['decisions']);
        if ($was !== null) {
            expect($outcome($real))->toBe($outcome($was), "Nic se nemění. {$where}");
        }
        // Nad týmž stavem i pár dohod, které se nezapíšou.
        CompanyContext::run($this->company->id, function () use ($outcome, $real, $case, $where, &$happened): void {
            $rules = app(RulesInEffect::class);
            foreach (range(1, 2) as $ignored) {
                $other = previewRandom($this->scopes, 2 * $case + 1);
                $agreement = AgreementPreview::of([$other])->agreements[0];
                if ($agreement->ended === [] && app(Crossings::class)->changesNothing($other, $rules, $agreement->same)) {
                    $happened['nic nezměnila']++;
                    // Stejná dohoda „už platí“ i s tím, co řemeslník řekl u jejích střetů.
                    $again = new AgreeRule($other->kind, $other->scopeType, $other->scopeId, $other->canonicalSentence, $other->origin, $other->params, settles: $agreement->same === null ? [] : $rules->settledWith($agreement->same));
                    expect($outcome(previewBehavior($rules->assuming($again), $this->targets, $this->rooms, Job::ref($this->job))))->toBe($outcome($real), 'Nic se nemění: '.json_encode($other, JSON_UNESCAPED_UNICODE)." po {$where}");
                }
            }
        });

        while (count($after) > 8) {
            $this->travel(1)->minutes();
            $ended = array_splice($after, mt_rand(0, count($after) - 1), 1)[0];
            CompanyActions::run($this->company, new EndRule((string) $ended->versionId), actor: Rules::tradesman($this->company));
        }
    }

    // Každý vztah k platným dohodám musel nastat aspoň pětkrát, jinak test nic neslibuje.
    expect(min($happened))->toBeGreaterThanOrEqual(5, json_encode($happened, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
});

it('volná věta ostatní volné věty na rozsahu nevytlačí; vytlačí jen tu, kterou řemeslník nahradit řekl', function () {
    $first = Rules::id(Rules::agree($this->company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));
    $this->travel(1)->minutes();
    Rules::agree($this->company, 'free', 'company', null, 'Piš stručně.');
    $then = fn (?string $supersedes): array => CompanyContext::run($this->company->id, fn (): array => array_map(
        fn (RuleInEffect $rule): string => $rule->sentence,
        AgreementPreview::of([new AgreeRule('free', 'company', null, 'Nabídky urguj po týdnu.', 'sentence', supersedes: $supersedes)])->then->ranked(),
    ));

    expect($then(null))->toEqualCanonicalizing(['Nabídky urguj po pěti dnech.', 'Piš stručně.', 'Nabídky urguj po týdnu.'])
        ->and($then($first))->toEqualCanonicalizing(['Piš stručně.', 'Nabídky urguj po týdnu.']);
});
