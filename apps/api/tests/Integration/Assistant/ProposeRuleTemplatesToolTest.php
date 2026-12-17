<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\ProposeRuleTemplates\ProposeRuleTemplatesTool;
use App\Domain\Proposals\Commands\AdoptRuleTemplates\AdoptRuleTemplatesCommand;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rules\Actions\AdoptRuleTemplates;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\Templates\RuleTemplates;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Výchozí dohody oboru při seznámení (#305): Bára podle oboru firmy vybere klíč šablony a navrhne nástrojem
 * `propose_rule_templates` kartu s větami šablon; jedno „ano“ řemeslníka je zapíše všechny (`adopt_rule_templates`
 * → `AdoptRuleTemplates`, zakladatel 21. 11. 2026).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | Bára navrhne obor podlahář | karta se čtyřmi větami šablony; dohody vzniknou až po souhlasu, za řemeslníka, který souhlasil |
 * | řemeslník kartu odmítne | žádná dohoda ze šablony |
 * | z jedné šablony firma dohodu už má (i ukončenou) | karta ukáže a souhlas zapíše jen zbylé |
 * | firma má celou šablonu | karta nevznikne a model ví proč |
 * | obor bez šablony | karta nevznikne, model dostane obory, které šablonu mají |
 * | stejný návrh podruhé | druhá karta nevznikne, čeká ta první |
 * | návrh po schválené kartě | karta nevznikne, dohody ze šablony se nezdvojí |
 * | šablonu potvrdila jiná firma | karta nabídne celou šablonu, souhlas zapíše všechny čtyři |
 * | šablona oboru přibude mezi kartou a souhlasem | souhlas zapíše šablonu, jak je při souhlasu (známý okraj) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    $this->sentences = array_column(app(RuleTemplates::class)->ofTrade('flooring'), 'sentence');
    $this->ids = array_column(app(RuleTemplates::class)->ofTrade('flooring'), 'id');
    $this->propose = function (string $trade) {
        $model = TradesmanTurns::ask($this->scene, 'Dělám podlahy.', [Reply::withToolCall(ProposeRuleTemplatesTool::NAME, ['trade' => $trade], id: 'call_templates'), Reply::withText('Máš to ke schválení.')]);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [AdoptRuleTemplatesCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'outcome' => $card->outcome, 'payload' => json_decode($card->payload, true)])->all());
    $this->fromTemplates = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('rule_versions')->where('origin', 'template')->orderBy('canonical_sentence')->get(['origin_ref', 'confirmed_by', 'canonical_sentence'])->map(fn (object $row) => (array) $row)->all());
    $this->answer = function (string $decision): void {
        Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[0]['id'], ['decision' => $decision]);
        Turns::drainEvents();
    };
    $this->card = fn (array $sentences): string => 'Mám se řídit výchozími dohodami oboru? '.implode(' ', array_map(fn (string $sentence) => "„{$sentence}“", $sentences));
});

afterEach(fn () => Turns::repairInserts());

it('návrh oboru podlahář: karta se čtyřmi větami, dohody zapíše až souhlas řemeslníka', function () {
    $result = ($this->propose)('flooring');
    [$card] = ($this->cards)();

    expect($result)->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['payload']['text'])->toBe(($this->card)($this->sentences))
        ->and($card['payload']['command'])->toEqual(['type' => AdoptRuleTemplatesCommand::NAME, 'input' => ['trade' => 'flooring']])
        ->and(($this->fromTemplates)())->toBe([]);

    ($this->answer)('approve');
    $rules = ($this->fromTemplates)();
    $expected = array_map(fn (string $id, string $sentence) => ['origin_ref' => $id, 'confirmed_by' => $this->scene->workerId, 'canonical_sentence' => $sentence], $this->ids, $this->sentences);

    expect($rules)->toEqualCanonicalizing($expected)
        ->and(($this->cards)()[0]['outcome'])->toBe('approved');
});

it('odmítnutá karta žádnou dohodu nezapíše', function () {
    ($this->propose)('flooring');

    ($this->answer)('decline');

    expect(($this->fromTemplates)())->toBe([])
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Declined->value);
});

it('šablona, ze které firma dohodu už má, na kartě ani v zápisu není', function () {
    $company = $this->scene->company;
    $ended = Rules::identity($company, RuleState::Ended);
    Rules::run($company, new InsertRow('rule_versions', [...Rules::row($company, $ended, 'free', $this->sentences[0], '[2026-11-01 08:00:00+00,)'), 'origin' => 'template', 'origin_ref' => $this->ids[0]]));

    ($this->propose)('flooring');
    ($this->answer)('approve');

    expect(($this->cards)()[0]['payload']['text'])->toBe(($this->card)(array_slice($this->sentences, 1)))
        ->and(array_column(($this->fromTemplates)(), 'origin_ref'))->toEqualCanonicalizing($this->ids);
});

it('firma má celou šablonu: karta nevznikne a model ví proč', function () {
    CompanyActions::run($this->scene->company, new AdoptRuleTemplates('flooring'), actor: Rules::tradesman($this->scene->company));

    $result = ($this->propose)('flooring');

    expect($result)->toBe(['Nic se nenavrhlo: Výchozí dohody tohohle oboru už firma má, i ty, které řemeslník mezitím ukončil nebo upravil.', true])
        ->and(($this->cards)())->toBe([]);
});

it('obor bez šablony: karta nevznikne a model dostane obory, které šablonu mají', function () {
    $result = ($this->propose)('plumbing');

    expect($result)->toBe(['Nic se nenavrhlo: Pro tenhle obor výchozí dohody nemám. Výchozí dohody mám pro obory: flooring. Když mezi nimi obor firmy není, nic nenavrhuj.', true])
        ->and(($this->cards)())->toBe([]);
});

it('stejný návrh podruhé druhou kartu nezaloží', function () {
    ($this->propose)('flooring');

    $again = ($this->propose)('flooring');
    $cards = ($this->cards)();

    expect($cards)->toHaveCount(1)
        ->and($again)->toBe([CardInResults::said($cards[0]['payload']['text'], ProposeDecision::PENDING), false]);
});

it('po schválené kartě další návrh kartu nezaloží a dohody ze šablony se nezdvojí', function () {
    ($this->propose)('flooring');
    ($this->answer)('approve');

    $again = ($this->propose)('flooring');

    expect($again)->toBe(['Nic se nenavrhlo: Výchozí dohody tohohle oboru už firma má, i ty, které řemeslník mezitím ukončil nebo upravil.', true])
        ->and(($this->cards)())->toHaveCount(1)
        ->and(($this->fromTemplates)())->toHaveCount(4);
});

it('šablona potvrzená v jiné firmě kartu ani zápis neovlivní', function () {
    $other = Companies::create('Novák podlahy');
    CompanyActions::run($other, new AdoptRuleTemplates('flooring'), actor: Rules::tradesman($other));

    ($this->propose)('flooring');
    ($this->answer)('approve');

    expect(($this->cards)()[0]['payload']['text'])->toBe(($this->card)($this->sentences))
        ->and(array_column(($this->fromTemplates)(), 'origin_ref'))->toEqualCanonicalizing($this->ids);
});

it('šablona, která přibude mezi kartou a souhlasem, se zapíše se souhlasem', function () {
    ($this->propose)('flooring');
    // Sdílenou tabulku šablon úklid nečistí, proto se řádek po testu smaže.
    $added = (string) Str::uuid7();
    DB::connection(Connections::OWNER)->table('rule_templates')->insert(['id' => $added, 'trade' => 'flooring', 'kind' => 'free', 'scope_type' => 'company', 'params' => '{}', 'canonical_sentence' => 'Pátá.', 'position' => 99]);

    try {
        ($this->answer)('approve');

        expect(($this->cards)()[0]['payload']['text'])->toBe(($this->card)($this->sentences))
            ->and(array_column(($this->fromTemplates)(), 'origin_ref'))->toEqualCanonicalizing([...$this->ids, $added]);
    } finally {
        DB::connection(Connections::OWNER)->table('rule_templates')->where('id', $added)->delete();
    }
});
