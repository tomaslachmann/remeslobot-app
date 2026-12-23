<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Email\Inbound\Attachments\InboundAttachmentRetention;
use App\Domain\Email\Inbound\EmailInbox;
use App\Domain\Email\Inbound\InboundEmail;
use App\Domain\Files\Files;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\EmailThreads\RecordInboundEmail;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\PersonErasure\RoomsErasureStep;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Výmaz člověka, který psal e-mailem (#242, #1569, #1570), přes `ErasePerson` (šev 1). Skutečný commit: soubor vzniká
 * mimo transakci.
 *
 * | Data | Po výmazu |
 * |---|---|
 * | e-mail s fotkou v jeho místnosti | zpráva i příloha smazané, výmaz projde |
 * | předmět a vlákno ve vstupu příkazu, který je zapsal | pole `null`, ID zprávy a počet příloh zůstanou |
 * | jeho e-mail v místnosti jiného zákazníka | řádek bez textu, předmětu, vlákna a přílohy |
 * | zápis předmětu a vlákna, který na výmaz čekal | odmítne se `person_erased`, předmět nezůstane ani ve vstupu |
 * | e-mail jiného zákazníka s přílohou | beze změny |
 */

uses(CleanDatabase::class);

const ERASED_EMAIL = 'jana.horakova@example.cz';

beforeEach(function () {
    Outbound::at('2026-11-03 10:00');
    config(['email.inbound.domain' => 'bara.example']);
    $this->company = Companies::two()[0];
    $this->erase = function (string $personId): void {
        $result = CompanyActions::run($this->company, new ErasePerson($personId));
        expect($result->ok())->toBeTrue($result->reason ?? '');
    };
});

afterEach(fn () => Outbound::resetClock());

/** Příchozí e-mail s předmětem, vláknem a jednou fotkou; vrátí jeho zprávu. */
function erasureEmail(Company $company, string $from, string $id): RoomMessage
{
    app(EmailInbox::class)->receive(new InboundEmail(
        'fake', $id, $from, [$company->slug.'@bara.example'], 'Horáková, Lipová 12', 'Posílám fotku.',
        senderAuthenticated: true, automatic: false, internetMessageId: "<{$id}@posta.example>", references: '<r1@posta.example>', attachments: [FileFixtures::png($id)],
    ));

    return CompanyContext::run($company->id, fn () => RoomMessage::query()->where('provider_message_id', $id)->firstOrFail());
}

/** @return list<string> zprávy, které mají přílohu */
function erasureAttached(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('attachments')->orderBy('id')->pluck('message_id')->all());
}

/** @return list<array<string, mixed>> vstupy zápisů předmětu a vlákna ke zprávě */
function erasureEmailInputs(Company $company, string $messageId): array
{
    return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('command_type', RecordInboundEmail::class)
        ->where('input->messageId', $messageId)->orderBy('id')->pluck('input')->map(fn (string $input) => json_decode($input, true))->all());
}

it('e-mail s fotkou: výmaz projde, zmizí zpráva, příloha i předmět ve vstupu příkazu; cizí e-mail zůstane', function () {
    $message = erasureEmail($this->company, ERASED_EMAIL, 'm-1');
    $kept = erasureEmail($this->company, 'petr.soused@example.cz', 'm-2');
    expect(erasureAttached($this->company))->toBe([$message->id, $kept->id])
        ->and(erasureEmailInputs($this->company, $message->id)[0]['subject'])->toBe('Horáková, Lipová 12');

    ($this->erase)((string) $message->author_person_id);

    expect(CompanyContext::run($this->company->id, fn () => RoomMessage::query()->pluck('id')->all()))->toBe([$kept->id])
        ->and(erasureAttached($this->company))->toBe([$kept->id])
        ->and(CompanyActions::events($this->company, 'attachment.removed'))->toHaveCount(1)
        ->and(erasureEmailInputs($this->company, $message->id))->toHaveCount(2)
        ->each->toMatchArray(['messageId' => $message->id, 'attachments' => 1, 'subject' => null, 'references' => null, 'internetMessageId' => null])
        ->and(erasureEmailInputs($this->company, $kept->id)[0])->toMatchArray(['subject' => 'Horáková, Lipová 12', 'internetMessageId' => '<m-2@posta.example>']);
});

it('jeho e-mail v místnosti jiného zákazníka zůstane bez předmětu, vlákna a přílohy a pozdní zápis se odmítne', function () {
    $neighbour = People::create($this->company, 'Petr Soused', '+420777000222');
    $id = (string) Rooms::receive($this->company, new IncomingMessage('email', 'fake', 'm-1', 'Klíče mám já.', senderAddress: ERASED_EMAIL, roomPersonId: $neighbour))->messageId;
    $record = new RecordInboundEmail($id, '<m-1@posta.example>', '<r1@posta.example>', 'Horáková, Lipová 12', 1);
    expect(CompanyActions::run($this->company, $record)->ok())->toBeTrue();
    $system = Actor::system($this->company->id);
    $file = app(Files::class)->storeIncoming($system, FileFixtures::stream(FileFixtures::png('klíče')), 'message', $id, InboundAttachmentRetention::NAME);
    app(Files::class)->attach($system, $id, $file);

    ($this->erase)((string) Rooms::message($this->company, $id)->author_person_id);
    $late = CompanyActions::run($this->company, $record);

    expect(Rooms::message($this->company, $id))->body->toBe(RoomsErasureStep::ERASED_BODY)
        ->subject->toBeNull()->email_message_id->toBeNull()->email_references->toBeNull()
        ->and(erasureAttached($this->company))->toBe([])
        ->and($late->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and(array_column(erasureEmailInputs($this->company, $id), 'subject'))->toBe([null, null]);
});
