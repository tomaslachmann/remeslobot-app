<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\Email\EmailServiceProvider;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\RecordIdentifierComplaint;
use App\Domain\People\Actions\RemovePersonIdentifier;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Identifiers\PreferredIdentifier;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\Email\EmailTransport;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Channels\Transports;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Odeslání e-mailu (#244, díl 1) přes port e-mailu s falešným ovladačem: šev 1, příjem přes `Inbox`, odeslání přes
 * hranici odchozích zpráv a dispečer. Skutečný commit: dispečer odesílá mimo transakci testu.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákaznice napsala e-mailem | e-mail se nabídne, odpověď odejde z adresy parťáka na její adresu |
 * | dvě adresy, psala z druhé | na druhou |
 * | zpráva, která na nic neodpovídá | na nejstarší adresu |
 * | stížnost na adresu (#1594) | ta adresa se nevybere; bez jiné se e-mail nenabídne a zpráva neodejde (`no_email_address`) |
 * | adresa se stížností odebraná a přidaná znovu (díl 5) | pořád se nevybere, e-mail se nenabídne a zpráva neodejde |
 * | člověk bez adresy | e-mail se nenabídne, `no_email_address` |
 * | zpráva bez člověka | `no_address` |
 * | adresa člověka je adresa parťáka | e-mail se nenabídne, `own_address` |
 * | ovladač nedoručuje (falešný mimo `local`/`testing`) | e-mail se nenabídne, zpráva `failed` `not_delivering`, i přes dispečer |
 * | firma bez adresy parťáka | e-mail se nenabídne, `no_sender_address`, nic neodejde |
 * | adresa parťáka jinou velikostí písmen | pořád vlastní adresa, `own_address` |
 * | neznámý `EMAIL_DRIVER` | start spadne s hláškou |
 * | text zprávy | odejde beze změny, s referencí pokusu |
 */

uses(CleanDatabase::class);

const EMAIL_FIRST = 'jana.novakova@example.cz';

const EMAIL_SECOND = 'jana@novakovi.cz';

/**
 * Zákaznice Jana Nováková napíše e-mail z adresy `$address`.
 *
 * @return array{room: string, input: string, person: string}
 */
function emailReceive(Company $company, string $address): array
{
    $received = Rooms::receive($company, new IncomingMessage('email', 'ses', (string) Str::uuid7(), 'Kolik stojí podlaha?', senderAddress: $address));

    return ['room' => (string) $received->roomId, 'input' => (string) $received->messageId, 'person' => (string) $received->senderPersonId];
}

/**
 * Odpověď parťáka na zprávu `$inputId`, rozeslaná dispečerem; vrátí odeslané e-maily.
 *
 * @return list<EmailMessage>
 */
function emailDispatch(Company $company, string $roomId, string $inputId): array
{
    Outbound::queued($company, Outbound::send($company, $roomId, new HandoffTemplate, InitiatedBy::Handoff, $inputId));
    Outbound::dispatch('2026-11-03 10:30');

    return app(FakeEmailSender::class)->sent();
}

/**
 * Nabízené kanály odpovědi v místnosti.
 *
 * @return list<string>
 */
function emailOffer(Company $company, string $roomId): array
{
    return CompanyContext::run($company->id, fn () => app(CustomerOutbox::class)->offer($roomId))->channels;
}

/** Zpráva místnosti s textem `$body` přímo modulem odeslání e-mailu, jak ji pošle dispečer. */
function emailTransport(Company $company, string $roomId, ?string $replyTo, string $body = 'Dobrý den'): DispatchResult
{
    return app(EmailTransport::class)->send(Addressee::of(new RoomMessage([
        'company_id' => $company->id, 'id' => (string) Str::uuid7(), 'room_id' => $roomId,
        'reply_to_id' => $replyTo, 'body' => $body, 'attempt' => 1,
    ])));
}

/** Stížnost příjemce na adresu `$address` (#1594). */
function emailComplain(Company $company, string $address): void
{
    $identifier = CompanyContext::run($company->id, fn () => PersonIdentifier::query()->where('value_normalized', $address)->sole());
    expect(People::run($company, new RecordIdentifierComplaint($identifier->id))->ok())->toBeTrue();
}

beforeEach(fn () => Outbound::at('2026-11-03 10:00'));

afterEach(fn () => Outbound::resetClock());

it('zákaznice napsala e-mailem: e-mail se nabídne a odpověď odejde z adresy parťáka na její adresu', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = emailReceive($a, EMAIL_FIRST);

    $sent = emailDispatch($a, $customer['room'], $customer['input']);
    $message = CompanyContext::run($a->id, fn () => RoomMessage::query()->where('room_id', $customer['room'])->where('direction', 'outbound')->sole());

    expect(emailOffer($a, $customer['room']))->toContain('email')
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->from->toBe(FakeEmailSender::ADDRESS)->to->toBe(EMAIL_FIRST)->companyId->toBe($a->id)
        ->reference->toBe(Addressee::reference($message->id, 1))
        ->and($message)->channel->toBe('email')->status->toBe(OutboundStatus::Sent)->provider->toBe('fake');
});

it('text zprávy odejde beze změny', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = emailReceive($a, EMAIL_FIRST);
    $text = "  Dobrý den,\n\nv sobotu  jsem tam v 8. 🙂 \r\n ";

    $result = emailTransport($a, $customer['room'], $customer['input'], $text);

    expect($result->status)->toBe(OutboundStatus::Sent)
        ->and(app(FakeEmailSender::class)->sent()[0]->text)->toBe($text);
});

it('zákaznice se dvěma adresami napíše z druhé: odpověď jde na druhou, zpráva bez vstupu na nejstarší', function () {
    $a = Companies::create('Hájek podlahy');
    $first = emailReceive($a, EMAIL_FIRST);
    People::run($a, new AddPersonIdentifier($first['person'], 'email', EMAIL_SECOND));
    $second = emailReceive($a, EMAIL_SECOND);

    expect($second)->person->toBe($first['person'])->room->toBe($first['room'])
        ->and(array_map(fn (EmailMessage $email) => $email->to, emailDispatch($a, $second['room'], $second['input'])))->toBe([EMAIL_SECOND])
        ->and(emailTransport($a, $second['room'], null)->status)->toBe(OutboundStatus::Sent)
        ->and(array_map(fn (EmailMessage $email) => $email->to, app(FakeEmailSender::class)->sent()))->toBe([EMAIL_SECOND, EMAIL_FIRST]);
});

it('stížnost na adresu: ta se nevybere, jde se na jinou; bez jiné se e-mail nenabídne a zpráva neodejde', function () {
    $a = Companies::create('Hájek podlahy');
    $first = emailReceive($a, EMAIL_FIRST);
    People::run($a, new AddPersonIdentifier($first['person'], 'email', EMAIL_SECOND));
    emailComplain($a, EMAIL_FIRST);

    emailTransport($a, $first['room'], $first['input']);
    emailComplain($a, EMAIL_SECOND);
    $refused = emailTransport($a, $first['room'], $first['input']);

    expect(array_map(fn (EmailMessage $email) => $email->to, app(FakeEmailSender::class)->sent()))->toBe([EMAIL_SECOND])
        ->and($refused)->status->toBe(OutboundStatus::Failed)->reason->toBe('no_email_address')
        ->and(emailOffer($a, $first['room']))->not->toContain('email');
});

it('adresa se stížností odebraná a přidaná znovu zůstane zablokovaná: e-mail se nenabídne a zpráva neodejde', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = emailReceive($a, EMAIL_FIRST);
    emailComplain($a, EMAIL_FIRST);
    expect(People::run($a, new RemovePersonIdentifier($customer['person'], 'email', EMAIL_FIRST))->ok())->toBeTrue()
        ->and(People::run($a, new AddPersonIdentifier($customer['person'], 'email', EMAIL_FIRST))->ok())->toBeTrue();

    expect(emailOffer($a, $customer['room']))->not->toContain('email')
        ->and(emailTransport($a, $customer['room'], null))->status->toBe(OutboundStatus::Failed)->reason->toBe('no_email_address')
        ->and(app(FakeEmailSender::class)->sent())->toBe([]);
});

it('člověk bez adresy: e-mail se nenabídne a zpráva neodejde (no_email_address)', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'email');

    $result = emailTransport($a, $customer['room'], $customer['input']);

    expect(emailOffer($a, $customer['room']))->not->toContain('email')
        ->and($result)->status->toBe(OutboundStatus::Failed)->reason->toBe('no_email_address')
        ->and(app(FakeEmailSender::class)->sent())->toBe([]);
});

it('zpráva bez člověka nemá kam odejít (no_address) a e-mail ji nedosáhne', function () {
    $a = Companies::create('Hájek podlahy');
    $room = (string) Rooms::hiddenCall($a, 'hovor-1')->roomId;

    expect(emailTransport($a, $room, null))->status->toBe(OutboundStatus::Failed)->reason->toBe('no_address')
        ->and(app(EmailTransport::class)->reaches(new Recipient($a->id, $room, null)))->toBeFalse();
});

it('adresa člověka je adresa parťáka: e-mail se nenabídne a neodejde (own_address)', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = emailReceive($a, FakeEmailSender::ADDRESS);

    expect(emailOffer($a, $customer['room']))->not->toContain('email')
        ->and(emailTransport($a, $customer['room'], $customer['input']))->status->toBe(OutboundStatus::Failed)->reason->toBe('own_address')
        ->and(app(FakeEmailSender::class)->sent())->toBe([]);

    app()->instance(EmailDriver::class, emailStubDriver(true, 'Asistent@Remeslobot.INVALID'));

    expect(emailTransport($a, $customer['room'], $customer['input']))->status->toBe(OutboundStatus::Failed)->reason->toBe('own_address');
});

/** Ovladač, který doručuje podle `$delivers` a posílá z `$address`; `send` se nesmí zavolat. */
function emailStubDriver(bool $delivers, ?string $address): EmailDriver
{
    return new readonly class($delivers, $address) implements EmailDriver
    {
        public function __construct(private bool $delivers, private ?string $address) {}

        public function name(): string
        {
            return 'stub';
        }

        public function send(EmailMessage $message): DispatchResult
        {
            throw new LogicException('Tenhle ovladač neposílá.');
        }

        public function delivers(): bool
        {
            return $this->delivers;
        }

        public function senderAddress(string $companyId): ?string
        {
            return $this->address;
        }
    };
}

it('ovladač, který nedoručuje: e-mail se nenabídne a zpráva neskončí odeslaná (not_delivering), ani přes dispečer', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = emailReceive($a, EMAIL_FIRST);
    app()->instance(EmailDriver::class, emailStubDriver(false, FakeEmailSender::ADDRESS));

    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Handoff, $customer['input']));
    Outbound::dispatch('2026-11-03 10:30');

    expect(emailOffer($a, $customer['room']))->not->toContain('email')
        ->and(emailTransport($a, $customer['room'], $customer['input']))->status->toBe(OutboundStatus::Failed)->reason->toBe('not_delivering')
        ->and($message->channel)->toBe('email')
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Failed)->status_reason->toBe('not_delivering');
});

it('falešný ovladač doručuje jen v local a testing; dohledání se nikdy nedozví víc než „neví se“', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = emailReceive($a, EMAIL_FIRST);
    $fake = app(FakeEmailSender::class);
    $outgoing = Addressee::of(new RoomMessage(['company_id' => $a->id, 'id' => (string) Str::uuid7(), 'room_id' => $customer['room'], 'reply_to_id' => $customer['input'], 'body' => 'Dobrý den', 'attempt' => 1]));
    $testing = $fake->delivers();
    app()->instance('env', 'production');
    $production = $fake->delivers();
    app()->instance('env', 'testing');

    expect([$testing, $production])->toBe([true, false])
        ->and(app(EmailTransport::class)->lookup($outgoing)->status)->toBe(OutboundStatus::Unknown)
        ->and(app(Transports::class)->get('email'))->toBeInstanceOf(EmailTransport::class);
});

it('neznámý EMAIL_DRIVER shodí start srozumitelnou hláškou', function () {
    Config::set('email.driver', 'sess');

    expect(fn () => new EmailServiceProvider(app())->boot())->toThrow(LogicException::class, 'EMAIL_DRIVER „sess“ není ovladač e-mailu; známé: fake, ses.');
});

it('firma bez adresy parťáka: e-mail se nenabídne a nic neodejde (no_sender_address)', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = emailReceive($a, EMAIL_FIRST);
    app()->instance(EmailDriver::class, emailStubDriver(true, null));

    expect(emailOffer($a, $customer['room']))->not->toContain('email')
        ->and(emailTransport($a, $customer['room'], $customer['input']))->status->toBe(OutboundStatus::Failed)->reason->toBe('no_sender_address');
});

it('výběr identifikátoru: přednost má ten, ze kterého psal; jinak nejstarší, při stejném čase menší ID', function () {
    $at = CarbonImmutable::parse('2026-11-03 10:00');
    $identifier = fn (string $id, CarbonImmutable $created) => tap(new PersonIdentifier(['id' => $id, 'value_normalized' => "{$id}@example.cz"]), fn (PersonIdentifier $row) => $row->created_at = $created);
    $candidates = collect([$identifier('c', $at->addMinute()), $identifier('b', $at), $identifier('a', $at)]);

    expect(PreferredIdentifier::of($candidates, null)?->id)->toBe('a')
        ->and(PreferredIdentifier::of($candidates, 'c')?->id)->toBe('c')
        ->and(PreferredIdentifier::of($candidates, 'jiny')?->id)->toBe('a')
        ->and(PreferredIdentifier::of(collect(), null))->toBeNull();
});
