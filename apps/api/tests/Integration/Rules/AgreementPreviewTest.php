<?php

use App\Domain\Actions\Rejection;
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
use App\Domain\Rules\Actions\AgreeRules;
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
use App\Domain\Rules\Preview\CrossingDecision;
use App\Domain\Rules\Preview\PreviewedAgreement;
use App\Domain\Rules\Preview\PreviewedCrossing;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Náhled karty dohod slibuje jen to, co po zápisu opravdu platí (ADR 0051, #2538): pro stejný výchozí stav rozhodne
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
    $plain = fn (RuleInEffect $rule): string => "{$rule->kind} {$rule->scopeType}:{$rule->scopeId} {$rule->sentence} ".json_encode([Arr::sortRecursive($rule->params), $rule->signed]);
    // ID dohody z karty se s každým náhledem mění: střet se pozná podle dohody, ne podle ID.
    $names = array_column(array_map(fn (RuleInEffect $rule): array => [(string) $rule->versionId, $plain($rule)], $rules->everything()), 1, 0);
    $said = fn (RuleInEffect $rule): string => $plain($rule).json_encode(collect($rule->settles)->map(fn (string $id): string => $names[$id] ?? 'skončila')->unique()->sort()->values()->all());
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

/**
 * Karta s dohodami `$rules`, u které řemeslník na každý střet něco odpoví.
 *
 * @param  non-empty-list<AgreeRule>  $rules
 * @param  list<int>  $chosen
 * @param  Closure(): bool  $says
 * @return array{AgreementPreview, list<CrossingDecision>}
 */
function previewAnswered(array $rules, array $chosen, Closure $says): array
{
    $decisions = [];
    while (($open = ($card = AgreementPreview::of($rules, $chosen, $decisions))->open()) !== []) {
        // Vždycky jen na první: další se po ní můžou změnit.
        $decisions[] = new CrossingDecision($open[0]->between, $says());
    }

    return [$card, $decisions];
}

it('Bára po zápisu rozhoduje přesně tak, jak řekla karta, ať je na ní dohod kolik chce a v jakémkoli pořadí', function () {
    $seed = (int) (getenv('PREVIEW_SEED') ?: 2538);
    mt_srand($seed);
    $happened = array_fill_keys(['víc dohod', 'odškrtnutá', 'nahradila', 'ukončila', 'střet s platnou', 'střet na kartě', 'už platí', 'rozpor', 'nic nezměnila'], 0);
    $behavior = fn (RulesInEffect $rules): array => previewBehavior($rules, $this->targets, $this->rooms, Job::ref($this->job));
    $outcome = fn (array $behavior): array => array_map(fn (array $decision): array => [$decision[0], $decision[1]], $behavior['decisions']);
    $ids = fn (array $rules): array => array_map(fn (RuleInEffect $each): string => (string) $each->versionId, $rules);

    for ($case = 0; $case < 240; $case++) {
        $this->travel(1)->minutes();
        $rules = array_map(fn (int $part): AgreeRule => previewRandom($this->scopes, $part === 0 ? $case : 2 * $case + 1), range(0, mt_rand(0, 2)));
        [$before, $was, $rules, $chosen, $card, $decisions, $promised] = CompanyContext::run($this->company->id, function () use ($rules, $behavior, &$happened): array {
            try {
                $first = AgreementPreview::of($rules);
            } catch (Rejection $rejection) {
                expect($rejection->reasonCode)->toBe('rule_parts_contradict');
                $happened['rozpor']++;
                $rules = [$rules[0]];
                $first = AgreementPreview::of($rules);
            }
            // Volnou větu nahradí nová, jen když to řemeslník řekne.
            $rules = array_map(fn (AgreeRule $rule, PreviewedAgreement $agreement): AgreeRule => $agreement->kind->stacks() && $agreement->replaceable !== [] && mt_rand(0, 1) === 1
                ? new AgreeRule($rule->kind, $rule->scopeType, $rule->scopeId, $rule->canonicalSentence, $rule->origin, $rule->params, supersedes: $agreement->replaceable[0]->versionId) : $rule, $rules, $first->agreements);
            $chosen = array_values(array_filter(array_keys($rules), fn (int $part): bool => $part === 0 || mt_rand(0, 3) > 0));
            [$card, $decisions] = previewAnswered($rules, $chosen, fn (): bool => mt_rand(0, 1) === 1);
            $now = app(RulesInEffect::class);

            return [$now->everything(), $behavior($now), $rules, $chosen, $card, $decisions, $behavior($card->then)];
        });
        $where = "PREVIEW_SEED={$seed}, případ {$case}: ".json_encode([$rules, $chosen, $decisions], JSON_UNESCAPED_UNICODE);

        // Totéž řečené v opačném pořadí: stejné chování, stejné věty a na tytéž střety stejné odpovědi.
        $turned = fn (int $part): int => count($rules) - 1 - $part;
        [$reversed, $otherwise] = CompanyContext::run($this->company->id, function () use ($rules, $chosen, $decisions, $turned, $behavior): array {
            $between = fn (string $end): string => strlen($end) === 1 ? (string) $turned((int) $end) : $end;
            $card = AgreementPreview::of(array_reverse($rules), array_map($turned, $chosen), array_map(fn (CrossingDecision $said): CrossingDecision => new CrossingDecision([$between($said->between[0]), $between($said->between[1])], $said->acts), $decisions));

            return [$card, $behavior($card->then)];
        });
        $says = fn (AgreementPreview $card): array => array_map(fn (PreviewedAgreement $agreement): array => [$agreement->says, $agreement->holds, $agreement->chosen, $agreement->replaced?->versionId, $ids($agreement->ended)], $card->agreements);
        // Dvě stejně široké dohody řečené najednou jmenuje rozhodnutí v pořadí, jak je zapsal; na rozhodnutí samém to nic nemění.
        $unordered = fn (array $behavior): array => [...$behavior, 'decisions' => array_map(fn (array $decision): array => [$decision[0], $decision[1], collect($decision[2])->sort()->values()->all()], $behavior['decisions'])];
        expect($unordered($otherwise))->toBe($unordered($promised), "Opačné pořadí. {$where}")
            ->and($reversed->open())->toBe([], $where)
            ->and($reversed->crossings)->toHaveCount(count($card->crossings), $where)
            ->and(array_reverse($says($reversed)))->toBe($says($card), $where)
            ->and($reversed->notes)->toEqualCanonicalizing($card->notes, $where);

        $key = (string) Str::uuid7();
        $said = array_map(fn (AgreeRule $rule): AgreeRule => $rule->saidOn($key), $rules);
        $agree = new AgreeRules($said, $chosen, $decisions, $card->basis());
        $written = array_any($said, fn (AgreeRule $rule): bool => $rule->needsSignature()) ? Rules::agreeSigned($this->company, $agree) : CompanyActions::run($this->company, $agree, actor: Rules::tradesman($this->company));
        expect($written->ok())->toBeTrue("{$written->reason} {$where}");
        [$real, $after] = CompanyContext::run($this->company->id, fn (): array => [$behavior(app(RulesInEffect::class)), app(RulesInEffect::class)->everything()]);

        // Karta řekne každou dohodu, která zápisem skončila; zopakování stejné dohody neříká.
        $gone = array_values(array_filter($before, fn (RuleInEffect $rule): bool => ! in_array((string) $rule->versionId, $ids($after), true)
            && ! array_any($after, fn (RuleInEffect $other): bool => [$other->kind, $other->scopeType, $other->scopeId] === [$rule->kind, $rule->scopeType, $rule->scopeId] && $other->params == $rule->params && ($rule->params !== [] || $other->sentence === $rule->sentence))));
        $told = array_unique(array_merge(...array_map(fn (PreviewedAgreement $agreement): array => $ids([...($agreement->replaced === null ? [] : [$agreement->replaced]), ...$agreement->ended]), $card->agreements)));
        expect($real)->toBe($promised, $where)
            ->and(array_diff($ids($gone), $told))->toBe([], $where)
            ->and(array_intersect($told, $ids($after)))->toBe([], $where);
        if ($card->written() === []) {
            expect($real)->toBe($was, "Už platí. {$where}");
        }

        $happened['víc dohod'] += count($card->written()) > 1 ? 1 : 0;
        $happened['odškrtnutá'] += count($chosen) < count($rules) ? 1 : 0;
        foreach ($card->agreements as $agreement) {
            $happened['nahradila'] += $agreement->replaced === null ? 0 : 1;
            $happened['ukončila'] += $agreement->ended === [] ? 0 : 1;
            $happened['už platí'] += $agreement->holds ? 1 : 0;
        }
        foreach ($card->crossings as $crossing) {
            $happened[strlen($crossing->between[1]) === 1 ? 'střet na kartě' : 'střet s platnou']++;
        }

        // Kde Bára řekne „nic by se nezměnilo“, se po zápisu nesmí změnit žádné rozhodnutí; čím je doložené, smí.
        CompanyContext::run($this->company->id, function () use ($behavior, $outcome, $real, $case, $where, &$happened): void {
            $rules = app(RulesInEffect::class);
            foreach (range(1, 2) as $ignored) {
                $other = previewRandom($this->scopes, 2 * $case + 1);
                $agreement = AgreementPreview::of([$other])->agreements[0];
                if ($agreement->ended === [] && app(Crossings::class)->changesNothing($other, $rules, $agreement->same)) {
                    $happened['nic nezměnila']++;
                    // Stejná dohoda „už platí“ i s tím, co řemeslník řekl u jejích střetů.
                    $again = new AgreeRule($other->kind, $other->scopeType, $other->scopeId, $other->canonicalSentence, $other->origin, $other->params, settles: $agreement->same === null ? [] : $rules->settledWith($agreement->same));
                    expect($outcome($behavior($rules->assuming($again))))->toBe($outcome($real), 'Nic se nemění: '.json_encode($other, JSON_UNESCAPED_UNICODE)." po {$where}");
                }
            }
        });

        while (count($after) > 8) {
            $this->travel(1)->minutes();
            $ended = array_splice($after, mt_rand(0, count($after) - 1), 1)[0];
            CompanyActions::run($this->company, new EndRule((string) $ended->versionId), actor: Rules::tradesman($this->company));
        }
    }

    // Každý vztah k platným dohodám i mezi dohodami na kartě musel nastat aspoň pětkrát, jinak test nic neslibuje.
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

it('po „jednej sama“ u jednoho střetu se náhled na tutéž dvojici neptá znovu, ani když zbylé střety mají víc řešení', function () {
    foreach (['money', 'quote_follow_ups'] as $area) {
        expect(Rules::agreeSigned($this->company, new AgreeRule('autonomy', 'company', null, 'Věta.', 'sentence', ['level' => 'act', 'area' => $area]))->ok())->toBeTrue();
        $this->travel(1)->minutes();
    }
    $card = CompanyContext::run($this->company->id, function (): AgreementPreview {
        $rules = [new AgreeRule('autonomy', 'person', $this->novak, 'Věta.', 'sentence', ['level' => 'ask']), new AgreeRule('never_initiate', 'person', $this->novak, 'Věta.', 'sentence', ['forbids' => true])];
        $first = AgreementPreview::of($rules)->open()[0];

        return AgreementPreview::of($rules, null, [new CrossingDecision($first->between, true)]);
    });

    expect(array_filter($card->crossings, fn (PreviewedCrossing $crossing): bool => $crossing->acts === true))->toHaveCount(1);
});
