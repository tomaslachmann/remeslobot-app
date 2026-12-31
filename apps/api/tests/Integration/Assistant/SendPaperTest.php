<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\Paper\PaperAttachment;
use App\Domain\Assistant\Tools\WriteCustomer\Resend\UndeliveredResend;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\CustomerPortal\Messages\DerivedLinkTokens;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\DiscardPaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Paper;
use App\Domain\Papers\Pdf\RenderPaperPdf;
use App\Domain\Papers\Sending\AttachedPaper;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Execution\FailedSteps;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Channels\Email\EmailTransport;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Poslání dokumentu zákazníkovi (#2288) přes `write_customer` s `paper_id`: zpráva je Bářina a dokument jde jako odkaz do
 * portálu. Zakladatel 23. 12. 2026: „Napřed karta, dohodou lze povolit (Doporučeno)“. Zprávy má firma povolené („sama“),
 * ať je vidět, že o dokumentu rozhoduje vlastní dohoda.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Pošli to Novákové“, bez dohody o dokumentech / „zeptej se“ | karta „Poslat dokument „…“?“ s textem a odkazem, nic neodešlo; po schválení odejde a zákazník dokument otevře v portálu |
 * | dohoda „sama“ | odejde bez čekání, tah dostane výsledek |
 * | schválení karty s „příště se neptat“ | další dokument odejde sám |
 * | dohoda „sama“ zpátky na „zeptej se“ | zase karta |
 * | dohoda „sama“, ale zprávy „zeptej se“ / PDF ještě není hotové | karta čeká na řemeslníka |
 * | dohoda „sama“, ale kontrola ve zprávě něco našla / je to vlastní iniciativa Báry mimo okno zpráv | karta čeká na řemeslníka; u nálezu řekne, který dokument i čím si není jistá |
 * | dokument se po vzniku karty upraví / zahodí / zakázka dostane jiného zákazníka / PDF ještě není | po schválení nic neodejde, karta skončí „neprovedeno“ s důvodem |
 * | po schválení zprávu odmítne hranice odchozích zpráv | nic neodejde, nezůstane ani odkaz do portálu a zákazníka zakázky jde dál změnit |
 * | „nikdy nezahajuj“ na zakázce dokumentu nebo na člověku, před kartou / po ní (#137) | karta nevznikne / po schválení nic neodejde |
 * | totéž s dohodou o dokumentech „sama“ | nic neodejde ani podle dohody |
 * | „nikdy nezahajuj“ na člověku a povolení na zakázce dokumentu (#137) | po schválení odejde a nese zakázku |
 * | znovu poslat nedoručenou zprávu (`resend`) a k ní dokument | odmítnuto s důvodem, dokument se tiše neztratí |
 * | dokument jiného zákazníka, neexistující, s PDF, které se nepovedlo | odmítnuto s důvodem, karta nevznikne |
 * | zakázka po napsání dokumentu přešla na jiného zákazníka a dokument má jít tomu novému | odmítnuto s důvodem, i na kartě; dokument je psaný pro původního |
 * | podepsaný dokument vymazaného zákazníka (#297) | jako neexistující, karta nevznikne |
 * | dokument psaný pro člověka, který se sloučil do příjemce | jde poslat |
 * | obnovený tah po odeslání dohodou | nic se nepošle podruhé, model se nevolá |
 */

uses(CleanDatabase::class);

const SEND_PAPER_TEXT = 'Dobrý den, paní Nováková, posílám záruční list ke koupelně.';

beforeEach(function () {
    FileFixtures::bindRetention();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    WriteCustomerScene::bindOutbound();
    // Testovací poskytovatel e-mailu doručí i zákaznici bez adresy; dokument se podle ní rozhoduje, kudy půjde.
    app()->bind(EmailTransport::class, fn (Application $app) => $app->build(EmailTransport::class));
    Queue::fake();
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->novakova = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    $this->job = Jobs::create($this->company, $this->novakova['person'], 'Koupelna Nováková');
    // Dokument zakázky `$job`; s `$rendered` i jeho PDF.
    $this->paper = function (?string $job = null, bool $rendered = true): string {
        $blocks = [['type' => 'paragraph', 'slots' => ['text' => 'Záruka 24 měsíců.']]];
        $id = CompanyActions::string(CompanyActions::run($this->company, new CreatePaper($job ?? $this->job, null, 'Záruční list', $blocks, []), actor: $this->scene->tradesman())->data['paper_id'] ?? null, 'Dokument nevznikl.');
        $rendered ? sendPaperRender($this->company->id, $id) : null;
        BlindFake::knows($id, 'dokument z přípravy testu; vyhledání, ze kterého by ho Bára měla, test vynechává');

        return $id;
    };
});

afterEach(fn () => Outbound::resetClock());

function sendPaperRender(string $company, string $paper, int $number = 1): void
{
    app()->call([new RenderPaperPdf($company, $paper, $number), 'handle']);
}

/** Dohoda firmy o oblasti `$area`; `$supersedes` = ID verze, kterou nahradí. Vrátí ID verze. */
function sendPaperAgrees(object $test, string $area, string $level, ?string $supersedes = null): string
{
    Outbound::at(now('Europe/Prague')->addMinute()->format('Y-m-d H:i'));

    return Rules::id(Rules::agree($test->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => $level, 'area' => $area], supersedes: $supersedes));
}

/**
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function sendPaperInput(string $paper, string $name = 'Jana Nováková', array $more = []): array
{
    return [...$more, 'name' => $name, 'text' => SEND_PAPER_TEXT, 'topic' => 'messages', PaperAttachment::FIELD => $paper];
}

/**
 * Řemeslník řekne „pošli to“ a Bára zavolá nástroj; vrátí výsledek nástroje bez věty o čekajícím kroku.
 *
 * @param  array<string, mixed>  $more  další pole volání
 * @param  Reply|null  $check  verdikt kontroly zprávy; `null` = zpráva projde a je na jeho pokyn
 */
function sendPaperTurn(object $test, string $paper, string $name = 'Jana Nováková', array $more = [], ?Reply $check = null): string
{
    $model = TradesmanTurns::ask($test->scene, "Pošli ten záruční list: {$name}.", [
        fn (): Reply => Reply::withToolCall(WriteCustomerTool::NAME, sendPaperInput($paper, $name, $more), id: 'call_paper'),
        $check ?? TradesmanTurns::checkPassesOr(Reply::withText('Hotovo.')), Reply::withText('Hotovo.'),
    ]);
    WriteCustomerScene::drain();

    return ReplyTurns::results($model)[0][0];
}

/** @return list<Proposal> */
function sendPaperCards(object $test): array
{
    return array_values(array_filter(Outbound::proposals($test->company), fn (Proposal $card) => $card->type === 'approval'));
}

function sendPaperApprove(object $test, Proposal $card): Proposal
{
    Proposals::answer($test->company, $test->scene->workerId, $card->id, ['decision' => 'approve']);
    WriteCustomerScene::drain();

    return Proposals::load($test->company, $card->id);
}

/** Proč karta `$card` nic neposlala, jak to dostane Bára a řemeslník. */
function sendPaperReason(object $test, string $card): ?string
{
    return CompanyContext::run($test->company->id, fn () => app(FailedSteps::class)->reasons([$card])[$card]['failure_reason'] ?? null);
}

it('bez dohody o dokumentech: karta s dokumentem, po schválení zpráva s odkazem a dokument v portálu', function (bool $asks) {
    Rules::messagesDefault($this->company);
    $asks ? sendPaperAgrees($this, 'papers', 'ask') : null;
    $paper = ($this->paper)();

    $result = sendPaperTurn($this, $paper);
    [$card] = sendPaperCards($this);
    $reply = $card->payload['command']['input']['reply'];

    expect($result)->toStartWith(CustomerCard::PENDING)
        ->and($card->status)->toBe(ProposalStatus::Pending)
        ->and($card->payload['text'])->toBe('Poslat dokument „Záruční list“? Komu: Jana Nováková, +420 777 555 444. Napsala bych k němu takhle.')
        ->and($reply['text'])->toBe(SEND_PAPER_TEXT."\n\n".PortalMessageLink::PLACEHOLDER)
        ->and($reply['claims'][0]['paper_id'])->toBe($paper)
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);

    expect(sendPaperApprove($this, $card)->outcome)->toBe(SettlementOutcome::Approved);
    Outbound::dispatch(now('Europe/Prague')->addMinutes(5)->format('Y-m-d H:i'));

    [$sent] = WriteCustomerScene::sent($this->scene);
    expect($sent->link_kind)->toBe(PortalMessageLink::NAME);
    $token = DerivedLinkTokens::current((string) $sent->link_ref);
    $this->get("/p/{$token}")->assertOk()->assertSeeInOrder(['Dokumenty', 'Záruční list', 'Stáhnout PDF']);
    $this->get("/p/{$token}?pdf={$reply['claims'][0]['version_id']}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
})->with(['firma bez dohody' => [false], 'dohoda „zeptej se“' => [true]]);

it('řemeslník zahajování zpráv vypnul: dohoda dokument nepošle, karta čeká a po jeho souhlasu zpráva odejde (#2549)', function () {
    Rules::messagesDefault($this->company);
    sendPaperAgrees($this, 'papers', 'act');
    expect(Outbound::window($this->company, [])->ok())->toBeTrue();

    $result = sendPaperTurn($this, ($this->paper)());
    [$card] = sendPaperCards($this);

    expect($result)->toStartWith(CustomerCard::PENDING)
        ->and($card->status)->toBe(ProposalStatus::Pending)
        ->and(WriteCustomerScene::sent($this->scene))->toBe([])
        ->and(sendPaperApprove($this, $card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(WriteCustomerScene::sent($this->scene))->toHaveCount(1);
});

it('s dohodou „sama“ dokument odejde bez čekání na řemeslníka, po návratu k „zeptej se“ zase čeká karta', function () {
    Rules::messagesDefault($this->company);
    $agreement = sendPaperAgrees($this, 'papers', 'act');
    $paper = ($this->paper)();

    expect(sendPaperTurn($this, $paper))->toStartWith(CardByAgreement::REPORTED)
        ->and(sendPaperCards($this)[0]->answer)->toMatchArray(['decision' => 'approve', 'by_agreement' => true])
        ->and(WriteCustomerScene::sent($this->scene))->toHaveCount(1);

    $turn = CompanyContext::run($this->company->id, fn () => TurnRecord::query()->sole()->turn());
    [$key] = app(TurnJournal::class)->steps($turn)->callKeys(WriteCustomerTool::NAME);
    $model = FakeModel::swap([]);
    $replayed = app(WriteCustomerTool::class)->run(new ToolCall('call_paper', WriteCustomerTool::NAME, json_encode(sendPaperInput($paper), JSON_THROW_ON_ERROR)), new ToolRun($turn, $key, Actor::assistantFor($this->company->id, $this->scene->workerId)));
    expect($replayed)->toBeInstanceOf(ToolOutcome::class)->isError->toBeFalse()->proposalId->toBe(sendPaperCards($this)[0]->id)
        ->text->toStartWith('Kartu jsi podle vaší dohody schválila sama')
        ->and($model->prompts())->toBe([])
        ->and(WriteCustomerScene::sent($this->scene))->toHaveCount(1);

    sendPaperAgrees($this, 'papers', 'ask', $agreement);
    expect(sendPaperTurn($this, $paper))->toStartWith(CustomerCard::PENDING)
        ->and(WriteCustomerScene::sent($this->scene))->toHaveCount(1);
});

it('karta s dokumentem nabízí „příště se neptat“: řemeslník ji schválí i s povolením a další dokument odejde sám', function () {
    Rules::messagesDefault($this->company);
    sendPaperAgrees($this, 'papers', 'ask');
    $paper = ($this->paper)();
    sendPaperTurn($this, $paper);
    $this->travel(1)->minutes();

    $allowed = Proposals::answer($this->company, $this->scene->workerId, sendPaperCards($this)[0]->id, ['decision' => 'approve', 'allow' => ['area' => 'papers', 'for' => 'everyone']]);
    WriteCustomerScene::drain();
    $this->travel(1)->minutes();

    expect($allowed->ok())->toBeTrue((string) $allowed->reason)
        ->and(sendPaperTurn($this, $paper))->toStartWith(CardByAgreement::REPORTED)
        ->and(WriteCustomerScene::sent($this->scene))->toHaveCount(2);
});

it('dohoda o dokumentech kartu nevyřídí, když se Bára má ptát na zprávy nebo PDF ještě není hotové', function (bool $asksMessages) {
    $messages = Rules::messagesDefault($this->company);
    $asksMessages ? sendPaperAgrees($this, 'messages', 'ask', $messages) : null;
    sendPaperAgrees($this, 'papers', 'act');

    expect(sendPaperTurn($this, ($this->paper)(rendered: $asksMessages)))->toStartWith(CustomerCard::PENDING)
        ->and(sendPaperCards($this)[0]->status)->toBe(ProposalStatus::Pending)
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);
})->with(['zprávy „zeptej se“' => [true], 'PDF se připravuje' => [false]]);

it('zprávu, která by sama neodešla, dohoda o dokumentech nepustí: karta čeká na řemeslníka', function (string $at, array $verdict, string $sentence) {
    Rules::messagesDefault($this->company);
    sendPaperAgrees($this, 'papers', 'act');
    $paper = ($this->paper)();
    Outbound::at($at);

    $result = sendPaperTurn($this, $paper, check: Reply::withText(json_encode($verdict, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));

    expect($result)->toStartWith(CustomerCard::PENDING)
        ->and(sendPaperCards($this))->toHaveCount(1)
        ->and(sendPaperCards($this)[0]->status)->toBe(ProposalStatus::Pending)
        ->and(sendPaperCards($this)[0]->payload['text'])->toBe($sentence)
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);
})->with([
    'nález kontroly' => ['2026-11-09 11:00', ['checked' => [ReplyTurns::finding('ke koupelně')], InstructedMessageChannel::INSTRUCTED => true],
        'Poslat dokument „Záruční list“? Komu: Jana Nováková, +420 777 555 444. Napsala bych takhle, jen si nejsem jistá tímhle: „ke koupelně“. Můžu to i tak poslat?'],
    'vlastní iniciativa ve 21:00' => ['2026-11-09 21:00', ['checked' => [], InstructedMessageChannel::INSTRUCTED => false],
        'Poslat dokument „Záruční list“? Komu: Jana Nováková, +420 777 555 444. Napsala bych k němu takhle.'],
]);

it('dohoda „nikdy nezahajuj“ na zakázce dokumentu rozhodne i na výslovný pokyn, před kartou i po ní (#137)', function (string $when, array $agreements, bool $goes) {
    Rules::messagesDefault($this->company);
    $paper = ($this->paper)();
    $agree = function () use ($agreements): void {
        foreach ($agreements as $scope => $forbids) {
            Rules::id(Rules::agree($this->company, 'never_initiate', $scope, $scope === 'job' ? $this->job : $this->novakova['person'], Rules::COMPOSED, ['forbids' => $forbids]));
        }
    };

    $when === 'před kartou' ? $agree() : null;
    sendPaperTurn($this, $paper);
    $when === 'před kartou' ? null : $agree();
    $cards = sendPaperCards($this);
    expect($cards)->toHaveCount($goes || $when !== 'před kartou' ? 1 : 0);
    if ($cards !== []) {
        sendPaperApprove($this, $cards[0]);
    }

    expect(array_column(WriteCustomerScene::sent($this->scene), 'job_id'))->toBe($goes ? [$this->job] : []);
})->with(['před kartou', 'po kartě'])->with([
    'zákaz na zakázce' => [['job' => true], false],
    'zákaz na člověku' => [['person' => true], false],
    'zákaz na člověku, povolení na zakázce' => [['person' => true, 'job' => false], true],
]);

it('„nikdy nezahajuj“ drží dokument i s dohodou „sama“ o dokumentech, a kartu založenou před zákazem dohoda sama nepošle', function (string $scope, bool $waiting) {
    Rules::messagesDefault($this->company);
    $paper = ($this->paper)();
    $waiting ? sendPaperTurn($this, $paper) : null;
    sendPaperAgrees($this, 'papers', 'act');
    Rules::id(Rules::agree($this->company, 'never_initiate', $scope, $scope === 'job' ? $this->job : $this->novakova['person'], Rules::COMPOSED, ['forbids' => true]));

    sendPaperTurn($this, $paper);

    expect(array_filter(sendPaperCards($this), fn (Proposal $card) => ($card->answer['by_agreement'] ?? false) === true && $card->outcome === SettlementOutcome::Approved))->toBe([])
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);
})->with(['zakázka dokumentu' => ['job'], 'člověk' => ['person']])->with(['bez karty' => [false], 'karta už čeká' => [true]]);

it('co se po vzniku karty změnilo, zákazníkovi neodejde: karta skončí neprovedená', function (string $change, string $reason) {
    Rules::messagesDefault($this->company);
    $paper = ($this->paper)(rendered: $change !== 'not_rendered');
    sendPaperTurn($this, $paper);
    $run = fn ($action) => expect(CompanyActions::run($this->company, $action, actor: $this->scene->tradesman())->ok())->toBeTrue();
    match ($change) {
        'edited' => $run(new EditPaper($paper, 1, title: 'Záruční list na 36 měsíců')),
        'discarded' => $run(new DiscardPaper($paper, 1)),
        'customer' => $run(new ChangeJobCustomer($this->job, People::create($this->company, 'Petr Dvořák', '+420602555999'), CompanyContext::run($this->company->id, fn () => Paper::query()->findOrFail($paper)->job->version))),
        'not_rendered' => null,
    };

    $card = sendPaperCards($this)[0];
    expect(sendPaperApprove($this, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(sendPaperReason($this, $card->id))->toBe($reason)
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);
})->with([
    'upravený' => ['edited', 'Dokument se mezitím změnil, tak zákazníkovi nic neodešlo.'],
    'zahozený' => ['discarded', 'Dokument už tu není, tak zákazníkovi nic neodešlo.'],
    'jiný zákazník zakázky' => ['customer', 'Dokument teď patří jinému zákazníkovi, tak nic neodešlo.'],
    'PDF není hotové' => ['not_rendered', 'PDF dokumentu ještě není hotové, tak zákazníkovi nic neodešlo.'],
]);

it('odmítnutá zpráva nenechá platný odkaz do portálu ani nezablokuje změnu zákazníka zakázky', function () {
    $paper = ($this->paper)();
    $version = CompanyContext::run($this->company->id, fn () => Paper::query()->findOrFail($paper)->latestVersion()->id);
    // Zákaznice e-mail nemá, takže hranice zprávu po schválení odmítne (`unreachable_channel`).
    $command = CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => 'Posílám dokument. '.PortalMessageLink::PLACEHOLDER, ...(new AttachedPaper($paper, $version))->reply()], null, OwnTextReply::NAME, 'email');
    $card = Proposals::approval($this->company, $this->novakova['room'], ['type' => $command->name, 'input' => $command->input]);

    expect(sendPaperApprove($this, Proposals::load($this->company, $card))->outcome)->toBe(SettlementOutcome::Failed)
        ->and(WriteCustomerScene::sent($this->scene))->toBe([])
        ->and(CompanyContext::run($this->company->id, fn () => PortalLink::query()->where('job_id', $this->job)->count()))->toBe(0);

    $other = People::create($this->company, 'Petr Dvořák', '+420602555999');
    $moved = CompanyActions::run($this->company, new ChangeJobCustomer($this->job, $other, Jobs::load($this->company, $this->job)->version), actor: $this->scene->tradesman());
    expect($moved->ok())->toBeTrue((string) $moved->reason);
});

it('nedoručenou zprávu nejde znovu poslat s dokumentem: Bára dostane důvod', function () {
    Rules::messagesDefault($this->company);
    $undelivered = '0193a0b4-0000-7000-8000-000000000001';
    BlindFake::knows($undelivered, 'zpráva, která nedošla');

    expect(sendPaperTurn($this, ($this->paper)(), more: ['resend' => $undelivered, 'channel' => 'sms']))->toStartWith(UndeliveredResend::WITH_PAPER)
        ->and(sendPaperCards($this))->toBe([])
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);
});

it('dokument, který poslat nejde, kartu nezaloží a Bára dostane důvod', function (string $case, string $reason) {
    Rules::messagesDefault($this->company);
    $paper = match ($case) {
        'other' => ($this->paper)($this->scene->jobId),
        'missing' => '0193a0b4-0000-7000-8000-000000000000',
        'failed' => ($this->paper)(rendered: false),
    };
    if ($case === 'failed') {
        (new RenderPaperPdf($this->company->id, $paper, 1))->failed(new RenderFailed('Render PDF selhal (fake).'));
    }
    BlindFake::knows($paper, 'dokument, který poslat nejde');

    expect(sendPaperTurn($this, $paper))->toStartWith($reason)
        ->and(array_filter(sendPaperCards($this), fn (Proposal $card) => $card->status === ProposalStatus::Pending))->toBe([])
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);
})->with([
    'dokument jiného zákazníka' => ['other', PaperAttachment::OTHER_CUSTOMER],
    'dokument, který není' => ['missing', PaperAttachment::NO_PAPER],
    'PDF se nepovedlo' => ['failed', PaperAttachment::NO_PDF],
]);

it('po převodu zakázky nejde dokument psaný pro původního zákazníka poslat novému, ani z karty', function () {
    Rules::messagesDefault($this->company);
    sendPaperAgrees($this, 'papers', 'act');
    $paper = ($this->paper)();
    $dvorak = WriteCustomerScene::introduced($this->scene, 'Petr Dvořák', '+420602555999');
    [$version, $jobVersion] = CompanyContext::run($this->company->id, fn () => [Paper::query()->findOrFail($paper)->latestVersion()->id, Paper::query()->findOrFail($paper)->job->version]);
    expect(CompanyActions::run($this->company, new ChangeJobCustomer($this->job, $dvorak['person'], $jobVersion), actor: $this->scene->tradesman())->ok())->toBeTrue();

    expect(sendPaperTurn($this, $paper, 'Petr Dvořák'))->toStartWith(PaperAttachment::WRITTEN_FOR_OTHER)
        ->and(sendPaperCards($this))->toBe([]);

    // Hranice při schválení drží i kartu, která by vznikla jinak než nástrojem.
    $command = CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => 'Posílám dokument. '.PortalMessageLink::PLACEHOLDER, ...(new AttachedPaper($paper, $version))->reply()], null, OwnTextReply::NAME);
    $card = Proposals::approval($this->company, $dvorak['room'], ['type' => $command->name, 'input' => $command->input]);
    expect(sendPaperApprove($this, Proposals::load($this->company, $card))->outcome)->toBe(SettlementOutcome::Failed)
        ->and(sendPaperReason($this, $card))->toBe('Dokument je psaný pro jiného zákazníka, tak nic neodešlo.')
        ->and(CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('proposal_id', $card)->exists()))->toBeFalse();
});

it('dokument psaný pro člověka, který se sloučil do příjemce, poslat jde', function () {
    Rules::messagesDefault($this->company);
    $double = People::create($this->company, 'Jana N.', '+420602555888');
    $paper = ($this->paper)(Jobs::create($this->company, $double, 'Kuchyň'));
    People::merge($this->company, $double, $this->novakova['person']);

    expect(sendPaperTurn($this, $paper))->toStartWith(CustomerCard::PENDING)
        ->and(sendPaperCards($this))->toHaveCount(1);
});

it('dokument vymazaného zákazníka nejde přiložit: Bára ho dostane jako neexistující', function () {
    Rules::messagesDefault($this->company);
    $erased = People::create($this->company, 'Karel Malý', '+420602555777');
    $paper = ($this->paper)(Jobs::create($this->company, $erased, 'Terasa'), rendered: false);
    // Podepsaný dokument výmaz nechá (#297); zámek zapíše až podpis (#2289), tady přímý příkaz SQL.
    CompanyActions::run($this->company, new RunStatement('update papers set locked_at = now() where id = ?', [$paper]));
    $result = CompanyActions::run($this->company, new ErasePerson($erased), actor: $this->scene->tradesman());
    expect($result->ok())->toBeTrue((string) $result->reason)
        ->and(CompanyContext::run($this->company->id, fn () => Paper::query()->whereKey($paper)->exists()))->toBeTrue();

    expect(sendPaperTurn($this, $paper))->toStartWith(PaperAttachment::NO_PAPER)
        ->and(sendPaperCards($this))->toBe([])
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);
});
