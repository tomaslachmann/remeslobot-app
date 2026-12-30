<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\WriteCustomer\CardNote\OwnTextCardNote;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\SaidAgreements;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Vlastní text z myšlení a dohody na rozsahu zakázky (#2537, scénáře 14 a 15 přílohy ADR 0051); z rozhovoru `OwnTextJobScopeTest`.
 * Zakázku textu Bára jen navrhuje, i když je to zakázka, nad kterou myslí: potvrdí ji řemeslník na kartě.
 *
 * | Myšlení | Dohody | Co se stane |
 * |---|---|---|
 * | nad místností, zpráva bez zakázky (14) | na Koupelně nepiš | jedna karta výjimky: zakázka, dohoda a že to není jisté; po „ano“ odejde jen tahle zpráva |
 * | totéž a navíc zákaz u zákazníka nebo „mluvím jen já“ | | nic neodejde ani na kartě |
 * | nad Kuchyní | na Koupelně nepiš / „zeptej se“ | karta řekne obě zakázky, po schválení odejde o Kuchyni |
 * | nad Koupelnou | na Koupelně nepiš | nic neodejde ani na kartě |
 * | po odpovědi na otázku položenou nad Kuchyní | na Koupelně nepiš / „zeptej se“ | odejde o Kuchyni: zakázku řekl záznam karty |
 * | nad místností (15) | na Koupelně „zeptej se“ | karta se zněním a důvodem |
 * | nad Kuchyní, zpráva už čeká ve frontě | mezitím na Koupelně nepiš | převzetí ji stáhne: zakázku nikdo nepotvrdil |
 * | nad Kuchyní, karta schválená, zpráva čeká ve frontě | mezitím na Koupelně nepiš | odejde: zakázku potvrdil řemeslník |
 */

uses(CleanDatabase::class);

const WATCHER_JOB_TEXT = 'Dobrý den, prosím o fotky, ať víme, co s sebou.';

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    Rules::messagesDefault($this->company);
    $this->room = WatcherThoughts::room($this->scene);
    $this->bathroom = Jobs::create($this->company, $this->scene->customerId, 'Koupelna');
    $this->kitchen = Jobs::create($this->company, $this->scene->customerId, 'Kuchyň');
    BlindFake::knows($this->kitchen, 'zakázku má z odpovědi nástroje v dřívějším myšlení');
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, ReplyTurns::checkPasses());
    $this->agree = fn (string $kind, array $params): string => Rules::id(Rules::agree($this->company, $kind, 'job', $this->bathroom, Rules::COMPOSED, $params));
    $this->forbid = fn (): string => ($this->agree)('never_initiate', ['forbids' => true]);
    $this->write = fn (array $input = []): Reply => Reply::withToolCall(WriteCustomerTool::NAME, ['text' => WATCHER_JOB_TEXT, 'topic' => 'messages', ...$input], id: 'call_customer');
    // Myšlení nad zakázkou `$job`, bez ní nad místností.
    $this->think = function (?string $job, Reply ...$replies): FakeModel {
        if ($job !== null) {
            return WatcherThoughts::job($this->scene, [...$replies, ReplyTurns::silent()], $job);
        }
        WatcherThoughts::cue($this->scene);
        $model = FakeModel::swap([...$replies, ReplyTurns::silent()]);
        Turns::run($this->company, $this->room, AssistantMode::Watcher);

        return $model;
    };
    $this->cards = fn (string $type): array => array_values(array_filter(Outbound::proposals($this->company), fn (Proposal $card) => $card->type === $type));
    $this->messages = fn (): array => array_values(array_filter(Outbound::outgoing($this->company, $this->room), fn (RoomMessage $message) => $message->held_as_assistant));
    $this->answer = function (Proposal $card, array $answer): Proposal {
        expect(Proposals::answer($this->company, $this->scene->workerId, $card->id, $answer)->ok())->toBeTrue();
        Turns::drainEvents();

        return Proposals::load($this->company, $card->id);
    };
    $this->claim = fn (RoomMessage $message): array => app(Actions::class)->run(Actor::system($this->company->id), new ClaimMessage($message->id))->data;
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

// Zakladatel 30. 12. 2026: „Scénář 14 schvaluji jako jednu kartu s jednorázovým souhlasem“.
it('scénář 14: zprávu z myšlení nad místností dá zákaz na jedné z otevřených zakázek na kartu výjimky a po „ano“ odejde', function () {
    ($this->forbid)();

    ($this->think)(null, ($this->write)());
    $sent = ($this->messages)();
    $cards = ($this->cards)('approval');

    expect($sent)->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and(($this->cards)('question'))->toBe([])
        ->and($cards[0]->payload['text'])->toEndWith('Mám poslat jen tuhle jednu zprávu?'.sprintf(SaidAgreements::OF_JOB, 'Koupelna', '„Sama nezahajuj zprávy.“').OwnTextCardNote::UNCERTAIN[0]);

    expect(($this->answer)($cards[0], ['decision' => 'approve'])->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_map(fn (RoomMessage $message) => [$message->body, $message->job_id], ($this->messages)()))->toBe([[WATCHER_JOB_TEXT, null]]);
});

it('výjimka se nenabídne, když zprávu z myšlení drží i něco jistého: zákaz u zákazníka nebo „mluvím jen já“', function (Closure $also, string $refusal) {
    ($this->forbid)();
    $also($this);

    $model = ($this->think)(null, ($this->write)());

    expect(ReplyTurns::results($model)[0])->toBe([$refusal, true])
        ->and(($this->messages)())->toBe([])
        ->and(($this->cards)('approval'))->toBe([]);
})->with([
    'zákaz u zákazníka' => [fn (object $test) => Rules::id(Rules::agree($test->company, 'never_initiate', 'person', $test->scene->customerId, Rules::COMPOSED, ['forbids' => true])), sprintf(TemplateGuards::AGREEMENT, 'Sama nezahajuj zprávy.')],
    '„mluvím jen já“' => [fn (object $test) => Outbound::silent($test->company, $test->scene->customerId), TemplateGuards::SILENT],
]);

it('po odpovědi řemeslníka na otázku Báry předá jeho slova o jiné zakázce, než která má zákaz, až s jeho „ano“', function () {
    ($this->forbid)();
    ($this->think)(null, Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám si říct o fotky kuchyně?', 'options' => ['Ano', 'Ne']], id: 'call_ask'));
    Turns::drainEvents();
    ($this->answer)(($this->cards)('question')[0], ['option' => 'Ano']);
    FakeModel::swap([($this->write)(['job_id' => $this->kitchen]), ReplyTurns::silent()]);
    Turns::run($this->company, $this->room, AssistantMode::Watcher);
    $sent = ($this->messages)();
    [$card] = ($this->cards)('approval');

    expect($sent)->toBe([])
        ->and($card->payload['text'])->toEndWith(sprintf(SaidAgreements::OF_JOB, 'Koupelna', '„Sama nezahajuj zprávy.“').sprintf(OwnTextCardNote::ABOUT, 'Kuchyň'))
        ->and(($this->answer)($card, ['decision' => 'approve'])->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_map(fn (RoomMessage $message) => [$message->body, $message->job_id], ($this->messages)()))->toBe([[WATCHER_JOB_TEXT, $this->kitchen]]);
});

it('odpověď na otázku, kterou Bára položila nad zakázkou: zakázku řekl záznam karty, slova odejdou bez druhého potvrzení', function (Closure $rule) {
    $rule($this);
    ($this->think)($this->kitchen, Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám si říct o fotky kuchyně?', 'options' => ['Ano', 'Ne']], id: 'call_ask'));
    Turns::drainEvents();
    ($this->answer)(($this->cards)('question')[0], ['option' => 'Ano']);
    ($this->think)($this->kitchen, ($this->write)());

    expect(array_map(fn (RoomMessage $message) => [$message->body, $message->job_id], ($this->messages)()))->toBe([[WATCHER_JOB_TEXT, $this->kitchen]])
        ->and(($this->cards)('approval'))->toBe([]);
})->with([
    'zákaz na jiné zakázce' => [fn (object $test) => ($test->forbid)()],
    '„zeptej se“ na jiné zakázce' => [fn (object $test) => ($test->agree)('autonomy', ['level' => 'ask', 'area' => 'messages'])],
]);

it('myšlení nad jinou zakázkou zprávu samo nepošle, když na jedné z otevřených zakázek platí zákaz nebo „zeptej se“', function (string $kind, array $params, string $sentence) {
    ($this->agree)($kind, $params);

    ($this->think)($this->kitchen, ($this->write)());
    $cards = ($this->cards)('approval');

    expect(($this->messages)())->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->payload['text'])->toEndWith(" U zakázky Koupelna jsme si řekli: „{$sentence}“ Píšu o zakázce Kuchyň.")
        // Karta ukáže i kanál a adresu: schválení zakázku potvrdí, takže zpráva má kudy odejít.
        ->and(CompanyContext::run($this->company->id, fn () => app(CustomerReplyCommand::class)->route($cards[0]->payload['command']['input'], $cards[0])))->not->toBeNull();
})->with([
    'zákaz' => ['never_initiate', ['forbids' => true], 'Sama nezahajuj zprávy.'],
    'zeptej se' => ['autonomy', ['level' => 'ask', 'area' => 'messages'], 'Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv se nejdřív zeptej.'],
]);

it('zákaz na zakázce, nad kterou Bára myslí, zprávu odmítne bez karty', function () {
    ($this->forbid)();

    $model = ($this->think)($this->bathroom, ($this->write)());

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(TemplateGuards::AGREEMENT, 'Sama nezahajuj zprávy.'), true])
        ->and(($this->messages)())->toBe([])
        ->and(($this->cards)('approval'))->toBe([]);
});

it('scénář 15: „zeptej se“ na jedné z otevřených zakázek dá zprávu z myšlení nad místností na kartu s důvodem', function () {
    ($this->agree)('autonomy', ['level' => 'ask', 'area' => 'messages']);

    ($this->think)(null, ($this->write)());
    $cards = ($this->cards)('approval');

    expect(($this->messages)())->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->payload['text'])->toEndWith(sprintf(SaidAgreements::OF_JOB, 'Koupelna', '„Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv se nejdřív zeptej.“'));
});

it('převzetí z fronty: zprávu s nepotvrzenou zakázkou zastaví i pozdější zákaz na jiné zakázce, s potvrzenou odejde', function (bool $confirmed) {
    $asks = $confirmed ? ($this->agree)('autonomy', ['level' => 'ask', 'area' => 'messages']) : null;
    ($this->think)($this->kitchen, ($this->write)());
    if ($asks !== null) {
        ($this->answer)(($this->cards)('approval')[0], ['decision' => 'approve']);
    }
    [$message] = ($this->messages)();
    ($this->forbid)();
    Outbound::at('2026-11-09 10:10');

    $claimed = ($this->claim)($message);

    expect($message->job_id)->toBe($this->kitchen)
        ->and($claimed['outcome'])->toBe($confirmed ? 'dispatching' : 'withdrawn')
        ->and($claimed['reason'] ?? null)->toBe($confirmed ? null : ClaimMessage::AGREEMENT_FORBIDS);
})->with(['zakázku nikdo nepotvrdil' => false, 'zakázku potvrdil řemeslník' => true]);
