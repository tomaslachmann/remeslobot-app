<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Předání nahrazené upřesněním (#221, review PR #1107): další tvrzení `handoff` k téže věci najde
 * nástupce a druhá karta nevznikne (deduplikace #629), a když řemeslník v rozhovoru odpovídá na
 * nahrazené předání, Bára mu řekne pravdu, že věc teď čeká jako nová otázka na kartě.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
});

const REPLACED_HANDOFF_PHONE = '+420602111222';

/** @return array<string, mixed> */
function replacedHandoffClaim(string $topic, ?int $discount): array
{
    return ['kind' => 'handoff', 'topic_kind' => $topic, 'requested_discount_bp' => $discount, 'quote_id' => null];
}

/** Tah 1 předá věc tvrzením; vrátí místnost a ID předání. */
function replacedHandoffRaised(Company $company, string $topic, ?int $discount): array
{
    $room = (string) Rooms::sms($company, REPLACED_HANDOFF_PHONE, 'Dáte mi slevu 10 %?')->roomId;
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [replacedHandoffClaim($topic, $discount)])]);
    Turns::run($company, $room);
    [$handoff] = replacedHandoffQuestions($company);

    return [$room, $handoff->id];
}

/** Zákazník napíše a tah dostane odpovědi fake modelu `$replies`. */
function replacedHandoffTurn(Company $company, string $room, string $text, array $replies): void
{
    Rooms::sms($company, REPLACED_HANDOFF_PHONE, $text);
    FakeModel::swap($replies);
    Turns::run($company, $room);
}

function replacedHandoffReplace(string $handoff): Reply
{
    return Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník chce slevu 10 %, je u nás už potřetí. Dáš mu ji?', 'replaces' => $handoff], id: 'call_replace');
}

/** @return list<Proposal> */
function replacedHandoffQuestions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'question')->orderBy('created_at')->orderBy('id')->get()->all());
}

function replacedHandoffNotices(Company $company): int
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'notice')->count());
}

/** @return list<string> druhy obsahu čekajících otázek */
function replacedHandoffPendingKinds(Company $company): array
{
    $pending = array_filter(replacedHandoffQuestions($company), fn (Proposal $question) => $question->status === ProposalStatus::Pending);

    return array_values(array_map(fn (Proposal $question) => $question->payload['kind'], $pending));
}

it('tvrzení handoff ve stejném tahu jako nahrazení druhou kartu nezaloží', function (string $topic, ?int $discount) {
    $company = $this->scene->company;
    [$room, $handoff] = replacedHandoffRaised($company, $topic, $discount);

    replacedHandoffTurn($company, $room, 'Jsem u vás už potřetí.', [replacedHandoffReplace($handoff), ReplyTurns::call('Zeptám se.', [replacedHandoffClaim($topic, $discount)])]);

    // Nástupce řemeslník právě dostal: oznámení „Znovu píše zákazník.“ by byl jen šum.
    expect(replacedHandoffPendingKinds($company))->toBe(['text'])
        ->and(replacedHandoffNotices($company))->toBe(0)
        ->and(Proposals::load($company, $handoff)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT]);
})->with([
    'sleva' => ['discount', 1000],
    'jiné' => ['other', null],
]);

it('tvrzení handoff v dalším tahu najde nástupce: řemeslník dostane jen oznámení, ne druhou kartu', function (string $topic, ?int $discount) {
    $company = $this->scene->company;
    [$room, $handoff] = replacedHandoffRaised($company, $topic, $discount);
    replacedHandoffTurn($company, $room, 'Jsem u vás už potřetí.', [replacedHandoffReplace($handoff), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    [, $successor] = replacedHandoffQuestions($company);

    replacedHandoffTurn($company, $room, 'Tak co ta sleva?', [ReplyTurns::call('Zeptám se.', [replacedHandoffClaim($topic, $discount)])]);

    expect(replacedHandoffPendingKinds($company))->toBe(['text'])
        ->and(Proposals::load($company, $successor->id)->status)->toBe(ProposalStatus::Pending)
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(replacedHandoffNotices($company))->toBe(1)
        ->and(array_slice(FollowUpTurns::outbound($company, $room), -1))->toBe([ReplyTurns::HANDOFF_TEXT]);
})->with([
    'sleva' => ['discount', 1000],
    'jiné' => ['other', null],
]);

it('jiná částka slevy po nahrazení k řemeslníkovi dojde novou kartou', function () {
    $company = $this->scene->company;
    [$room, $handoff] = replacedHandoffRaised($company, 'discount', 1000);
    replacedHandoffTurn($company, $room, 'Jsem u vás už potřetí.', [replacedHandoffReplace($handoff), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);

    replacedHandoffTurn($company, $room, 'Tak radši 15 %.', [ReplyTurns::call('Zeptám se.', [replacedHandoffClaim('discount', 1500)])]);

    expect(replacedHandoffPendingKinds($company))->toBe(['text', 'handoff'])
        ->and(Turns::handoffs($company)[1]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 1500]);
});

it('řemeslník odpovídá v rozhovoru na nahrazené předání: Bára mu řekne, že věc čeká jako nová otázka na kartě', function () {
    $company = $this->scene->company;
    [$room, $handoff] = replacedHandoffRaised($company, 'discount', 1000);
    replacedHandoffTurn($company, $room, 'Jsem u vás už potřetí.', [replacedHandoffReplace($handoff), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    [, $successor] = replacedHandoffQuestions($company);

    BlindFake::knows($handoff, 'zastaralé id: Bára předání viděla mezi čekajícími v dřívějším tahu (test ho vynechává), mezitím ho tah zákazníka nahradil a v promptu už není; nástroj má říct, co se s ním stalo');
    $model = TradesmanTurns::ask($this->scene, 'Dej mu tu slevu 10 %.', [
        Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $handoff, 'said' => 'Dej mu tu slevu 10 %.', 'tell_customer' => true], id: 'call_close'),
        Reply::withText('Zákazník to mezitím upřesnil.'),
    ]);

    expect(explode("\n\n", ReplyTurns::results($model)[0][0])[0])->toBe(CloseHandoffTool::REPLACED)
        ->and(Proposals::load($company, $successor->id)->status)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($company, $handoff)->status)->toBe(ProposalStatus::Withdrawn);
});

it('na nahrazené předání, jehož nástupce je vyřízený, dostane Bára jen, že věc nečeká', function () {
    $company = $this->scene->company;
    [$room, $handoff] = replacedHandoffRaised($company, 'other', null);
    replacedHandoffTurn($company, $room, 'Jsem u vás už potřetí.', [replacedHandoffReplace($handoff), Reply::withText('Doplnila jsem to.'), ReplyTurns::forcedFails()]);
    [, $successor] = replacedHandoffQuestions($company);
    expect(Proposals::answer($company, $this->scene->workerId, $successor->id, ['text' => 'Dám.'])->ok())->toBeTrue();

    BlindFake::knows($handoff, 'zastaralé id: Bára předání viděla mezi čekajícími v dřívějším tahu (test ho vynechává), mezitím ho tah zákazníka nahradil a v promptu už není; nástroj má říct, co se s ním stalo');
    $model = TradesmanTurns::ask($this->scene, 'Dej mu tu slevu.', [
        Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $handoff, 'said' => 'Dej mu tu slevu.', 'tell_customer' => true], id: 'call_close'),
        Reply::withText('Už je to vyřízené.'),
    ]);

    expect(explode("\n\n", ReplyTurns::results($model)[0][0])[0])->toBe(CloseHandoffTool::NOT_WAITING);
});

it('tah zákazníka nahradí předání během zavírání v rozhovoru: Bára dostane větu o nové otázce, ne „nečeká“', function () {
    $company = $this->scene->company;
    [$room, $handoff] = replacedHandoffRaised($company, 'discount', 1000);
    TradesmanTurns::ask($this->scene, 'Promyslím to.', [Reply::withText('Dobře.')]);
    $replaced = false;
    // Nahrazení přijde až po kontrole, že předání čeká: mezi `waiting()` a akcí zavření.
    DB::listen(function (QueryExecuted $query) use (&$replaced, $company, $handoff, $room) {
        if (! $replaced && str_contains($query->sql, 'conversation_entries')) {
            $replaced = true;
            app(DomainProposals::class)->supersede(Actor::assistant($company->id), $handoff, Proposals::make('question', ['kind' => 'text', 'text' => 'Zákazník chce slevu 10 %, je tu potřetí.'], $room));
        }
    });
    $turn = collect(Turns::all($company))->last();
    $record = CompanyContext::run($company->id, fn () => TurnRecord::query()->findOrFail($turn->id))->turn();
    $actor = Actor::assistantFor($company->id, $this->scene->workerId)->under(VerdictCeiling::explicit());

    $outcome = app(CloseHandoffTool::class)->run(new ToolCall('call_close', CloseHandoffTool::NAME, json_encode(['proposal_id' => $handoff, 'said' => 'Promyslím to.', 'tell_customer' => true], JSON_THROW_ON_ERROR)), new ToolRun($record, TurnKey::call($record->id, 1, 0), $actor));

    expect($replaced)->toBeTrue()
        ->and($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe(CloseHandoffTool::REPLACED)
        ->and(Proposals::load($company, $handoff)->status)->toBe(ProposalStatus::Withdrawn);
});
