<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanSaid;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\People\Person;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Nález kontroly ve zprávě z rozhovoru s řemeslníkem po sobě nechá čekající krok (#2311; zakladatel 24. 12. 2026: „Ano, nález
 * ukázat na kartě (Doporučeno)“). Živá zkouška: po nálezu nezůstalo nic, Bára se ptala jen v odpovědi a po „Ano.“ soudila
 * tatáž kontrola znovu z volného textu, třikrát dokola. Dohoda o zprávách je výchozí „sama“, zákaznice je po představení.
 *
 * | Co se stane | Výsledek |
 * |---|---|
 * | první nález v tahu | nic neodejde, nic nečeká, Bára má další pokus |
 * | druhý nález v tahu | nic neodejde; totéž znění čeká na jeho ano a karta označí místo, které kontrola nenašla |
 * | totéž v okně zpráv na jeho pokyn i s dohodou „zeptej se“ | stejně: zpráva s nálezem sama neodejde nikdy |
 * | „Ano.“ větou nebo ťuknutím | odejde přesně to znění, hned i ve 21:00, kontrola se znovu nevolá |
 * | „Ano, ale…“ | změněné znění jde znovu kontrolou |
 * | „Ne.“ | nic neodejde a nic nečeká |
 * | kontrola místo neopsala doslova ze zprávy | karta ho neukáže, jen řekne, že něco ověřit nejde |
 * | příjemce píše za zákazníka firmy | kontrola dostane, za koho píše, jako fakt |
 */

uses(CleanDatabase::class);

const WCF_TEXT = 'Pane Dvořáku, v pondělí 16. 11. přivezu brusku už v 7:00.';

const WCF_MORE = 'Pane Dvořáku, v pondělí 16. 11. přivezu brusku už v 7:00, klíče nechte u souseda.';

const WCF_SAID = 'Dvořákovi v pondělí přivezu brusku už v sedm, dej mu vědět.';

const WCF_PHONE = '+420777555111';

beforeEach(function () {
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->default = Rules::messagesDefault($this->scene->company);
    // Představení dostal ve dne; kdy se píše, říká každý test.
    $this->room = WriteCustomerScene::introduced($this->scene, 'Karel Dvořák', WCF_PHONE)['room'];
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Verdikt kontroly: nález u každé citace z `$quotes` a odpověď na otázku po pokynu. */
function wcfVerdict(array $quotes = ['v 7:00'], bool $instructed = true): Reply
{
    $checked = array_map(fn (string $quote): array => ['quote' => $quote, 'reason' => 'řemeslník řekl jen „v sedm“ u jiného zákazníka', 'is_finding' => true], $quotes);

    return Reply::withText(json_encode(['checked' => $checked, InstructedMessageChannel::INSTRUCTED => $instructed], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

/** Volání `write_customer` Dvořákovi. @param array<string, mixed> $input */
function wcfWrite(Appointments $scene, string $id = 'call_write', array $input = []): Closure
{
    return WriteCustomerScene::write($scene, ['name' => 'Karel Dvořák', 'text' => WCF_TEXT, ...$input], $id);
}

/** Tah, ve kterém kontrola najde údaj dvakrát; vrátí model tahu. @param array<string, mixed> $input */
function wcfFoundTwice(Appointments $scene, array $input = [], ?Reply $second = null): FakeModel
{
    $model = TradesmanTurns::ask($scene, WCF_SAID, [
        wcfWrite($scene, 'call_first', $input), wcfVerdict(),
        wcfWrite($scene, 'call_second', $input), $second ?? wcfVerdict(),
        Reply::withText('Zprávu pro pana Dvořáka mám připravenou, jen si nemám podle čeho ověřit čas 7:00. Mám ji poslat?'),
    ]);
    Turns::drainEvents();

    return $model;
}

/** @return list<array<string, mixed>> zprávy zákazníkovi, které čekají na jeho ano */
function wcfWaiting(Appointments $scene): array
{
    return array_values(array_filter(WriteCustomerScene::cards($scene), fn (array $card) => $card['type'] === 'approval' && $card['status'] === ProposalStatus::Pending->value));
}

/** @return list<string> znění zpráv, které Bára zákazníkovi napsala */
function wcfBodies(Appointments $scene): array
{
    return array_map(fn (RoomMessage $message) => $message->body, WriteCustomerScene::sent($scene));
}

/** @return list<Prompt> volání kontroly zahajované zprávy v tahu */
function wcfChecks(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));
}

/** Volání `answer_card` s rozhodnutím `$decision` a jeho slovy `$said`. */
function wcfAnswer(string $card, string $said, string $decision = 'approve'): Reply
{
    return Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => $said, 'answer' => ['decision' => $decision]], id: 'call_answer');
}

/** Znění, které karta `$card` po schválení pošle. @param array<string, mixed> $card */
function wcfCardBody(array $card): string
{
    return json_decode((string) $card['payload'], true, flags: JSON_THROW_ON_ERROR)['command']['input']['reply']['text'];
}

it('první nález v tahu: nic neodejde, nic nečeká a Bára má další pokus', function () {
    Outbound::at('2026-11-09 21:00');
    $model = TradesmanTurns::ask($this->scene, WCF_SAID, [wcfWrite($this->scene), wcfVerdict(), Reply::withText('Čas si ověřím.')]);
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(WriteCustomerTool::UNSENT)->toEndWith(InstructedMessageChannel::INSTEAD)
        ->and(wcfBodies($this->scene))->toBe([])
        ->and(wcfWaiting($this->scene))->toBe([]);
});

it('druhý nález v tahu: zpráva sama neodejde, totéž znění čeká na jeho ano a karta označí místo bez opory', function (string $at, Closure $agreement, array $input) {
    Outbound::at($at);
    $agreement($this);

    $model = wcfFoundTwice($this->scene, $input);
    $results = ReplyTurns::results($model);
    $cards = wcfWaiting($this->scene);

    expect($results[0][1])->toBeTrue()
        ->and($results[1][1])->toBeFalse()
        ->and($results[1][0])->toStartWith(CustomerCard::PENDING)
        ->toContain(sprintf(CustomerCard::UNSUPPORTED, '„v 7:00“: řemeslník řekl jen „v sedm“ u jiného zákazníka'))
        ->not->toContain(InstructedMessageChannel::NO_ATTEMPTS)
        ->and(wcfChecks($model))->toHaveCount(2)
        ->and(wcfBodies($this->scene))->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and(WriteCustomerScene::cardText($cards[0]))->toBe('Komu: Karel Dvořák, +420 777 555 111. Napsala bych takhle, jen tohle si nemám podle čeho ověřit: „v 7:00“. Můžu to i tak poslat?')
        ->and(wcfCardBody($cards[0]))->toBe(WCF_TEXT);
})->with([
    've 21:00, dohoda „sama“' => ['2026-11-09 21:00', fn () => null, []],
    'v okně zpráv na jeho pokyn' => ['2026-11-09 11:00', fn () => null, []],
    'dohoda „zeptej se“' => ['2026-11-09 11:00', fn (object $test) => Rules::id(Rules::agree($test->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages'], supersedes: $test->default)), []],
    'chce znění vidět' => ['2026-11-09 11:00', fn () => null, [TradesmanWriting::SHOW_FIRST => true]],
]);

it('druhý pokus bez nálezu odejde hned a nic nečeká', function () {
    Outbound::at('2026-11-09 21:00');
    $model = wcfFoundTwice($this->scene, second: Reply::withText(json_encode(['checked' => [], InstructedMessageChannel::INSTRUCTED => true], JSON_THROW_ON_ERROR)));

    expect(ReplyTurns::results($model)[1][1])->toBeFalse()
        ->and(wcfBodies($this->scene))->toBe([WCF_TEXT])
        ->and(wcfWaiting($this->scene))->toBe([]);
});

it('„Ano.“ na otázku jen v odpovědi a pak „Ano.“ na připravenou zprávu: odejde přesně to znění a kontrola se už nevolá', function (bool $tapped) {
    // Živá zkouška k2: po prvním nálezu se Bára zeptala jen v odpovědi a „Ano.“ šlo třikrát dokola.
    Outbound::at('2026-11-09 21:00');
    TradesmanTurns::ask($this->scene, WCF_SAID, [wcfWrite($this->scene), wcfVerdict(), Reply::withText('Mám mu napsat, že brusku přivezeš v pondělí v 7:00?')]);
    Turns::drainEvents();
    Outbound::at('2026-11-09 21:01');
    TradesmanTurns::ask($this->scene, 'Ano.', [
        wcfWrite($this->scene, 'call_first'), wcfVerdict(), wcfWrite($this->scene, 'call_second'), wcfVerdict(),
        Reply::withText('Zprávu mám připravenou, jen si nemám podle čeho ověřit čas 7:00. Mám ji poslat?'),
    ]);
    Turns::drainEvents();
    [$card] = wcfWaiting($this->scene);
    $before = wcfBodies($this->scene);

    Outbound::at('2026-11-09 21:02');
    if ($tapped) {
        expect(Proposals::answer($this->scene->company, $this->scene->workerId, (string) $card['id'], ['decision' => 'approve'])->ok())->toBeTrue();
        $checks = [];
    } else {
        $model = TradesmanTurns::ask($this->scene, 'Ano.', [wcfAnswer((string) $card['id'], 'Ano.'), Reply::withText('Odesláno.')]);
        $checks = wcfChecks($model);
    }
    Turns::drainEvents();
    $sent = WriteCustomerScene::sent($this->scene);
    Outbound::dispatch('2026-11-09 21:05');

    expect($before)->toBe([])
        ->and($checks)->toBe([])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->body->toBe(WCF_TEXT)->initiated_by->toBe(InitiatedBy::Tradesman)->held_until->toBeNull()
        ->and(Outbound::message($this->scene->company, $sent[0]->id))->status->toBe(OutboundStatus::Sent)
        ->and(wcfWaiting($this->scene))->toBe([]);
})->with(['větou' => [false], 'ťuknutím' => [true]]);

it('„Ano, ale…“: připravená zpráva se vezme zpět a změněné znění jde znovu kontrolou', function (Closure $verdicts, array $bodies, int $waiting) {
    Outbound::at('2026-11-09 21:00');
    wcfFoundTwice($this->scene);
    [$card] = wcfWaiting($this->scene);

    Outbound::at('2026-11-09 21:01');
    $model = TradesmanTurns::ask($this->scene, 'Ano, ale napiš tam i, ať nechá klíče u souseda.', [
        Reply::withToolCall(WithdrawProposalTool::NAME, ['proposal_id' => (string) $card['id']], id: 'call_withdraw'),
        ...$verdicts($this->scene),
        Reply::withText('Hotovo.'),
    ]);
    Turns::drainEvents();

    expect(ReplyTurns::firstMessage(wcfChecks($model)[0]))->toContain('klíče nechte u souseda')
        ->and(Proposals::load($this->scene->company, (string) $card['id'])->status)->toBe(ProposalStatus::Withdrawn)
        ->and(wcfBodies($this->scene))->toBe($bodies)
        ->and(array_map(wcfCardBody(...), wcfWaiting($this->scene)))->toBe(array_fill(0, $waiting, WCF_MORE));
})->with([
    'nové znění projde: odejde' => [fn (Appointments $scene) => [wcfWrite($scene, 'call_more', ['text' => WCF_MORE]), Reply::withText(json_encode(['checked' => [], InstructedMessageChannel::INSTRUCTED => true], JSON_THROW_ON_ERROR))], [WCF_MORE], 0],
    'kontrola v něm zase něco najde dvakrát: čeká nové znění' => [fn (Appointments $scene) => [wcfWrite($scene, 'call_more', ['text' => WCF_MORE]), wcfVerdict(), wcfWrite($scene, 'call_again', ['text' => WCF_MORE]), wcfVerdict()], [], 1],
]);

it('„Ne.“: nic neodejde a nic nečeká', function (bool $tapped) {
    Outbound::at('2026-11-09 21:00');
    wcfFoundTwice($this->scene);
    [$card] = wcfWaiting($this->scene);

    Outbound::at('2026-11-09 21:01');
    if ($tapped) {
        expect(Proposals::answer($this->scene->company, $this->scene->workerId, (string) $card['id'], ['decision' => 'decline'])->ok())->toBeTrue();
    } else {
        TradesmanTurns::ask($this->scene, 'Ne.', [wcfAnswer((string) $card['id'], 'Ne.', 'decline'), Reply::withText('Dobře, neposílám.')]);
    }
    Turns::drainEvents();
    Outbound::dispatch('2026-11-09 21:05');

    expect(wcfBodies($this->scene))->toBe([])
        ->and(wcfWaiting($this->scene))->toBe([])
        ->and(Proposals::load($this->scene->company, (string) $card['id'])->status)->toBe(ProposalStatus::Answered);
})->with(['větou' => [false], 'ťuknutím' => [true]]);

it('karta ukáže jen místa opsaná doslova ze zprávy, každé jednou; důvody kontroly na ní nejsou', function (array $quotes, string $sentence) {
    Outbound::at('2026-11-09 21:00');
    wcfFoundTwice($this->scene, second: wcfVerdict($quotes));
    [$card] = wcfWaiting($this->scene);

    expect(WriteCustomerScene::cardText($card))->toBe($sentence)->not->toContain('jiného zákazníka');
})->with([
    'dvě místa, jedno dvakrát' => [['v 7:00', 'v pondělí 16. 11.', 'v 7:00'], 'Komu: Karel Dvořák, +420 777 555 111. Napsala bych takhle, jen tohle si nemám podle čeho ověřit: „v 7:00“, „v pondělí 16. 11.“. Můžu to i tak poslat?'],
    'citace, která ve zprávě není' => [['v sedm ráno'], 'Komu: Karel Dvořák, +420 777 555 111. Napsala bych takhle, jen si v tom nemám všechno podle čeho ověřit. Můžu to i tak poslat?'],
    'nález bez citace' => [[''], 'Komu: Karel Dvořák, +420 777 555 111. Napsala bych takhle, jen si v tom nemám všechno podle čeho ověřit. Můžu to i tak poslat?'],
]);

it('po zprávě, která čeká kvůli nálezu, jde zpráva jinému zákazníkovi v témže tahu normálně kontrolou a odejde', function () {
    WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    Outbound::at('2026-11-09 11:00');
    $other = 'Paní Nováková, pošlete nám prosím fotky koupelny.';

    $model = TradesmanTurns::ask($this->scene, WCF_SAID.' A Novákové napiš o fotky koupelny.', [
        wcfWrite($this->scene, 'call_first'), wcfVerdict(), wcfWrite($this->scene, 'call_second'), wcfVerdict(),
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => $other], 'call_other'),
        Reply::withText(json_encode(['checked' => [], InstructedMessageChannel::INSTRUCTED => true], JSON_THROW_ON_ERROR)),
        Reply::withText('Hotovo.'),
    ]);
    Turns::drainEvents();

    expect(wcfChecks($model))->toHaveCount(3)
        ->and(wcfBodies($this->scene))->toBe([$other])
        ->and(array_map(wcfCardBody(...), wcfWaiting($this->scene)))->toBe([WCF_TEXT]);
});

it('příjemce, který píše za zákazníka firmy: kontrola dostane, za koho píše, jako fakt; u zákazníka pole chybí', function () {
    $eva = People::create($this->scene->company, 'Eva Dvořáková', '+420777555222', roles: []);
    expect(Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, $eva))->ok())->toBeTrue();
    BlindFake::knows($eva, 'person_id kontaktní osoby, skutečný model ho má z contacts zakázky');
    Outbound::at('2026-11-09 11:00');
    $room = CompanyContext::run($this->scene->company->id, fn () => RoomCustomer::roomIdOfPerson($this->scene->customerId));
    WriteCustomerScene::greeted($this->scene, $room);
    expect((string) Rooms::sms($this->scene->company, '+420777555222', 'Tady Eva, řeším to za manžela.', roomPersonId: $this->scene->customerId)->roomId)->toBe($room);
    WriteCustomerScene::drain();
    $customer = CompanyContext::run($this->scene->company->id, fn () => Person::query()->with('identifiers')->findOrFail($this->scene->customerId)->shownName());
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, ReplyTurns::checkPasses());
    $recipient = fn (FakeModel $model): array => array_column(ReplyTurns::checkInput(wcfChecks($model)[0])['facts'], 'content', 'kind')[ClaimCheck::RECIPIENT];

    $hers = $recipient(TradesmanTurns::ask($this->scene, 'Napiš jeho ženě, že klíče nechám u souseda.', [
        WriteCustomerScene::write($this->scene, ['person_id' => $eva, 'text' => 'Paní Dvořáková, klíče nechám u souseda.'], 'call_a'),
        WriteCustomerScene::write($this->scene, ['person_id' => $eva, 'text' => 'Paní Dvořáková, klíče nechám u souseda.'], 'call_b'),
        Reply::withText('Hotovo.'),
    ]));
    $his = $recipient(TradesmanTurns::ask($this->scene, 'Napiš Dvořákovi, ať pošle fotky.', [wcfWrite($this->scene, input: ['text' => 'Pane Dvořáku, pošlete nám prosím fotky.']), Reply::withText('Hotovo.')]));

    expect($hers['name'])->toBe('Eva Dvořáková')
        ->and($hers[TradesmanSaid::WRITES_FOR])->toBe([$customer])
        ->and($his['name'])->toBe('Karel Dvořák')
        ->and($his)->not->toHaveKey(TradesmanSaid::WRITES_FOR)
        ->and(app(InitiatedMessageCheck::class)->instructions())
        ->toContain('Za které zákazníky recipient firmě píše, říká content.writes_for u recipient, když ho má: člověk označený vztahem k některému z nich je recipient.')
        ->not->toContain('tak to neověřuj')
        ->and(InstructedMessageChannel::INSTRUCTED_DESCRIPTION)->toContain('řiď se content.writes_for u recipient');
});
