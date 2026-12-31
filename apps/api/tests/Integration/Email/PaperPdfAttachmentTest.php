<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\WriteCustomer\Paper\PaperAttachment;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\Events\EventLog;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\DiscardPaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Paper;
use App\Domain\Papers\Pdf\RenderPaperPdf;
use App\Domain\Papers\Rechecks\StillCurrent\PaperStillCurrentRecheck;
use App\Domain\Papers\Sending\AttachedPaper;
use App\Domain\Papers\Sending\Outdated\OutdatedPaperNotices;
use App\Domain\Papers\Sending\PaperEmailAttachment;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Quotes\Messages\Outdated\OutdatedQuoteNotices;
use App\Domain\Rooms\Channels\Email\EmailTransport;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Rules;

/*
 * Dokument v příloze e-mailu zákazníkovi (#2288; zakladatel 25. 12. 2026: „proc bychom pridavali step navic pro zakaznika
 * normalne, kdyz to muze mit v mailu“). Celá cesta schválená karta → fronta → skutečné odeslání e-mailu s falešným
 * ovladačem, který přílohu zaznamená. Render PDF je fake (phpunit.xml).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Pošli jí ten záruční list“, zákaznice píše SMS, ale má i e-mail | e-mail s přílohou, i na kartě je e-mailová adresa |
 * | totéž, zákaznice má jen telefon / řemeslník chce SMS | SMS s odkazem |
 * | zpráva s dokumentem jde e-mailem | příloha „Záruční list.pdf“ s bajty uloženého PDF odeslané verze; odkaz v textu zůstává |
 * | večer schválený na ráno, v noci upravený / zahozený, e-mailem i SMS (#2450) | zpráva neodejde; Bára to řemeslníkovi jednou řekne u zakázky (bez zakázky v místnosti zákazníka) a nabídne novou verzi |
 * | totéž a řemeslník řekne „pošli mu ji“ | odejde nová verze, po schválení jako každý dokument |
 * | totéž u zprávy, kterou řemeslník sám řekl poslat | neodejde |
 * | zpráva s dokumentem stažená z jiného důvodu (stáří ve frontě) | o změně dokumentu Bára nic neříká |
 * | totéž, ale novou verzi už řemeslník poslal | odejde jen nová, Bára nic neříká |
 * | totéž u opakovaného pokusu, u kterého se neví, jestli došel první | neodejde, Bára řekne „znovu neodešla“ a na opakování se neptá |
 * | zpráva s dokumentem jde SMS | e-mail žádný, zpráva s odkazem |
 * | zpráva bez dokumentu e-mailem | bez přílohy |
 * | dokument zahozený, jiného zákazníka, jiné firmy, verze jiného dokumentu | modul přílohu nedá |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    WriteCustomerScene::bindOutbound();
    // Skutečné odeslání e-mailu místo testovacího poskytovatele: přílohu skládá stejně jako v provozu.
    app()->bind(EmailTransport::class, fn (Application $app) => $app->build(EmailTransport::class));
    Queue::fake();
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    ['person' => $this->customer, 'room' => $this->room] = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    People::run($this->company, new AddPersonIdentifier($this->customer, 'email', 'jana.novakova@example.cz'));
    $this->job = Jobs::create($this->company, $this->customer, 'Koupelna Nováková');
});

afterEach(fn () => Outbound::resetClock());

/** Dokument zakázky, bez ní přímo člověka `$person`, s hotovým PDF první verze. */
function paperPdfCreate(Company $company, ?string $job, ?string $person = null): AttachedPaper
{
    $id = CompanyActions::string(CompanyActions::run($company, new CreatePaper($job, $person, 'Záruční list', [['type' => 'paragraph', 'slots' => ['text' => 'Záruka 24 měsíců.']]], []), actor: Outbound::tradesman($company))->data['paper_id'] ?? null, 'Dokument nevznikl.');
    app()->call([new RenderPaperPdf($company->id, $id, 1), 'handle']);

    return new AttachedPaper($id, CompanyContext::run($company->id, fn () => Paper::query()->findOrFail($id)->latestVersion()->id));
}

/** Řemeslník dokument přejmenuje na „Záruční list na tři roky“: vznikne druhá verze s hotovým PDF. */
function paperPdfEdit(object $test, AttachedPaper $paper): AttachedPaper
{
    expect(CompanyActions::run($test->company, new EditPaper($paper->paperId, 1, title: 'Záruční list na tři roky'), actor: $test->scene->tradesman())->ok())->toBeTrue();
    app()->call([new RenderPaperPdf($test->company->id, $paper->paperId, 2), 'handle']);

    return new AttachedPaper($paper->paperId, CompanyContext::run($test->company->id, fn () => Paper::query()->findOrFail($paper->paperId)->latestVersion()->id));
}

function paperPdfDiscard(object $test, AttachedPaper $paper): void
{
    expect(CompanyActions::run($test->company, new DiscardPaper($paper->paperId, 1), actor: $test->scene->tradesman())->ok())->toBeTrue();
}

/** Co Bára řekla řemeslníkovi po stažení zprávy. @return list<array{string, string, mixed}> [nad čím, ID, text] */
function paperPdfNotices(object $test): array
{
    WriteCustomerScene::drain();
    $notices = array_filter(Outbound::proposals($test->company), fn (Proposal $proposal): bool => $proposal->type === NoticeType::NAME);

    return array_values(array_map(fn (Proposal $notice): array => [$notice->subject_type, $notice->subject_id, $notice->payload['text'] ?? null], $notices));
}

/** Řemeslník schválí kartu se zprávou kanálem `$channel`, s `$morning` na „Ráno v …“; vrátí zprávu ve frontě. */
function paperPdfQueue(object $test, ?AttachedPaper $paper, string $channel, bool $morning = false): RoomMessage
{
    $reply = $paper === null ? ['text' => 'Dobrý den, zítra se ozvu.'] : ['text' => "Dobrý den, posílám záruční list.\n\n".PortalMessageLink::PLACEHOLDER, ...$paper->reply()];
    $command = CustomerReplyCommand::call(InitiatedBy::Tradesman, $reply, null, OwnTextReply::NAME, $channel);
    $card = Proposals::approval($test->company, $test->room, ['type' => $command->name, 'input' => $command->input]);
    Proposals::answer($test->company, $test->scene->workerId, $card, SendAt::chosen($test->company, $card, $morning));
    WriteCustomerScene::drain();
    $queued = CompanyContext::run($test->company->id, fn () => RoomMessage::query()->where('proposal_id', $card)->sole());
    expect($queued)->channel->toBe($channel)->status->toBe(OutboundStatus::Queued);

    return $queued;
}

/** @return list<EmailMessage> odeslané e-maily po rozeslání fronty */
function paperPdfEmails(): array
{
    Outbound::dispatch(now('Europe/Prague')->addMinutes(5)->format('Y-m-d H:i'));

    return app(FakeEmailSender::class)->sent();
}

/** @return list<array{string, string, string}> přílohy jako [jméno, typ, sha256 obsahu] */
function paperPdfAttached(EmailMessage $email): array
{
    return array_map(fn ($attachment) => [$attachment->fileName, $attachment->contentType, hash('sha256', $attachment->content)], $email->attachments);
}

/**
 * Řemeslník řekne „pošli ten záruční list“, Bára zavolá `write_customer` a on kartu schválí. Komu daným kanálem ještě
 * nepsala (`$opening`), u toho první volání vrátí větu o představení. Vrátí větu karty a kanál odeslané zprávy.
 *
 * @param  array<string, mixed>  $more  další pole volání
 * @return array{string, string}
 */
function paperPdfAsked(object $test, string $name, AttachedPaper $paper, array $more, bool $opening, bool $morning = false): array
{
    Rules::messagesDefault($test->company);
    BlindFake::knows($paper->paperId, 'dokument z přípravy testu; vyhledání, ze kterého by ho Bára měla, test vynechává');
    $write = fn (string $id) => WriteCustomerScene::write($test->scene, ['name' => $name, 'text' => 'Dobrý den, posílám záruční list.', PaperAttachment::FIELD => $paper->paperId, ...$more], $id);
    TradesmanTurns::ask($test->scene, "Pošli ten záruční list: {$name}.", [...($opening ? [$write('call_opening')] : []), $write('call_paper'), TradesmanTurns::checkPassesOr(Reply::withText('Hotovo.')), Reply::withText('Hotovo.')]);
    WriteCustomerScene::drain();
    [$card] = array_values(array_filter(Outbound::proposals($test->company), fn (Proposal $card) => $card->type === 'approval' && $card->status === ProposalStatus::Pending));
    Proposals::answer($test->company, $test->scene->workerId, $card->id, SendAt::chosen($test->company, $card->id, $morning));
    WriteCustomerScene::drain();

    return [$card->payload['text'], CompanyContext::run($test->company->id, fn () => RoomMessage::query()->where('proposal_id', $card->id)->sole()->channel)];
}

it('zákaznice s telefonem i e-mailem dostane dokument e-mailem v příloze, i když sama píše SMS', function () {
    [$text, $channel] = paperPdfAsked($this, 'Jana Nováková', paperPdfCreate($this->company, $this->job), [], opening: true);

    $emails = paperPdfEmails();
    expect($text)->toBe('Poslat dokument „Záruční list“? Komu: Jana Nováková, jana.novakova@example.cz. Napsala bych k němu takhle.')
        ->and($channel)->toBe('email')
        ->and($emails)->toHaveCount(1)
        ->and($emails[0]->to)->toBe('jana.novakova@example.cz')
        ->and(array_column(paperPdfAttached($emails[0]), 0))->toBe(['Záruční list.pdf']);
});

it('bez e-mailu, nebo když řemeslník chce SMS, jde dokument SMS s odkazem', function (bool $hasEmail, array $more) {
    $name = $hasEmail ? 'Jana Nováková' : 'Petr Dvořák';
    $job = $hasEmail ? $this->job : Jobs::create($this->company, WriteCustomerScene::introduced($this->scene, $name, '+420602555999')['person'], 'Kuchyň Dvořák');
    $before = count(Outbound::sms());

    [, $channel] = paperPdfAsked($this, $name, paperPdfCreate($this->company, $job), $more, opening: false);

    expect($channel)->toBe('sms')
        ->and(paperPdfEmails())->toBe([])
        ->and(Outbound::sms())->toHaveCount($before + 1)
        ->and(json_encode(Outbound::sms()[$before], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))->toContain('/p/');
})->with(['jen telefon' => [false, []], 'na pokyn SMS' => [true, ['channel' => 'sms']]]);

it('e-mail nese dokument v příloze ve schválené verzi; odkaz v textu zůstává', function () {
    $paper = paperPdfCreate($this->company, $this->job);
    paperPdfQueue($this, $paper, 'email');

    $emails = paperPdfEmails();

    $stored = CompanyContext::run($this->company->id, fn () => DB::table('paper_renders')->where('version_id', $paper->versionId)->value('sha256'));
    expect($emails)->toHaveCount(1)
        ->and($emails[0]->to)->toBe('jana.novakova@example.cz')
        ->and(paperPdfAttached($emails[0]))->toBe([['Záruční list.pdf', 'application/pdf', $stored]])
        ->and($emails[0]->text)->toContain('/p/')
        ->and(paperPdfNotices($this))->toBe([]);
});

// Zakladatel 25. 12. 2026: „Neposlat a říct Vám to (Doporučeno)“.
it('dokument schválený večer a v noci změněný ráno neodejde a Bára to řemeslníkovi jednou řekne', function (string $channel, Closure $overnight, string $text) {
    Outbound::at('2026-11-09 22:30');
    $paper = paperPdfCreate($this->company, $this->job);
    $queued = paperPdfQueue($this, $paper, $channel, morning: true);
    $overnight($this, $paper);
    $before = count(Outbound::sms());

    Outbound::dispatch('2026-11-10 08:00');

    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(PaperStillCurrentRecheck::NAME)
        ->and(app(FakeEmailSender::class)->sent())->toBe([])
        ->and(Outbound::sms())->toHaveCount($before)
        ->and(paperPdfNotices($this))->toBe($told = [['job', $this->job, sprintf($text, 'Záruční list', '')]]);

    // Konzument tutéž událost zpracuje znovu, jako po pádu před posunem, a upravený dokument mezitím někdo zahodil: text by byl jiný.
    CompanyActions::run($this->company, new DiscardPaper($paper->paperId, 2), actor: $this->scene->tradesman());
    CompanyContext::run($this->company->id, function () use ($queued) {
        $id = DB::table('domain_events')->where('type', 'room.message_status_changed')->where('aggregate_id', $queued->id)->orderByDesc('seq')->value('id');
        app(OutdatedPaperNotices::class)->handle(app(EventLog::class)->findById((string) $id) ?? throw new LogicException('Stažení v logu není.'));
    });
    expect(paperPdfNotices($this))->toBe($told);
})->with(['e-mail' => ['email'], 'SMS' => ['sms']])->with([
    'upravený' => [fn (object $test, AttachedPaper $paper) => paperPdfEdit($test, $paper), OutdatedPaperNotices::CHANGED],
    'zahozený' => [fn (object $test, AttachedPaper $paper) => paperPdfDiscard($test, $paper), OutdatedPaperNotices::DISCARDED],
]);

// Zpráva, kterou řemeslník sám řekl poslat, má původ, který se jinak před odesláním nepřeověřuje.
it('zastaví i zprávu, kterou řemeslník sám řekl poslat a schválil na ráno', function () {
    Outbound::at('2026-11-09 22:30');
    $paper = paperPdfCreate($this->company, $this->job);
    paperPdfAsked($this, 'Jana Nováková', $paper, [], opening: true, morning: true);
    $queued = CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('status', OutboundStatus::Queued)->sole());
    expect($queued)->initiated_by->toBe(InitiatedBy::Tradesman)->status->toBe(OutboundStatus::Queued);
    paperPdfEdit($this, $paper);

    Outbound::dispatch('2026-11-10 08:00');

    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(PaperStillCurrentRecheck::NAME)
        ->and(app(FakeEmailSender::class)->sent())->toBe([])
        ->and(paperPdfNotices($this))->toBe([['job', $this->job, sprintf(OutdatedPaperNotices::CHANGED, 'Záruční list', '')]]);
});

it('zprávu s dokumentem staženou z jiného důvodu Bára za změnu dokumentu nevydává', function () {
    $queued = paperPdfQueue($this, paperPdfCreate($this->company, $this->job), 'email');

    Outbound::dispatch('2026-11-20 10:00');

    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->not->toBe(PaperStillCurrentRecheck::NAME)
        ->and(paperPdfNotices($this))->not->toContain(['job', $this->job, sprintf(OutdatedPaperNotices::CHANGED, 'Záruční list', '')]);
});

it('u dokumentu bez zakázky to Bára řekne v místnosti zákazníka', function () {
    $paper = paperPdfCreate($this->company, null, $this->customer);
    paperPdfQueue($this, $paper, 'email');
    paperPdfEdit($this, $paper);

    expect(paperPdfEmails())->toBe([])
        ->and(paperPdfNotices($this))->toBe([['room', $this->room, sprintf(OutdatedPaperNotices::CHANGED, 'Záruční list', '')]]);
});

it('po „pošli mu ji“ odejde nová verze, sama od sebe ne', function () {
    $paper = paperPdfCreate($this->company, $this->job);
    paperPdfQueue($this, $paper, 'email');
    $new = paperPdfEdit($this, $paper);
    expect(paperPdfEmails())->toBe([])
        ->and(paperPdfNotices($this))->toHaveCount(1);

    [$text] = paperPdfAsked($this, 'Jana Nováková', $new, [], opening: true);

    $emails = paperPdfEmails();
    expect($text)->toStartWith('Poslat dokument „Záruční list na tři roky“?')
        ->and($emails)->toHaveCount(1)
        ->and(array_column(paperPdfAttached($emails[0]), 0))->toBe(['Záruční list na tři roky.pdf']);
});

it('když řemeslník novou verzi už poslal, odejde jen ona a Bára o staré nic neříká', function () {
    $paper = paperPdfCreate($this->company, $this->job);
    $old = paperPdfQueue($this, $paper, 'email');
    paperPdfQueue($this, paperPdfEdit($this, $paper), 'email');

    $emails = paperPdfEmails();
    expect($emails)->toHaveCount(1)
        ->and(array_column(paperPdfAttached($emails[0]), 0))->toBe(['Záruční list na tři roky.pdf'])
        ->and(Outbound::message($this->company, $old->id)->status)->toBe(OutboundStatus::Withdrawn)
        ->and(paperPdfNotices($this))->toBe([]);
});

it('opakovaný pokus se starou verzí neodejde, Bára netvrdí, že nedošla ani poprvé, a na opakování se neptá', function () {
    $paper = paperPdfCreate($this->company, $this->job);
    $queued = paperPdfQueue($this, $paper, 'email');
    CompanyActions::run($this->company, new RunStatement('update room_messages set attempt = 2, retries_unknown = true where id = ?', [$queued->id]));
    paperPdfEdit($this, $paper);
    $before = count(Outbound::proposals($this->company));

    expect(paperPdfEmails())->toBe([])
        ->and(paperPdfNotices($this))->toBe([['job', $this->job, sprintf(OutdatedPaperNotices::CHANGED, 'Záruční list', OutdatedQuoteNotices::AGAIN)]])
        ->and(Outbound::proposals($this->company))->toHaveCount($before + 1);
});

it('SMS s dokumentem přílohu nemá, nese jen odkaz', function () {
    $before = count(Outbound::sms());
    paperPdfQueue($this, paperPdfCreate($this->company, $this->job), 'sms');

    expect(paperPdfEmails())->toBe([])
        ->and(Outbound::sms())->toHaveCount($before + 1)
        ->and(json_encode(Outbound::sms()[$before], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))->toContain('/p/');
});

it('zpráva bez dokumentu odejde e-mailem bez přílohy', function () {
    paperPdfCreate($this->company, $this->job);
    paperPdfQueue($this, null, 'email');

    $emails = paperPdfEmails();
    expect($emails)->toHaveCount(1)->and($emails[0]->attachments)->toBe([]);
});

it('zahozený ani cizí dokument se nepřiloží: jiný zákazník, jiná firma ani verze jiného dokumentu', function () {
    $own = paperPdfCreate($this->company, $this->job);
    $second = paperPdfCreate($this->company, $this->job);
    $neighbour = paperPdfCreate($this->company, Jobs::create($this->company, People::create($this->company, 'Petr Dvořák', '+420602555999'), 'Kuchyň Dvořák'));
    $other = Companies::create('Cizí firma');
    $foreign = paperPdfCreate($other, Jobs::create($other, People::create($other, 'Karel Malý', '+420602555777'), 'Terasa'));
    $of = fn (AttachedPaper $paper) => CompanyContext::run($this->company->id, fn () => app(PaperEmailAttachment::class)
        ->of((new RoomMessage)->forceFill(['company_id' => $this->company->id, 'room_id' => $this->room, ...$paper->reply()])));

    $file = $of($own);
    expect($file)->not->toBeNull()->name->toBe('Záruční list');
    fclose($file->stream);

    expect($of($neighbour))->toBeNull()
        ->and($of($foreign))->toBeNull()
        ->and($of(new AttachedPaper($own->paperId, $second->versionId)))->toBeNull();
    paperPdfDiscard($this, $own);
    expect($of($own))->toBeNull();
});
