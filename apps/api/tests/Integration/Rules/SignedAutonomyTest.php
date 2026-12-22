<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\AgreeSignedRule;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;
use Tests\Support\Signatures\DeviceKey;

/*
 * Povolení peněz podepsanou kartou (#1617). Zakladatel 5. 11. 2026: „Obličej při potvrzení a povolení (Recommended)“.
 *
 * | situace | výsledek |
 * |---|---|
 * | „Horákové dělej všechno sama“ (pokrývá i peníze) | karta s podpisem |
 * | ta karta schválená bez podpisu | `signature_required`, dohoda nevznikne, karta čeká dál |
 * | ta karta schválená s podpisem | dohoda pro Horákovou s otiskem klíče, zapsaná podepsanou akcí za řemeslníka |
 * | tentýž podpis podruhé, na tutéž i na jinou kartu | odmítnuto, žádná další dohoda |
 * | povolení peněz, nebo ve všem | karta chce podpis |
 * | „v penězích se zeptej“, povolení termínů nebo zpráv | karta podpis nechce |
 * | neznámá oblast, neplatný vstup karty | podpis chce (raději navíc než chybět) |
 * | nepodepsaný zápis povolení peněz mimo kartu, i jako nahrazení „zeptej se“ | `signature_required`, dřívější dohoda platí dál |
 * | Bára s platným podpisem řemeslníka | odmítnuto |
 * | sloučení lidí | dohoda výsledného člověka zůstane podepsaná |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->key = DeviceKey::registeredFor($this->scene->workerId);
});

afterEach(fn () => Turns::repairInserts());

/** Karta dohody o samostatnosti s parametry `$params` pro zákazníka scény. */
function autonomyCard(Appointments $scene, array $params): Proposal
{
    $input = ['kind' => AutonomyKind::NAME, 'scope_type' => 'person', 'scope_id' => $scene->customerId, 'sentence' => 'Dělej to sama.', 'params' => $params];

    return Proposals::load($scene->company, Proposals::approval($scene->company, Proposals::room($scene->company), ['type' => AgreeRuleCommand::NAME, 'input' => $input], text: null));
}

/** Podpis souhlasu s kartou `$card` klíčem řemeslníka. */
function consentOf(mixed $test, Proposal $card): DeviceSignature
{
    return new DeviceSignature($card->payload_hash, $test->key->sign(ProposalSignature::message($test->scene->company->id, $card->id, $card->payload_hash, ['decision' => 'approve'])));
}

/** @return list<array{canonical_sentence: string, level: string, scope_id: string, signed_key_fingerprint: string|null}> platné dohody o samostatnosti */
function autonomyInForce(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('rule_versions')->where('kind', AutonomyKind::NAME)->whereRaw('upper_inf(valid_during)')
        ->get(['canonical_sentence', DB::raw("params->>'level' as level"), 'scope_id', 'signed_key_fingerprint'])->map(fn (object $row) => (array) $row)->all());
}

it('„dělej všechno sama“ pro zákazníka: karta s podpisem, bez něj nic, s ním podepsaná dohoda', function () {
    TradesmanTurns::ask($this->scene, 'Horákové dělej všechno sama.', [
        Reply::withToolCall(ProposeRuleTool::NAME, [
            'about_price_or_discount' => false, 'kind' => AutonomyKind::NAME, 'sentence' => 'Horákové dělej všechno sama.',
            'scope' => 'person', 'scope_id' => Rules::knownPerson($this->scene->customerId), 'params' => ['level' => 'do_and_tell'],
        ], id: 'call_rule'),
        Reply::withText('Potvrď mi to.'),
    ]);
    Turns::drainEvents();
    $card = CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->whereRaw("payload->'command'->>'type' = ?", [AgreeRuleCommand::NAME])->sole());

    $unsigned = Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve']);
    Turns::drainEvents();

    expect($card->requires_signature)->toBeTrue()
        ->and($card->payload['text'])->toContain('„Ve všem jednej sama a dej vědět.“ Platí pro: ')
        ->and([$unsigned->outcome, $unsigned->data['code'] ?? null])->toBe([Outcome::Rejected, 'signature_required'])
        ->and(autonomyInForce($this->scene))->toBe([]);

    $signed = Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve'], consentOf($this, $card));
    Turns::drainEvents();
    $written = CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->whereIn('command_type', [AgreeRule::class, AgreeSignedRule::class])->get(['command_type', 'actor_kind', 'outcome'])->map(fn (object $row) => (array) $row)->all());

    expect($signed->ok())->toBeTrue()
        ->and(autonomyInForce($this->scene))->toBe([[
            'canonical_sentence' => 'Ve všem jednej sama a dej vědět.',
            'level' => 'do_and_tell',
            'scope_id' => $this->scene->customerId,
            'signed_key_fingerprint' => hash('sha256', base64_decode($this->key->public)),
        ]])
        ->and($written)->toBe([['command_type' => AgreeSignedRule::class, 'actor_kind' => 'tradesman', 'outcome' => 'ok']]);
});

it('podpis chce jen karta, která povoluje peníze', function (array $params, bool $signature) {
    expect(autonomyCard($this->scene, $params)->requires_signature)->toBe($signature);
})->with([
    'peníze: udělá a dá vědět' => [['level' => 'do_and_tell', 'area' => 'money'], true],
    'peníze: sama' => [['level' => 'alone', 'area' => 'money'], true],
    've všem: sama' => [['level' => 'alone'], true],
    'peníze: zeptej se' => [['level' => 'ask', 'area' => 'money'], false],
    've všem: zeptej se' => [['level' => 'ask'], false],
    'termíny: udělá a dá vědět' => [['level' => 'do_and_tell', 'area' => 'appointments'], false],
    'zprávy: sama' => [['level' => 'alone', 'area' => 'messages'], false],
]);

it('co server nepozná, podpis chce: neznámá oblast i vstup, ze kterého dohoda nejde složit', function () {
    expect(app(MessageAreas::class)->autonomySigned('unknown'))->toBeTrue()
        ->and(app(AgreeRuleCommand::class)->requiresSignatureFor(['kind' => 'unknown', 'scope_type' => 'company', 'sentence' => 'Dělej to sama.']))->toBeTrue();
});

it('tentýž podpis podruhé neprojde, ani na tutéž kartu, ani na jinou', function () {
    $card = autonomyCard($this->scene, ['level' => 'do_and_tell', 'area' => 'money']);
    $consent = consentOf($this, $card);
    expect(Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve'], $consent)->ok())->toBeTrue();
    Turns::drainEvents();
    // Řemeslník povolení mezitím vzal zpět.
    $this->travelTo(Appointments::at('2026-11-09 10:05'));
    $granted = CompanyContext::run($this->scene->company->id, fn () => (string) DB::table('rule_versions')->value('id'));
    Rules::id(Rules::agree($this->scene->company, AutonomyKind::NAME, 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'money'], supersedes: $granted));
    $other = autonomyCard($this->scene, ['level' => 'do_and_tell', 'area' => 'appointments']);

    $again = Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve'], $consent);
    $elsewhere = Proposals::answer($this->scene->company, $this->scene->workerId, $other->id, ['decision' => 'approve'], new DeviceSignature($other->payload_hash, $consent->signature));
    Turns::drainEvents();

    expect($again->data['code'] ?? null)->toBe('already_decided')
        ->and($elsewhere->outcome)->toBe(Outcome::RejectedSignature)
        ->and(array_column(autonomyInForce($this->scene), 'level'))->toBe(['ask']);
});

it('nepodepsaný zápis povolení peněz mimo kartu se odmítne a dřívější dohoda platí dál', function (bool $replaces) {
    $asks = $replaces ? Rules::id(Rules::agree($this->scene->company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'money'])) : null;
    $this->travelTo(Appointments::at('2026-11-09 10:05'));

    $result = CompanyActions::run($this->scene->company, new AgreeRule(AutonomyKind::NAME, 'company', null, '', 'sentence', ['level' => 'do_and_tell', 'area' => 'money'], supersedes: $asks), actor: Rules::tradesman($this->scene->company));

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, 'signature_required'])
        ->and(array_column(autonomyInForce($this->scene), 'level'))->toBe($replaces ? ['ask'] : []);
})->with(['nová dohoda' => [false], 'nahrazení „zeptej se“' => [true]]);

it('Bára si peníze nepovolí ani s platným podpisem řemeslníka', function () {
    $company = $this->scene->company;
    $approved = new ApprovedCommand($company->id, $this->scene->workerId, (string) Str::uuid7(), hash('sha256', 'karta'), new SubjectRef('room', (string) Str::uuid7()), [], ['decision' => 'approve'], 'klic');
    $rule = new AgreeRule(AutonomyKind::NAME, 'company', null, '', 'sentence', ['level' => 'alone', 'area' => 'money']);

    $result = app(Actions::class)->run(Actor::assistantFor($company->id, $this->scene->workerId), AgreeSignedRule::fromApproved($approved, $rule), signature: $this->key->sign($approved->signedMessage()));

    expect($result->outcome)->toBe(Outcome::RejectedSignature)
        ->and(autonomyInForce($this->scene))->toBe([]);
});

it('sloučení lidí nechá povolení peněz podepsané', function () {
    $company = $this->scene->company;
    $kept = People::create($company, 'Jana Horáková', '+420602000111');
    Rules::id(Rules::agree($company, AutonomyKind::NAME, 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'do_and_tell', 'area' => 'money']));
    [$before] = autonomyInForce($this->scene);
    $this->travelTo(Appointments::at('2026-11-09 10:05'));

    People::merge($company, $this->scene->customerId, $kept);

    expect($before['signed_key_fingerprint'])->not->toBeNull()
        ->and(autonomyInForce($this->scene))->toBe([[...$before, 'scope_id' => $kept]]);
});
