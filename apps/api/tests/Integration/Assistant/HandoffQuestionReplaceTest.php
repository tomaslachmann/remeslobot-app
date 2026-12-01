<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Upřesnění po předání (#221; zakladatel 16. 11. 2026: „Ano, jako textová otázka (Recommended)“):
 * předání, které Bára dala tvrzením `handoff` (#629), nahradí upřesnění zákazníka textovou otázkou
 * stejnou cestou jako u `ask_tradesman`. Přes šev tahu zákazníka s fake modelem.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo('2026-11-16 08:00:00');
});

afterEach(fn () => Turns::repairInserts());

const HANDOFF_REPLACE_REFINED = 'Odvezeš při výměně i starý kotel Junkers, asi 20 let?';

/** @return array{Company, string, string} firma, místnost a předání z tvrzení `handoff` prvního tahu */
function handoffReplaceScene(): array
{
    $company = Companies::create('Hájek instalatérství');
    // Konzumenti událostí začínají „teď“: kurzor musí stát dřív, než přijde odpověď řemeslníka.
    Turns::drainEvents();
    $room = (string) Rooms::sms($company, '+420777123456', 'Odvezl byste při výměně i starý kotel?')->roomId;
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'other', 'requested_discount_bp' => null, 'quote_id' => null]])]);
    Turns::run($company, $room);
    [$handoff] = handoffReplaceQuestions($company);

    return [$company, $room, $handoff->id];
}

/** Zákazník napíše upřesnění a Bára otázku nahradí; vrátí fake model tahu. */
function handoffReplaceRefine(Company $company, string $room, string $replaces): FakeModel
{
    Rooms::sms($company, '+420777123456', 'Je to Junkers, asi 20 let.');
    $model = FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => HANDOFF_REPLACE_REFINED, 'replaces' => $replaces]),
        Reply::withText('Doplnila jsem to.'),
        ReplyTurns::forcedFails(),
    ]);
    Turns::run($company, $room);

    return $model;
}

/** @return list<Proposal> otázky firmy od nejstarší */
function handoffReplaceQuestions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'question')->orderBy('created_at')->orderBy('id')->get()->all());
}

/** @return array<string, mixed> čekající otázka `$id` z kontextu tahu */
function handoffReplacePending(FakeModel $model, string $id): array
{
    $system = $model->prompts()[0]->system;
    $context = explode("\n", substr($system, (int) strpos($system, 'Místnost, ve které')), 2)[1];
    $pending = json_decode($context, true, flags: JSON_THROW_ON_ERROR)['room']['pending_questions'];

    return array_values(array_filter($pending, fn (array $question) => $question['id'] === $id))[0];
}

it('upřesnění nahradí předání textovou otázkou: řemeslník vidí jen nové znění a druhé předání nevznikne', function () {
    [$company, $room, $handoff] = handoffReplaceScene();
    $before = Proposals::load($company, $handoff);
    $this->travel(30)->minutes();

    $model = handoffReplaceRefine($company, $room, $handoff);

    [$old, $new] = handoffReplaceQuestions($company);
    expect(handoffReplacePending($model, $handoff))->toBe(['id' => $handoff, 'created_at' => '2026-11-16T09:00:00+01:00', 'replaceable' => true])
        ->and(handoffReplaceQuestions($company))->toHaveCount(2)
        ->and($old->id)->toBe($handoff)
        ->and($old->status)->toBe(ProposalStatus::Withdrawn)
        ->and($old->follow_up_at)->toBeNull()
        ->and($new->status)->toBe(ProposalStatus::Pending)
        ->and($new->supersedes_id)->toBe($handoff)
        ->and($new->payload)->toBe(['kind' => 'text', 'text' => HANDOFF_REPLACE_REFINED, 'topic_kind' => 'other'])
        ->and($new->follow_up_at?->equalTo($before->follow_up_at))->toBeTrue()
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain('Otázka čeká na řemeslníka');
});

it('stará otázka nevisí: připomínka přijde jen k nové a tah zákazníka vidí jen ji', function () {
    [$company, $room, $handoff] = handoffReplaceScene();
    handoffReplaceRefine($company, $room, $handoff);
    [, $new] = handoffReplaceQuestions($company);

    $this->travel(3)->hours();
    Proposals::followUp();
    Rooms::sms($company, '+420777123456', 'Tak co, už víte něco?');
    $model = FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $new->id]), Reply::withText('Pořád čekám.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room);

    expect(Proposals::load($company, $handoff)->reminded_at)->toBeNull()
        ->and(Proposals::load($company, $new->id)->reminded_at)->not->toBeNull()
        ->and($model->prompts()[0]->system)->toContain($new->id, HANDOFF_REPLACE_REFINED)
        ->not->toContain($handoff);
});

it('odpověď řemeslníka na novou otázku dostane zákazník navazujícím tahem jako u ask_tradesman', function () {
    [$company, $room, $handoff] = handoffReplaceScene();
    handoffReplaceRefine($company, $room, $handoff);
    [, $new] = handoffReplaceQuestions($company);

    expect(Proposals::answer($company, Proposals::tradesman($company), $new->id, ['text' => 'Starý kotel odvezu.'])->ok())->toBeTrue();
    Turns::drainEvents();

    expect(Queue::pushed(RunFollowUpTurn::class)->sole()->proposalId)->toBe($new->id);
});

it('vyřízené předání nahradit nejde: model se to dozví a nová otázka nevznikne, stejně jako u textové', function (Closure $settle, ProposalStatus $status) {
    [$company, $room, $handoff] = handoffReplaceScene();
    expect($settle($company, $handoff)->ok())->toBeTrue();
    BlindFake::knows($handoff, 'souběh: předání se vyřídilo dřív, než model poslal volání; vyřízené v promptu už není a nástroj ho má odmítnout');

    $model = handoffReplaceRefine($company, $room, $handoff);

    // Tah bez otázky skončí zálohou jako u textové otázky; nástupce předání nevznikne.
    $successors = array_filter(handoffReplaceQuestions($company), fn (Proposal $question) => $question->supersedes_id !== null || $question->payload['kind'] === 'text');
    expect($successors)->toBe([])
        ->and(Proposals::load($company, $handoff)->status)->toBe($status)
        ->and(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain('Otázka už je vyřízená');
})->with([
    'zodpovězené' => [fn (Company $c, string $id) => Proposals::answer($c, Proposals::tradesman($c), $id, ['text' => 'Odvezu.']), ProposalStatus::Answered],
    'zrušené' => [fn (Company $c, string $id) => app(DomainProposals::class)->withdraw(Actor::assistant($c->id), $id, (string) Str::uuid7()), ProposalStatus::Withdrawn],
]);

it('předání ze zálohy tahu dál nahradit nejde a v kontextu nemá replaceable', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($company, '+420777123456', 'Odvezl byste starý kotel?')->roomId;
    FakeModel::swap([Reply::withText('Tohle nevím.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room);
    [$fallback] = handoffReplaceQuestions($company);

    $model = handoffReplaceRefine($company, $room, $fallback->id);

    expect(handoffReplacePending($model, $fallback->id))->not->toHaveKey('replaceable')
        ->and(Proposals::load($company, $fallback->id)->status)->toBe(ProposalStatus::Pending)
        ->and(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain('Tuhle otázku nahradit nejde');
});

it('nahrazení předání z tvrzení prochází akcí, záloha bez tématu ne', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $refs = ['kind' => 'handoff', 'reason' => 'no_customer_reply', 'after_input_id' => null, 'last_input_id' => '00000000-0000-4000-8000-000000000002', 'pending_tools' => [], 'customer_notified' => true];
    $claimed = Proposals::id(Proposals::raise($company, 'question', [...$refs, 'topic_kind' => 'discount', 'requested_discount_bp' => 1500, 'quote_id' => null], $room));
    $fallback = Proposals::id(Proposals::raise($company, 'question', $refs, $room));
    $domain = app(DomainProposals::class);
    $actor = Actor::assistant($company->id);

    expect($domain->supersede($actor, $fallback, Proposals::make('question', ['kind' => 'text', 'text' => 'Upřesnění.'], $room))->rejectionCode(''))->toBe('supersede_not_allowed')
        ->and($domain->supersede($actor, $claimed, Proposals::make('question', ['kind' => 'text', 'text' => 'Zákazník chce slevu 15 %, ne 20 %.'], $room))->ok())->toBeTrue()
        ->and(Proposals::load($company, $claimed)->status)->toBe(ProposalStatus::Withdrawn);
});
