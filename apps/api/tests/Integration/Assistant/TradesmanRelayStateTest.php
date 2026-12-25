<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\FollowUp\AnswerRelay;
use App\Domain\Assistant\FollowUp\UnsentMessages;
use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Tah řemeslníka u jeho odpovědi na věc od zákazníka ví, co odpověděl a jestli to zákazník už má (#1819, živé přehrání
 * PR #2361). Bez toho Bára řemeslníkovi, který slevu ťukl, řekla „žádnou odpověď jsi mi nedal“ (S6) a o zprávě, která
 * čekala na jeho souhlas, „slevu jsem zákazníkovi předala“.
 *
 * | Řemeslník | `outcome` karty v historii |
 * |---|---|
 * | ťukl slevu, čeká karta „Poslat nabídku?“ | `choice` = jeho volba, `relay` = čeká na souhlas |
 * | tu kartu schválil | `relay` = odešla |
 * | kartu „Poslat nabídku?“ odmítl | `relay` = zákazník nic nedostal; u odmítnuté karty `customer_waiting` |
 * | ťukl volbu bez slevy | `choice` = jeho volba, `relay` = připravuje se, pak odešla |
 * | odpověděl větou, navazující tah ještě neběžel | `relay` = připravuje se |
 * | totéž, zpráva čeká na jeho souhlas | `relay` = čeká na souhlas |
 * | předání zavřel s tím, že zákazníkovi nic nenapíše | `relay` není |
 */

uses(CleanDatabase::class);

const TRS_TAP = 'Po slevě 10 %: 6 300 Kč';
const TRS_NO_DISCOUNT = 'Bez slevy: 7 000 Kč';

beforeEach(function () {
    Proposals::registerTestModules();
    PriceList::acceptSignatures();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    Rules::messagesDefault($this->company);
    app(EventConsumers::class)->run();
    $customer = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444', 'Dostanu slevu 10 %?');
    $quote = CompanyActions::run($this->company, new CreateQuote(Jobs::create($this->company, $customer['person']), Quotes::content()))->data['quote_id'];
    expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    BlindFake::knows($quote, 'nabídka z přípravy testu; v rozhovoru je id z výsledku get_job_details');
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 1000, 'quote_id' => $quote]])]);
    Turns::run($this->company, $customer['room']);
    $this->handoff = CompanyContext::run($this->company->id, fn () => Proposal::query()->where('type', 'question')->sole()->id);
    Outbound::at('2026-11-09 10:30');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** @return array<string, mixed> výsledek karty předání, jak ho nese historie v tahu řemeslníka */
function trsOutcome(mixed $test): array
{
    $model = TradesmanTurns::ask($test->scene, 'Jak to vypadá s Novákovou?', [Reply::withText('Podívám se.'), ReplyTurns::checkPasses()]);
    $history = TradesmanTurns::subject(FollowUpTurns::turnPrompt($model)->system)['conversation']['history'];
    $outcomes = array_values(array_filter($history, fn (array $entry): bool => ($entry['proposal_id'] ?? null) === $test->handoff && isset($entry['outcome'])));
    expect($outcomes)->toHaveCount(1);

    return $outcomes[0]['outcome'];
}

it('sleva ťuknutím: tah ví, co řemeslník odklikl, a že zákaznice nabídku ještě nemá; po schválení, že odešla', function () {
    CardAnswers::answer($this->scene, $this->handoff, ['option' => TRS_TAP]);
    $waits = trsOutcome($this);
    $send = CompanyContext::run($this->company->id, fn () => Proposal::query()->where('follows_id', $this->handoff)->where('status', ProposalStatus::Pending)->sole());

    expect($waits)->toMatchArray(['result' => 'answered', 'choice' => TRS_TAP, 'relay' => AnswerRelay::FACTS[AnswerRelay::WAITS]]);

    Outbound::at('2026-11-09 10:40');
    expect(Proposals::answer($this->company, $this->scene->workerId, $send->id, ['decision' => 'approve'], new DeviceSignature($send->payload_hash, Quotes::SIGNED))->ok())->toBeTrue();
    Turns::drainEvents();

    expect(trsOutcome($this))->toMatchArray(['choice' => TRS_TAP, 'relay' => AnswerRelay::FACTS[AnswerRelay::SENT]]);
});

it('kartu „Poslat nabídku?“ odmítl: tah ví, co předtím odklikl a že zákaznice nic nedostala', function () {
    CardAnswers::answer($this->scene, $this->handoff, ['option' => TRS_TAP]);
    Turns::drainEvents();
    $send = CompanyContext::run($this->company->id, fn () => Proposal::query()->where('follows_id', $this->handoff)->where('status', ProposalStatus::Pending)->sole());
    Outbound::at('2026-11-09 10:40');
    CardAnswers::answer($this->scene, $send->id, ['decision' => 'decline']);
    Turns::drainEvents();

    expect(trsOutcome($this))->toMatchArray(['choice' => TRS_TAP, 'relay' => AnswerRelay::FACTS[AnswerRelay::NOTHING]]);
    // Sama odmítnutá karta: zpráva s nabídkou neodešla a zákaznice na odpověď o slevě pořád čeká.
    $declined = CompanyContext::run($this->company->id, fn () => app(CardOutcomes::class)->of([$send->id => $send->refresh()])[$send->id]);
    expect($declined)->toMatchArray(['result' => 'declined', 'customer_waiting' => true, 'customer_waiting_since' => '2026-11-09T10:00:00+01:00'])
        ->and($declined['message']['status'])->toBe(UnsentMessages::NOT_SENT);
});

it('zákaznice se zeptá znovu, zatímco karta „Poslat nabídku?“ čeká: Bářina odpověď, že ji připravuje, odejde a nové předání nevznikne', function () {
    CardAnswers::answer($this->scene, $this->handoff, ['option' => TRS_TAP]);
    Turns::drainEvents();
    $room = CompanyContext::run($this->company->id, fn () => Proposal::query()->findOrFail($this->handoff)->subject_id);
    $handoffs = count(Turns::handoffs($this->company));
    Rooms::sms($this->company, '+420777555444', 'Tak co ta sleva?');
    FakeModel::swap([ReplyTurns::call('Odpověď pro vás připravuju, brzy se ozvu.'), ReplyTurns::checkPasses()]);

    Turns::run($this->company, $room);

    expect(array_column(Turns::outbound($this->company, $room), 'body'))->toContain('Odpověď pro vás připravuju, brzy se ozvu.')
        ->and(Turns::handoffs($this->company))->toHaveCount($handoffs);
});

it('ťukl volbu bez slevy: tah ví, co odklikl, a zpráva se nejdřív připravuje, pak odejde bez další karty', function () {
    CardAnswers::answer($this->scene, $this->handoff, ['option' => TRS_NO_DISCOUNT]);
    Turns::drainEvents();
    $preparing = trsOutcome($this);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Pan Hájek slevu bohužel nedá.', [['kind' => 'relayed_terms']]), ReplyTurns::checkPasses()]);

    expect($preparing)->toMatchArray(['choice' => TRS_NO_DISCOUNT, 'relay' => AnswerRelay::FACTS[AnswerRelay::PREPARING]])
        ->and(trsOutcome($this))->toMatchArray(['choice' => TRS_NO_DISCOUNT, 'relay' => AnswerRelay::FACTS[AnswerRelay::SENT]]);
});

it('odpověď větou: zpráva se nejdřív připravuje, pak čeká na jeho souhlas, nikdy není předaná', function () {
    FollowUpTurns::close($this->scene, $this->handoff, 'Ano, těch 10 % jí dej.');
    Turns::drainEvents();
    $preparing = trsOutcome($this);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Pan Hájek vám slevu 10 % dá.', [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses()]);

    expect($preparing['relay'] ?? null)->toBe(AnswerRelay::FACTS[AnswerRelay::PREPARING])
        ->and(trsOutcome($this)['relay'] ?? null)->toBe(AnswerRelay::FACTS[AnswerRelay::WAITS]);
});

it('předání zavřené s tím, že zákaznici nic nenapíše: o předání tah nic netvrdí', function () {
    FollowUpTurns::close($this->scene, $this->handoff, 'Zavolám jí sám.', tell: false);
    Turns::drainEvents();

    expect(trsOutcome($this))->not->toHaveKey('relay');
});
