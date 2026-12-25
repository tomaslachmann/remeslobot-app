<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanSaid;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\OwnMessages;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanAnswerChannel;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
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
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Nález kontroly ve zprávě z rozhovoru s řemeslníkem po sobě nechá čekající krok (#2311; zakladatel 24. 12. 2026: „Ano, nález
 * ukázat na kartě (Doporučeno)“, znění karty „„jen si nejsem jistá tímhle“ (Doporučeno)“). Živá zkouška: po nálezu nezůstalo
 * nic, Bára se ptala jen v odpovědi a po „Ano.“ soudila tatáž kontrola znovu z volného textu, třikrát dokola. Dohoda
 * o zprávách je výchozí „sama“, zákazník je po představení.
 *
 * | Co se stane | Výsledek |
 * |---|---|
 * | první nález v tahu, i když Bára pak jen odpoví | nic neodejde; totéž znění čeká na jeho ano a karta označí místo, kterým si kontrola není jistá |
 * | totéž v okně zpráv na jeho pokyn, s dohodou „zeptej se“, se `show_first` i bez pokynu | stejně: zpráva s nálezem sama neodejde nikdy |
 * | „Ano.“ větou nebo ťuknutím | odejde přesně to znění, hned i ve 21:00, kontrola se znovu nevolá |
 * | „Ano, ale…“ | změněné znění jde znovu kontrolou |
 * | „Ne.“ | nic neodejde a nic nečeká |
 * | kontrola místo neopsala doslova ze zprávy, nebo je z mezer a interpunkce | karta ho neukáže, jen řekne, že si není vším jistá |
 * | údaj patří jinému zákazníkovi | stejná věta karty; Bára dostane důvod a řekne ho svými slovy |
 * | prázdný text (formální chyba) | druhý pokus zůstává |
 * | obnovený tah po založení karty | karta zůstane jedna, kontrola se nevolá |
 * | příjemce píše za zákazníky firmy | kontrola dostane, za koho píše, jako fakt |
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

const WCF_REASON = 'v tradesman_said je jen „v sedm“';

/** Verdikt kontroly: nález u každé citace z `$quotes` a odpověď na otázku po pokynu; bez citací zpráva projde. */
function wcfVerdict(array $quotes = ['v 7:00'], bool $instructed = true, string $reason = WCF_REASON): Reply
{
    $checked = array_map(fn (string $quote): array => ['quote' => $quote, 'reason' => $reason, 'is_finding' => true], $quotes);

    return Reply::withText(json_encode(['checked' => $checked, InstructedMessageChannel::INSTRUCTED => $instructed], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

/** Volání `write_customer` Dvořákovi. @param array<string, mixed> $input */
function wcfWrite(Appointments $scene, string $id = 'call_write', array $input = []): Closure
{
    return WriteCustomerScene::write($scene, ['name' => 'Karel Dvořák', 'text' => WCF_TEXT, ...$input], $id);
}

/** Tah, ve kterém kontrola ve zprávě něco najde a Bára pak jen odpoví; vrátí model tahu. @param array<string, mixed> $input */
function wcfFound(Appointments $scene, array $input = [], ?Reply $verdict = null): FakeModel
{
    $model = TradesmanTurns::ask($scene, WCF_SAID, [
        wcfWrite($scene, input: $input), $verdict ?? wcfVerdict(),
        Reply::withText('Zprávu pro pana Dvořáka mám připravenou, jen si nejsem jistá časem 7:00. Mám ji poslat?'),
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
    return ReplyTurns::checkCalls($model, InitiatedMessageCheck::NAME);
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

it('první nález v tahu: zpráva sama neodejde, totéž znění čeká na jeho ano a karta označí místo, i když Bára pak jen odpoví', function (string $at, Closure $agreement, array $input, bool $instructed) {
    Outbound::at($at);
    $agreement($this);

    $model = wcfFound($this->scene, $input, wcfVerdict(instructed: $instructed));
    $results = ReplyTurns::results($model);
    $cards = wcfWaiting($this->scene);

    expect($results)->toHaveCount(1)
        ->and($results[0][1])->toBeFalse()
        ->and($results[0][0])->toStartWith(CustomerCard::PENDING)
        ->toContain(sprintf(CustomerCard::UNSURE, WCF_TEXT, '„v 7:00“: '.WCF_REASON))
        ->not->toContain(InstructedMessageChannel::NO_ATTEMPTS)
        // Ani zákaz mluvit o kontrole: model ji pak jmenuje (živé přehrání k6).
        ->and(mb_strtolower($results[0][0]))->not->toContain('kontrol')
        ->and(wcfChecks($model))->toHaveCount(1)
        ->and(wcfBodies($this->scene))->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and(WriteCustomerScene::cardText($cards[0]))->toBe('Komu: Karel Dvořák, +420 777 555 111. Napsala bych takhle, jen si nejsem jistá tímhle: „v 7:00“. Můžu to i tak poslat?')
        ->and(wcfCardBody($cards[0]))->toBe(WCF_TEXT);
})->with([
    've 21:00, dohoda „sama“' => ['2026-11-09 21:00', fn () => null, [], true],
    'v okně zpráv na jeho pokyn' => ['2026-11-09 11:00', fn () => null, [], true],
    'dohoda „zeptej se“' => ['2026-11-09 11:00', fn (object $test) => Rules::id(Rules::agree($test->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages'], supersedes: $test->default)), [], true],
    'chce znění vidět' => ['2026-11-09 11:00', fn () => null, [TradesmanWriting::SHOW_FIRST => true], true],
    'kontrola v jeho slovech pokyn nenašla' => ['2026-11-09 11:00', fn () => null, [], false],
]);

it('„Ano.“ na připravenou zprávu: odejde přesně to znění hned i ve 21:00 a kontrola se už nevolá', function (bool $tapped, bool $instructed) {
    // Živá zkouška k2: po nálezu se Bára zeptala jen v odpovědi a „Ano.“ šlo třikrát dokola. Teď její otázka stojí nad kartou.
    Outbound::at('2026-11-09 21:00');
    wcfFound($this->scene, verdict: wcfVerdict(instructed: $instructed));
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
})->with([
    'větou' => [false, true],
    'ťuknutím' => [true, true],
    'ťuknutím, kontrola pokyn nenašla' => [true, false],
]);

it('„Ano, ale…“: připravená zpráva se vezme zpět a změněné znění jde znovu kontrolou', function (Closure $verdict, array $bodies, int $waiting) {
    Outbound::at('2026-11-09 21:00');
    wcfFound($this->scene);
    [$card] = wcfWaiting($this->scene);

    Outbound::at('2026-11-09 21:01');
    $model = TradesmanTurns::ask($this->scene, 'Ano, ale napiš tam i, ať nechá klíče u souseda.', [
        Reply::withToolCall(WithdrawProposalTool::NAME, ['proposal_id' => (string) $card['id']], id: 'call_withdraw'),
        wcfWrite($this->scene, 'call_more', ['text' => WCF_MORE]), $verdict(),
        Reply::withText('Hotovo.'),
    ]);
    Turns::drainEvents();

    expect(ReplyTurns::firstMessage(wcfChecks($model)[0]))->toContain('klíče nechte u souseda')
        ->and(Proposals::load($this->scene->company, (string) $card['id'])->status)->toBe(ProposalStatus::Withdrawn)
        ->and(wcfBodies($this->scene))->toBe($bodies)
        ->and(array_map(wcfCardBody(...), wcfWaiting($this->scene)))->toBe(array_fill(0, $waiting, WCF_MORE));
})->with([
    'nové znění projde: odejde' => [fn () => wcfVerdict([]), [WCF_MORE], 0],
    'kontrola v něm zase něco najde: čeká nové znění' => [fn () => wcfVerdict(), [], 1],
]);

/** Volání `withdraw_proposal` na zprávu, která právě čeká na jeho ano. */
function wcfWithdraw(Appointments $scene): Closure
{
    return fn (): Reply => Reply::withToolCall(WithdrawProposalTool::NAME, ['proposal_id' => (string) wcfWaiting($scene)[0]['id']], id: 'call_withdraw');
}

it('po kartě vzaté zpátky v témž tahu jde nové znění témuž příjemci vždy ke schválení, i když kontrola nic nenajde', function (array $first, Closure $verdict, string $again) {
    Outbound::at('2026-11-09 11:00');
    $model = TradesmanTurns::ask($this->scene, WCF_SAID, [
        wcfWrite($this->scene, input: $first), $verdict(),
        wcfWithdraw($this->scene),
        wcfWrite($this->scene, 'call_again', ['text' => $again]), wcfVerdict([]),
        Reply::withText('Mám ji poslat?'),
    ]);
    Turns::drainEvents();

    expect(wcfChecks($model))->toHaveCount(2)
        ->and(ReplyTurns::results($model)[2][1])->toBeFalse()
        ->and(ReplyTurns::results($model)[2][0])->toStartWith(CustomerCard::PENDING)
        ->and(wcfBodies($this->scene))->toBe([])
        ->and(array_map(wcfCardBody(...), wcfWaiting($this->scene)))->toBe([$again]);
})->with([
    'nález, pak totéž znění kontrolou projde' => [[], fn () => wcfVerdict(), WCF_TEXT],
    'show_first, pak druhé volání bez něj' => [[TradesmanWriting::SHOW_FIRST => true], fn () => wcfVerdict([]), WCF_MORE],
]);

it('karta vzatá zpátky jinému příjemci nové zprávě nebrání: odejde hned', function () {
    WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    Outbound::at('2026-11-09 11:00');
    $other = 'Paní Nováková, pošlete nám prosím fotky koupelny.';
    TradesmanTurns::ask($this->scene, WCF_SAID.' A Novákové napiš o fotky koupelny.', [
        wcfWrite($this->scene), wcfVerdict(),
        wcfWithdraw($this->scene),
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => $other], 'call_other'), wcfVerdict([]),
        Reply::withText('Novákové jsem napsala.'),
    ]);
    Turns::drainEvents();

    expect(wcfBodies($this->scene))->toBe([$other])
        ->and(wcfWaiting($this->scene))->toBe([]);
});

it('kartu z tohoto tahu mezitím odmítl: druhá zpráva témuž příjemci v tahu dál neprojde', function () {
    Outbound::at('2026-11-09 11:00');
    $model = TradesmanTurns::ask($this->scene, WCF_SAID, [
        wcfWrite($this->scene), wcfVerdict(),
        function (): Reply {
            expect(Proposals::answer($this->scene->company, $this->scene->workerId, (string) wcfWaiting($this->scene)[0]['id'], ['decision' => 'decline'])->ok())->toBeTrue();

            return wcfWrite($this->scene, 'call_again', ['text' => WCF_MORE])();
        },
        Reply::withText('Dobře.'),
    ]);
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[1])->toBe([TradesmanWriting::ALREADY_PENDING, true])
        ->and(wcfChecks($model))->toHaveCount(1)
        ->and(wcfBodies($this->scene))->toBe([])
        ->and(wcfWaiting($this->scene))->toBe([]);
});

it('vlastní zpráva není podklad kontroly odpovědi řemeslníkovi: kontrola má její znění, příjemce a stav zvlášť jako fakt, výsledek čtecího nástroje zůstává', function () {
    $text = 'Pane Dvořáku, bude to 5 000 Kč.';
    $other = 'Paní Nováková, pošlete nám prosím fotky koupelny.';
    WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    Outbound::at('2026-11-09 11:00');
    TradesmanTurns::ask($this->scene, WCF_SAID, [
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Dvořák', 'kinds' => ['people']], id: 'call_search'),
        wcfWrite($this->scene, input: ['text' => $text]), wcfVerdict(['5 000 Kč']),
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => $other], 'call_other'), wcfVerdict([]),
        Reply::withText('Nejsem si jistá cenou 5 000 Kč, mám to poslat?'),
    ]);
    $turn = CompanyContext::run($this->scene->company->id, fn () => TurnRecord::query()->sole()->turn());
    $evidence = app(TradesmanAnswerChannel::class)->evidence(app(TurnRestore::class)->turn($turn), new Draft('x', 'x'));

    expect(app(TurnRestore::class)->succeededCalls($turn, WriteCustomerTool::NAME))->toHaveCount(2)
        ->and(array_column($evidence['results'], 'tool'))->toBe([SearchRecordsTool::NAME])
        ->and($evidence[OwnMessages::KEY])->toBe([['text' => $text, 'to' => 'Karel Dvořák', 'state' => ProposalStatus::Pending->value], ['text' => $other, 'to' => 'Jana Nováková', 'state' => OwnMessages::SENT]])
        ->and(json_encode($evidence['results'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->not->toContain('5 000 Kč')
        ->and(app(ConversationAnswerCheck::class)->instructions())->toContain('Znění v own_messages napsal parťák sám a nic nedokládá')
        ->toContain(...array_map(fn (ProposalStatus $status): string => " {$status->value} ", ProposalStatus::cases()));
});

it('„Ne.“: nic neodejde a nic nečeká', function (bool $tapped) {
    Outbound::at('2026-11-09 21:00');
    wcfFound($this->scene);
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

it('karta ukáže jen místa opsaná doslova ze zprávy, každé jednou a bez mezer okolo; důvody kontroly na ní nejsou', function (array $quotes, string $sentence) {
    Outbound::at('2026-11-09 21:00');
    wcfFound($this->scene, verdict: wcfVerdict($quotes));
    [$card] = wcfWaiting($this->scene);

    expect(WriteCustomerScene::cardText($card))->toBe($sentence)->not->toContain('tradesman_said');
})->with([
    'dvě místa, jedno dvakrát' => [['v 7:00', 'v pondělí 16. 11.', 'v 7:00'], 'Komu: Karel Dvořák, +420 777 555 111. Napsala bych takhle, jen si nejsem jistá tímhle: „v 7:00“, „v pondělí 16. 11.“. Můžu to i tak poslat?'],
    'citace s mezerami okolo' => [[' v 7:00 '], 'Komu: Karel Dvořák, +420 777 555 111. Napsala bych takhle, jen si nejsem jistá tímhle: „v 7:00“. Můžu to i tak poslat?'],
    'citace, která ve zprávě není' => [['v sedm ráno'], 'Komu: Karel Dvořák, +420 777 555 111. Napsala bych takhle, jen si v tom nejsem vším jistá. Můžu to i tak poslat?'],
    'nález bez citace' => [[''], 'Komu: Karel Dvořák, +420 777 555 111. Napsala bych takhle, jen si v tom nejsem vším jistá. Můžu to i tak poslat?'],
    'citace z mezery' => [[' '], 'Komu: Karel Dvořák, +420 777 555 111. Napsala bych takhle, jen si v tom nejsem vším jistá. Můžu to i tak poslat?'],
    'citace ze samotné tečky' => [['.'], 'Komu: Karel Dvořák, +420 777 555 111. Napsala bych takhle, jen si v tom nejsem vším jistá. Můžu to i tak poslat?'],
]);

it('parťák muž: věta karty je v mužském rodě', function (array $quotes, string $sentence) {
    app()->instance(AssistantPersonas::class, new class implements AssistantPersonas
    {
        public function of(string $companyId): AssistantPersona
        {
            return new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Informal);
        }
    });
    Outbound::at('2026-11-09 11:00');
    wcfFound($this->scene, verdict: wcfVerdict($quotes));

    expect(WriteCustomerScene::cardText(wcfWaiting($this->scene)[0]))->toBe($sentence);
})->with([
    'označené místo' => [['v 7:00'], 'Komu: Karel Dvořák, +420 777 555 111. Napsal bych takhle, jen si nejsem jistý tímhle: „v 7:00“. Můžu to i tak poslat?'],
    'bez citace' => [[''], 'Komu: Karel Dvořák, +420 777 555 111. Napsal bych takhle, jen si v tom nejsem vším jistý. Můžu to i tak poslat?'],
]);

it('údaj, který patří jinému zákazníkovi: karta neříká, že ho nejde ověřit, a Bára dostane důvod, ať ho řekne svými slovy', function () {
    // Review k3 S2: „nemám podle čeho ověřit“ u částky, kterou řemeslník zná, by ho svedlo kartu schválit.
    WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    Outbound::at('2026-11-09 11:00');
    $reason = 'cenu řekl řemeslník o panu Dvořákovi, ne o příjemci';

    $model = TradesmanTurns::ask($this->scene, 'Dvořákovi řekni, že to bude 5 000 Kč. Novákové napiš, že přijdu zítra.', [
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => 'Paní Nováková, bude to 5 000 Kč.']),
        wcfVerdict(['5 000 Kč'], reason: $reason),
        Reply::withText('Cenu jsi říkal pro pana Dvořáka, mám ji opravdu poslat paní Novákové?'),
    ]);
    Turns::drainEvents();
    [$card] = wcfWaiting($this->scene);

    expect(WriteCustomerScene::cardText($card))->toBe('Komu: Jana Nováková, +420 777 555 444. Napsala bych takhle, jen si nejsem jistá tímhle: „5 000 Kč“. Můžu to i tak poslat?')
        ->and(ReplyTurns::results($model)[0][0])->toContain("„5 000 Kč“: {$reason}")
        ->toContain('zní přesně takhle: „Paní Nováková, bude to 5 000 Kč.“ Řemeslník to znění vidí u sebe celé, tak mu ho neopakuj a jiné mu nenavrhuj.')
        ->toContain('jednou větou a svými slovy, který údaj nevíš jistě a proč (hlavně když se týká jiného zákazníka)')
        ->not->toContain('nemáš podle čeho ověřit')
        ->and(wcfBodies($this->scene))->toBe([]);
});

it('po zprávě, která čeká kvůli nálezu, jde zpráva jinému zákazníkovi v témže tahu normálně kontrolou a odejde', function () {
    WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    Outbound::at('2026-11-09 11:00');
    $other = 'Paní Nováková, pošlete nám prosím fotky koupelny.';

    $model = TradesmanTurns::ask($this->scene, WCF_SAID.' A Novákové napiš o fotky koupelny.', [
        wcfWrite($this->scene), wcfVerdict(),
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => $other], 'call_other'), wcfVerdict([]),
        Reply::withText('Hotovo.'),
    ]);
    Turns::drainEvents();

    expect(wcfChecks($model))->toHaveCount(2)
        ->and(wcfBodies($this->scene))->toBe([$other])
        ->and(array_map(wcfCardBody(...), wcfWaiting($this->scene)))->toBe([WCF_TEXT]);
});

it('formální chyba má dál druhý pokus: po prázdném textu jde opravená zpráva kontrolou a odejde', function () {
    Outbound::at('2026-11-09 11:00');

    $model = TradesmanTurns::ask($this->scene, WCF_SAID, [
        wcfWrite($this->scene, 'call_empty', ['text' => '']),
        wcfWrite($this->scene), wcfVerdict([]),
        Reply::withText('Napsala jsem mu to.'),
    ]);
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(WriteCustomerTool::EMPTY)->not->toContain(InstructedMessageChannel::NO_ATTEMPTS)
        ->and(ReplyTurns::results($model)[1][1])->toBeFalse()
        ->and(wcfChecks($model))->toHaveCount(1)
        ->and(wcfBodies($this->scene))->toBe([WCF_TEXT])
        ->and(wcfWaiting($this->scene))->toBe([]);
});

it('obnovený tah po založení karty s nálezem: karta zůstane jedna a kontrola se nevolá', function () {
    Outbound::at('2026-11-09 11:00');
    TradesmanTurns::ask($this->scene, WCF_SAID, [wcfWrite($this->scene), wcfVerdict(), Reply::withText('Mám ji poslat?')]);
    $turn = CompanyContext::run($this->scene->company->id, fn () => TurnRecord::query()->sole()->turn());
    [$key] = app(TurnJournal::class)->steps($turn)->callKeys(WriteCustomerTool::NAME);
    $model = FakeModel::swap([wcfVerdict()]);

    $replayed = app(WriteCustomerTool::class)->run(
        new ToolCall('call_write', WriteCustomerTool::NAME, json_encode(['name' => 'Karel Dvořák', 'text' => WCF_TEXT, 'topic' => 'messages'], JSON_THROW_ON_ERROR)),
        new ToolRun($turn, $key, Actor::assistantFor($this->scene->company->id, $this->scene->workerId)),
    );

    expect($replayed)->text->toBe(CustomerCard::PENDING)->isError->toBeFalse()->proposalId->toBe((string) wcfWaiting($this->scene)[0]['id'])
        ->and($model->prompts())->toBe([])
        ->and(wcfWaiting($this->scene))->toHaveCount(1)
        ->and(wcfBodies($this->scene))->toBe([]);
});

it('příjemce, který píše za zákazníky firmy: kontrola dostane jména všech v ustáleném pořadí jako fakt, zákazníka jiné firmy ne; u zákazníka pole chybí', function () {
    $eva = People::create($this->scene->company, 'Eva Dvořáková', '+420777555222', roles: []);
    expect(Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, $eva))->ok())->toBeTrue();
    BlindFake::knows($eva, 'person_id kontaktní osoby, skutečný model ho má z contacts zakázky');
    Outbound::at('2026-11-09 11:00');
    $room = CompanyContext::run($this->scene->company->id, fn () => RoomCustomer::roomIdOfPerson($this->scene->customerId));
    WriteCustomerScene::greeted($this->scene, $room);
    expect((string) Rooms::sms($this->scene->company, '+420777555222', 'Tady Eva, řeším to za manžela.', roomPersonId: $this->scene->customerId)->roomId)->toBe($room);
    WriteCustomerScene::drain();
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, ReplyTurns::checkPasses());
    $toEva = fn (string $said): FakeModel => TradesmanTurns::ask($this->scene, $said, [
        WriteCustomerScene::write($this->scene, ['person_id' => $eva, 'text' => 'Paní Dvořáková, klíče nechám u souseda.'], 'call_a'),
        WriteCustomerScene::write($this->scene, ['person_id' => $eva, 'text' => 'Paní Dvořáková, klíče nechám u souseda.'], 'call_b'),
        Reply::withText('Hotovo.'),
    ]);
    // Zpráva jí je v místnosti zákazníka: komu šla, říká vstup, na který odpovídá, ne místnost.
    $toEva('Napiš jeho ženě, že klíče nechám u souseda.');
    $hersTurn = CompanyContext::run($this->scene->company->id, fn () => TurnRecord::query()->where('subject_id', $this->scene->workerId)->sole()->turn());
    // Kontaktní osoba dvou zákazníků téže firmy; v jiné firmě je člověk s týmž číslem kontaktem jejího zákazníka.
    $second = $this->scene->otherCustomer();
    expect(Jobs::run($this->scene->company, new AddJobContact($second->jobId, $eva))->ok())->toBeTrue();
    $foreign = Appointments::scene(Companies::create('Novák instalace'), '602333444');
    expect(Jobs::run($foreign->company, new AddJobContact($foreign->jobId, People::create($foreign->company, 'Eva Dvořáková', '+420777555222', roles: [])))->ok())->toBeTrue();
    $customers = CompanyContext::run($this->scene->company->id, fn () => Person::query()->with('identifiers')->findMany([$this->scene->customerId, $second->customerId])->map(fn (Person $person) => $person->shownName())->all());
    sort($customers);
    $recipient = fn (FakeModel $model): array => array_column(ReplyTurns::checkInput(wcfChecks($model)[0])['facts'], 'content', 'kind')[ClaimCheck::RECIPIENT];

    $model = $toEva('Napiš jeho ženě ještě jednou, že klíče nechám u souseda.');
    $check = wcfChecks($model)[0];
    $schema = json_decode($check->outputSchema->schema, true, flags: JSON_THROW_ON_ERROR);
    $hers = $recipient($model);
    $his = $recipient(TradesmanTurns::ask($this->scene, 'Napiš Dvořákovi, ať pošle fotky.', [wcfWrite($this->scene, input: ['text' => 'Pane Dvořáku, pošlete nám prosím fotky.']), Reply::withText('Hotovo.')]));

    expect($hers['name'])->toBe('Eva Dvořáková')
        ->and(array_column(app(OwnMessages::class)->of(app(TurnRestore::class)->turn($hersTurn)), 'to'))->toBe(['Eva Dvořáková'])
        ->and($hers[TradesmanSaid::WRITES_FOR])->toBe($customers)->toHaveCount(2)
        ->and($his['name'])->toBe('Karel Dvořák')
        ->and($his)->not->toHaveKey(TradesmanSaid::WRITES_FOR)
        ->and(ReplyTurns::checkInstructions($check))
        ->toContain('Za které zákazníky recipient firmě píše, říká content.writes_for u recipient, když ho má: člověk označený vztahem k některému z nich je recipient.')
        ->not->toContain('tak to neověřuj')
        ->and($schema['properties'][InstructedMessageChannel::INSTRUCTED]['description'])->toContain('řiď se content.writes_for u recipient');
});
