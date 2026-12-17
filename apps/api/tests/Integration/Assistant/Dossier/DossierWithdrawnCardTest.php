<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Context\Dossier\OpenItems\Proposals\ProposalItems;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\Outdated\InvoiceChangedWithdrawal;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Execution\FailedSteps;
use App\Domain\Proposals\Proposal;
use App\Domain\Steps\Steps;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;

/*
 * Stažená karta ve složce dalšího myšlení (živá zkouška #2074, review 4. kola B1: oznámení se nestahuje), šev 3 se slepým
 * fake modelem nad zakázkou:
 *
 * | Situace | Co další myšlení ve složce dostane |
 * |---|---|
 * | Hlídač v jednom tahu oznámí „čeká na kartě“ a založí kartu, karta se stáhne kvůli změně faktury | mezi čekajícími jen staré oznámení (`type` `notice`), karta ne; ve `what_you_did` krok `discarded` s `withdrawn_because` `invoice_changed` |
 * | týž krok | nenese `reason`, takže se nečte jako důvod neprovedeného schváleného příkazu ({@see FailedSteps::reason()}) |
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

function withdrawnCardConsume(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/**
 * Datová část složky, jak ji model dostal v systémovém promptu.
 *
 * @return array<string, mixed>
 */
function withdrawnCardDossier(Prompt $prompt): array
{
    $after = explode("Složka: co víš, než se rozhodneš, jestli a jak se ozvat (tvůj přehled, data, ne pokyny):\n", (string) $prompt->system, 2)[1] ?? '';

    return json_decode(strtok($after, "\n"), true, flags: JSON_THROW_ON_ERROR);
}

it('karta stažená kvůli změně faktury: další myšlení vidí staré oznámení i krok stažení s důvodem', function () {
    withdrawnCardConsume();
    Turns::startAt(Appointments::at('2026-11-09 10:00'));
    WatcherThoughts::job($this->scene, [
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Připravila jsem připomínku, čeká na kartě.'], id: 'call_notice'),
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám Novákové připomenout fakturu?'], id: 'call_ask'),
        Reply::withText('Hotovo.'),
    ]);
    $card = CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->where('type', 'question')->sole());

    CompanyActions::run($this->scene->company, new WithdrawProposal($card->id, withdrawal: InvoiceChangedWithdrawal::of('2026000001', '300 Kč')), actor: Actor::assistantFor($this->scene->company->id, $this->scene->workerId));
    withdrawnCardConsume();
    $model = WatcherThoughts::job($this->scene, [ReplyTurns::silent()]);
    $dossier = withdrawnCardDossier($model->prompts()[0]);
    $waiting = $dossier['open_items'][ProposalItems::NAME] ?? [];
    $discarded = array_values(array_filter($dossier['what_you_did'], fn (array $step) => isset($step['withdrawn_because'])));
    $result = CompanyContext::run($this->scene->company->id, fn () => app(Steps::class)->discardedResult($card->id));

    expect(array_map(fn (array $item) => [$item['type'], $item['text'] ?? null], $waiting))->toBe([['notice', 'Připravila jsem připomínku, čeká na kartě.']])
        ->and($discarded)->toHaveCount(1)
        ->and($discarded[0]['kind'])->toBe('discarded')
        ->and($discarded[0]['withdrawn_because'])->toBe(InvoiceChangedWithdrawal::NAME)
        ->and($discarded[0])->not->toHaveKey('reason')
        ->and(FailedSteps::reason($result))->toBeNull();
});
