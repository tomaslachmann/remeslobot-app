<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeRuleTemplates\ProposeRuleTemplatesTool;
use App\Domain\Assistant\Tools\ProposeTradeAndRegion\ProposeTradeAndRegionTool;
use App\Domain\Proposals\Commands\SetTradeAndRegion\SetTradeAndRegionCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rules\Actions\AdoptRuleTemplates;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\Templates\RuleTemplates;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Pobídka k výchozím dohodám oboru po zapsání oboru (#305): řídí ji výsledek zápisu, ne jen pokyn. Věta souhlasu s kartou
 * oboru řekne Báře, pro které obory jsou výchozí dohody, které firma ještě nemá; výběr oboru firmy nechá na modelu (ADR 0041).
 *
 * | Situace | Věta souhlasu |
 * |---|---|
 * | obor zapsán, firma šablonu oboru nemá | nese pobídku s obory, které šablonu mají |
 * | firma šablonu už potvrdila | bez pobídky |
 * | firma ze šablony dohodu měla a ukončila ji | bez pobídky |
 * | firma kartu s dohodami oboru odmítla | bez pobídky |
 * | obor firmy smazán | bez pobídky |
 * | zápis se neprovedl | bez pobídky |
 */

uses(CleanDatabase::class);

// Jméno jedinečné v celé sadě: globální konstanta se stejným jménem v jiném souboru (AcceptedTimeOfferTest) by ve stejném
// procesu zůstala s cizí hodnotou.
const RULE_TEMPLATES_OFFER = 'Schváleno, je to hotové. Výchozí dohody, které firma ještě nemá, mám pro obory: flooring. Když obor firmy mezi nimi je, nabídni je jednou přes propose_rule_templates; když ne, nic nenavrhuj.';

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    $this->company = $this->scene->company;
    /** Karta oboru podlahy a souhlas; vrací větu souhlasu. */
    $this->writeTrade = function (string $trade) {
        TradesmanTurns::ask($this->scene, 'Dělám '.$trade.'.', [Reply::withToolCall(ProposeTradeAndRegionTool::NAME, ['trade' => $trade], id: 'call_trade_'.md5($trade)), Reply::withText('Máš to na kartě.')]);
        Turns::drainEvents();
        $id = CompanyContext::run($this->company->id, fn () => (string) DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetTradeAndRegionCommand::NAME])->orderByDesc('created_at')->orderByDesc('id')->value('id'));
        Proposals::answer($this->company, $this->scene->workerId, $id, ['decision' => 'approve']);
        Turns::drainEvents();

        return CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($id)));
    };
    $this->note = fn (Outcome $outcome = Outcome::Ok): ?string => CompanyContext::run($this->company->id, fn () => app(SetTradeAndRegionCommand::class)->outcomeNote(new Result($outcome, null, ['version' => 2])));
    $this->setTrade = fn (?string $trade) => DB::connection(Connections::OWNER)->table('companies')->where('id', $this->company->id)->update(['trade' => $trade]);
});

afterEach(fn () => Turns::repairInserts());

it('zapsaný obor a firma bez šablony: věta souhlasu nese pobídku s obory, které šablonu mají', function () {
    expect(($this->writeTrade)('podlahy'))->toBe(RULE_TEMPLATES_OFFER);
});

it('firma šablonu už potvrdila: bez pobídky', function () {
    CompanyActions::run($this->company, new AdoptRuleTemplates('flooring'), actor: Rules::tradesman($this->company));

    expect(($this->writeTrade)('podlahy'))->toBe('Schváleno, je to hotové.');
});

it('firma ze šablony dohodu měla a ukončila ji: bez pobídky', function () {
    $template = app(RuleTemplates::class)->ofTrade('flooring');
    $ended = Rules::identity($this->company, RuleState::Ended);
    Rules::run($this->company, new InsertRow('rule_versions', [...Rules::row($this->company, $ended, 'free', $template[0]->sentence, '[2026-11-01 08:00:00+00,)'), 'origin' => 'template', 'origin_ref' => $template[0]->id]));
    CompanyActions::run($this->company, new AdoptRuleTemplates('flooring'), actor: Rules::tradesman($this->company));

    expect(($this->note)())->toBeNull();
});

it('firma kartu s dohodami oboru odmítla: další zápis oboru ji znovu nepobídne', function () {
    expect(($this->writeTrade)('podlahy'))->toBe(RULE_TEMPLATES_OFFER);
    TradesmanTurns::ask($this->scene, 'Ano, nabídni dohody.', [Reply::withToolCall(ProposeRuleTemplatesTool::NAME, ['trade' => 'flooring'], id: 'call_templates'), Reply::withText('Máš to na kartě.')]);
    Turns::drainEvents();
    $id = CompanyContext::run($this->company->id, fn () => (string) DB::table('proposals')->whereRaw("payload->'command'->>'type' = 'adopt_rule_templates'")->value('id'));
    Proposals::answer($this->company, $this->scene->workerId, $id, ['decision' => 'decline']);
    Turns::drainEvents();

    expect(($this->writeTrade)('parkety'))->toBe('Schváleno, je to hotové.');
});

it('obor firmy smazaný nebo zápis neprovedený: bez pobídky', function () {
    ($this->setTrade)('podlahy');
    $written = ($this->note)();
    $rejected = ($this->note)(Outcome::Rejected);
    ($this->setTrade)(null);

    expect($written)->toBe(substr(RULE_TEMPLATES_OFFER, strlen('Schváleno, je to hotové. ')))
        ->and($rejected)->toBeNull()
        ->and(($this->note)())->toBeNull();
});
