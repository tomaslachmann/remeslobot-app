<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\OpenItems\Proposals\ProposalItems;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\Outdated\InvoiceChangedWithdrawal;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/*
 * Stažená karta a oznámení, kterým ji myšlení provázelo (živá zkouška #2074), šev 3 s fake modelem nad zakázkou:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | Hlídač v jednom tahu oznámí „čeká na kartě“ a založí kartu, karta se stáhne | oznámení se stáhne taky; další myšlení ho mezi čekajícími nemá |
 * | karta se stáhne, oznámení je z jiného myšlení nebo z jiného tahu | oznámení čeká dál |
 * | karta z tahu zákazníka se stáhne, oznámení z téhož tahu (třeba domluvený termín) | oznámení čeká dál |
 * | karta se stáhne s důvodem (`invoice_changed`) | krok „zahodila“ ve složce nese důvod (`reason`) |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    $this->scene = Appointments::scene();
});

/** Návrhy firmy scény podle druhu, od nejstaršího. @return array<string, list<Proposal>> */
function companionProposals(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->orderBy('created_at')->orderBy('id')->get()->groupBy('type')->map(fn ($group) => $group->values()->all())->all());
}

/** Myšlení nad zakázkou, které řemeslníkovi oznámí, že na něj čeká karta, a založí ji. */
function companionThought(Appointments $scene): void
{
    WatcherThoughts::job($scene, [
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Připravila jsem připomínku, čeká na kartě.'], id: 'call_notice'),
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám Novákové připomenout fakturu?'], id: 'call_ask'),
        Reply::withText('Hotovo.'),
    ]);
}

function companionConsume(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

it('karta se stáhne: oznámení z téhož myšlení se stáhne taky a další myšlení ho mezi čekajícími nemá', function () {
    companionConsume();
    companionThought($this->scene);
    ['question' => [$card], 'notice' => [$notice]] = companionProposals($this->scene);
    // Jiná karta téhož tahu (porada jich založí víc) není oznámení: zůstává.
    $sibling = Proposals::id(Proposals::send($this->scene->company, Proposals::make('question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 'v pátek']], $this->scene->jobId, 'sibling', subjectType: 'job', turnId: (string) $card->turn_id)));
    // Oznámení téhož tahu nad jiným subjektem (porada) ke kartě nepatří: zůstává.
    $elsewhere = Proposals::id(Proposals::send($this->scene->company, Proposals::make('notice', ['text' => 'Novák se ozval.'], WatcherThoughts::room($this->scene), 'elsewhere', turnId: (string) $card->turn_id)));

    expect(CompanyActions::run($this->scene->company, new WithdrawProposal($card->id), actor: Actor::assistant($this->scene->company->id))->ok())->toBeTrue();
    companionConsume();
    $waiting = Dossiers::of($this->scene->company, CueSubject::JOB, $this->scene->jobId)['open_items'][ProposalItems::NAME] ?? [];

    expect($card->turn_id)->toBe($notice->turn_id)
        ->and(Proposals::load($this->scene->company, $notice->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(array_column($waiting, 'id'))->toBe([$sibling])
        ->and(Proposals::load($this->scene->company, $elsewhere)->status)->toBe(ProposalStatus::Pending);
});

it('karta se stáhne: oznámení z jiného myšlení nebo z jiného tahu čeká dál', function () {
    companionConsume();
    WatcherThoughts::job($this->scene, [Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Koupelna není vyfakturovaná.'], id: 'call_other'), ReplyTurns::silent()]);
    Proposals::raise($this->scene->company, 'notice', ['text' => 'Termín je domluvený.'], $this->scene->jobId, subjectType: 'job');
    WatcherThoughts::job($this->scene, [Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám Novákové připomenout fakturu?'], id: 'call_ask'), Reply::withText('Hotovo.')]);
    ['question' => [$card], 'notice' => $notices] = companionProposals($this->scene);

    CompanyActions::run($this->scene->company, new WithdrawProposal($card->id), actor: Actor::assistant($this->scene->company->id));
    companionConsume();

    expect($notices)->toHaveCount(2)
        ->and(array_map(fn (Proposal $notice) => Proposals::load($this->scene->company, $notice->id)->status, $notices))->toBe([ProposalStatus::Pending, ProposalStatus::Pending]);
});

it('karta z tahu zákazníka se stáhne: oznámení z téhož tahu čeká dál', function () {
    companionConsume();
    $room = WatcherThoughts::room($this->scene);
    $turn = Turns::finished($this->scene->company, AssistantMode::Customer, $room);
    $card = Proposals::id(Proposals::send($this->scene->company, Proposals::make('question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 'v pátek']], $room, TurnKey::call($turn, 1, 0), turnId: $turn)));
    $notice = Proposals::id(Proposals::send($this->scene->company, Proposals::make('notice', ['text' => 'Termín je domluvený.'], $room, TurnKey::call($turn, 1, 1), turnId: $turn)));

    CompanyActions::run($this->scene->company, new WithdrawProposal($card), actor: Actor::assistant($this->scene->company->id));
    companionConsume();

    expect(Proposals::load($this->scene->company, $card)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(Proposals::load($this->scene->company, $notice)->status)->toBe(ProposalStatus::Pending);
});

it('karta stažená s důvodem: krok „zahodila“ ve složce nese důvod stažení', function () {
    companionConsume();
    companionThought($this->scene);
    ['question' => [$card]] = companionProposals($this->scene);
    $withdrawal = InvoiceChangedWithdrawal::of('2026000001', '300 Kč');

    CompanyActions::run($this->scene->company, new WithdrawProposal($card->id, withdrawal: $withdrawal), actor: Actor::assistantFor($this->scene->company->id, $this->scene->workerId));
    companionConsume();
    $steps = Dossiers::of($this->scene->company, CueSubject::JOB, $this->scene->jobId)['what_you_did'] ?? [];

    expect(array_values(array_filter($steps, fn (array $step) => $step['kind'] === 'discarded')))->toHaveCount(2)
        ->and(array_column($steps, 'reason'))->toBe([InvoiceChangedWithdrawal::NAME]);
});
