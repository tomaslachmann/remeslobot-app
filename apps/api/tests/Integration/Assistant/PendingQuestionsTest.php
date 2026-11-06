<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

beforeEach(fn () => $this->travelTo('2026-11-09 08:00:00'));

/** @param list<Reply> $replies */
function boilerTurn(Company $company, string $text, array $replies): FakeModel
{
    $room = Rooms::sms($company, '+420777123456', $text)->roomId;
    $model = FakeModel::swap($replies);
    Turns::run($company, (string) $room);

    return $model;
}

function boilerProposals(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->orderBy('created_at')->orderBy('id')->get()->all());
}

it('předá modelu jen otázky místnosti, novou informací nahradí starou a na Tak co se neptá', function () {
    $company = Companies::create('Hájek instalatérství');
    $otherRoom = Proposals::room($company, '+420777123457');
    Proposals::id(Proposals::raise($company, 'question', ['kind' => 'text', 'text' => 'Otázka z jiné místnosti'], $otherRoom));
    $foreign = Companies::create('Jiná firma');
    Proposals::id(Proposals::raise($foreign, 'question', ['kind' => 'text', 'text' => 'Otázka z jiné firmy'], Proposals::room($foreign)));

    boilerTurn($company, 'Odvezete starý kotel?', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Odvezeš starý kotel?', 'options' => ['Odvezu ho', 'Neodvezu ho']]),
        Reply::withText('Zeptám se.'),
    ]);
    $prior = boilerProposals($company)[1];
    $this->travel(30)->minutes();

    $model = boilerTurn($company, 'Je to Junkers, asi 20 let.', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Odvezeš starý kotel Junkers, asi 20 let?', 'replaces' => $prior->id]),
        Reply::withText('Doplnila jsem to.'),
    ]);
    $context = $model->prompts()[0]->system;
    expect($context)->toContain($prior->id, 'Odvezeš starý kotel?', 'Odvezu ho', 'pending_proposal', '2026-11-09T08:00:00+00:00')
        ->not->toContain('Otázka z jiné místnosti', 'Otázka z jiné firmy');
    $this->travel(10)->minutes();
    $next = boilerProposals($company)[2];
    $waiting = boilerTurn($company, 'Tak co, už víte něco?', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $next->id]),
        Reply::withText('Pořád čekám na odpověď.'),
    ]);

    [, $old, $new] = boilerProposals($company);
    expect(boilerProposals($company))->toHaveCount(3)
        ->and($old->status)->toBe(ProposalStatus::Withdrawn)
        ->and($new->status)->toBe(ProposalStatus::Pending)
        ->and($new->supersedes_id)->toBe($old->id)
        ->and($new->follow_up_at?->equalTo($prior->follow_up_at))->toBeTrue()
        ->and($waiting->prompts()[0]->system)->toContain($new->id, 'Junkers')
        ->not->toContain($old->id);

    Artisan::call('events:work', ['--once' => true]);
    $trace = CompanyContext::run($company->id, fn () => DB::table('assistant_steps')->where('proposal_id', $old->id)->where('kind', 'discarded')->value('result'));
    expect(json_decode((string) $trace, true))->toBe(['successor_id' => $new->id]);
});

it('nahrazení respektuje vyřízenou, cizí a nenahraditelnou otázku a vrátí neplatnou náhradu', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $other = Proposals::room($company, '+420777123457');
    $foreign = Companies::create('Jiná firma');
    $actor = Actor::assistant($company->id);
    $domain = app(DomainProposals::class);
    $decided = Proposals::question($company, $room);
    $pending = Proposals::question($company, $room);
    $unreplaceable = Proposals::id(Proposals::raise($company, 'question', ['kind' => 'weekend_reminders'], $room));
    $otherId = Proposals::question($company, $other);
    $foreignId = Proposals::question($foreign, Proposals::room($foreign));
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    expect(Proposals::answer($company, $owner->id, $decided, ['option' => 'zítra'])->ok())->toBeTrue();

    foreach ([$decided => 'already_decided', $otherId => 'invalid_predecessor', $foreignId => 'invalid_predecessor', $unreplaceable => 'supersede_not_allowed'] as $id => $code) {
        $replacement = Proposals::make('question', ['kind' => 'text', 'text' => 'Nová informace.'], $room);
        expect($domain->supersede($actor, $id, $replacement)->rejectionCode(''))->toBe($code);
    }
    $invalid = Proposals::make('question', ['kind' => 'text', 'text' => ''], $room);
    expect($domain->supersede($actor, $pending, $invalid)->ok())->toBeFalse()
        ->and(Proposals::load($company, $pending)->status)->toBe(ProposalStatus::Pending)
        ->and(boilerProposals($company))->toHaveCount(4);

    $replacement = Proposals::make('question', ['kind' => 'text', 'text' => 'Nová informace.'], $room, key: (string) Str::uuid7());
    $first = $domain->supersede($actor, $pending, $replacement);
    $replay = $domain->supersede($actor, $pending, $replacement);
    expect($first->ok())->toBeTrue()->and($replay->replayed)->toBeTrue()->and($replay->data)->toBe($first->data)
        ->and(boilerProposals($company))->toHaveCount(5);
});
