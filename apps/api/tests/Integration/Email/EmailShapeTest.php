<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Actions\Actor;
use App\Domain\Actions\HardLimit;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Company\Company;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\Channels\Email\EmailSubject;
use App\Domain\Rooms\Channels\Email\Subject\Writer\SubjectWriter;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\RecordSubject;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\Outbound\TemplateSubjects\TemplateSubject;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Podoba e-mailu (#2006): předmět říká, o čem zpráva je (zakladatel 14. 12. 2026: „predmet ma byt predmet emailu“),
 * tělo je text zprávy; oznámení AI nese jen zpráva parťáka, „Píšu sám“ odejde beze změny. Model je jen falešný.
 *
 * | Situace | Předmět |
 * |---|---|
 * | první zpráva parťáka do místnosti | shrnutí od modelu, uložené u zprávy |
 * | „Píšu sám“ | shrnutí od modelu (Bára ho doplní), tělo beze změny |
 * | další zpráva v téže místnosti | nový předmět od modelu, žádné „Re:“ (zakladatel 14. 12.: „Vždy nový věcný předmět“) |
 * | šablona s vlastním předmětem | předmět šablony bez modelu |
 * | model selže / číslo, které v textu není / úsporný režim / vypnuto | bez modelu: jediná otevřená zakázka, jinak firma |
 * | výjimka při tvorbě nebo zápisu předmětu | e-mail odejde, předmět bez modelu |
 * | řídicí znaky, dlouhý text | jeden řádek, nejvýš 120 znaků na hranici znaku |
 * | první zpráva řemeslníka | tělo s podpisem „jméno, firma“, bez oznámení AI |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::at('2026-11-03 10:00');
    Config::set('email.subject.write', true);
});

afterEach(fn () => Outbound::resetClock());

/**
 * Zákaznice napsala e-mailem; vrátí místnost, ID její zprávy a ID zákaznice.
 *
 * @return array{room: string, input: string, person: string}
 */
function shapeCustomer(Company $company): array
{
    $received = Rooms::receive($company, new IncomingMessage('email', 'ses', (string) Str::uuid7(), 'Kolik stojí podlaha?', senderAddress: 'jana.novakova@example.cz'));

    return ['room' => (string) $received->roomId, 'input' => (string) $received->messageId, 'person' => (string) $received->senderPersonId];
}

/** Řemeslník napíše sám do místnosti e-mailem a zpráva odejde; vrátí odeslané e-maily. */
function shapeWriteMyself(Company $company, string $room, string $text, string $at = '2026-11-03 10:30'): array
{
    CompanyContext::run($company->id, fn () => app(TradesmanMessages::class)->write(Outbound::tradesman($company), $room, $text, 'email', 'key-'.Str::uuid7()));
    Outbound::dispatch($at);

    return app(FakeEmailSender::class)->sent();
}

/**
 * Otevřená zakázka zákaznice; vrátí její ID.
 *
 * @param  array{person: string}  $customer
 */
function shapeJob(Company $company, array $customer, string $title = 'Pokládka podlahy v obýváku'): string
{
    return Jobs::create($company, $customer['person'], $title);
}

function shapeSubjectReply(string $subject): Reply
{
    return Reply::withText(json_encode(['subject' => $subject], JSON_UNESCAPED_UNICODE));
}

it('zpráva parťáka: předmět je shrnutí od modelu a uloží se u zprávy, tělo začíná oznámením AI', function () {
    $model = FakeModel::swap([shapeSubjectReply('Cena pokládky podlahy')]);
    $a = Companies::create('Hájek podlahy');
    $customer = shapeCustomer($a);

    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Handoff, $customer['input']));
    Outbound::dispatch('2026-11-03 10:30');
    $sent = app(FakeEmailSender::class)->sent();
    $prompt = $model->prompts()[0];

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->subject)->toBe('Cena pokládky podlahy')
        ->and($sent[0]->text)->toStartWith('Dobrý den, jsem ')->toContain('AI asistent')
        ->and(CompanyContext::run($a->id, fn () => RoomMessage::query()->find($message->id)->subject))->toBe('Cena pokládky podlahy')
        ->and($prompt->purpose)->toBe(SubjectWriter::PURPOSE)
        ->and($prompt->tools)->toBe([])
        ->and($prompt->messages[0]->content[0]->text)->toContain($sent[0]->text);
});

it('Píšu sám: předmět doplní model, tělo odejde přesně jako napsal', function () {
    FakeModel::swap([shapeSubjectReply('Zítřejší příjezd v 8')]);
    $a = Companies::create('Hájek podlahy');
    $customer = shapeCustomer($a);
    $text = "Dobrý den,\nzítra v 8 jsem u vás. Jan";

    $sent = shapeWriteMyself($a, $customer['room'], $text);

    expect($sent)->toHaveCount(1)
        ->and($sent[0])->toBeInstanceOf(EmailMessage::class)
        ->and($sent[0]->subject)->toBe('Zítřejší příjezd v 8')
        ->and($sent[0]->text)->toBe($text);
});

it('každá další zpráva v téže místnosti dostane vlastní předmět od modelu, bez „Re:“', function () {
    $model = FakeModel::swap([shapeSubjectReply('Termín pokládky'), shapeSubjectReply('Přesun na pátek')]);
    $a = Companies::create('Hájek podlahy');
    $customer = shapeCustomer($a);

    shapeWriteMyself($a, $customer['room'], 'Můžu přijet ve čtvrtek.');
    $sent = shapeWriteMyself($a, $customer['room'], 'Nebo radši v pátek?', '2026-11-03 10:40');

    expect(array_map(fn (EmailMessage $email) => $email->subject, $sent))->toBe(['Termín pokládky', 'Přesun na pátek'])
        ->and($model->prompts())->toHaveCount(2)
        ->and($model->prompts()[1]->messages[0]->content[0]->text)->toContain('Nebo radši v pátek?');
});

it('šablona s vlastním předmětem ho dostane bez modelu', function () {
    $model = FakeModel::swap();
    app()->instance('test.handoff_subject', new class implements TemplateSubject
    {
        public function name(): string
        {
            return HandoffTemplate::NAME;
        }

        public function of(RoomMessage $message): string
        {
            return "Předání\nřemeslníkovi";
        }
    });
    app()->tag(['test.handoff_subject'], RoomsServiceProvider::TEMPLATE_SUBJECTS);
    $a = Companies::create('Hájek podlahy');
    $customer = shapeCustomer($a);

    Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Handoff, $customer['input']));
    Outbound::dispatch('2026-11-03 10:30');

    expect(app(FakeEmailSender::class)->sent()[0]->subject)->toBe('Předání řemeslníkovi')
        ->and($model->prompts())->toBe([]);
});

it('bez použitelného předmětu od modelu: název jediné otevřené zakázky zákaznice, jinak název firmy', function (Closure $situation, Closure $jobs, string $expected) {
    $a = Companies::create('Hájek podlahy');
    $customer = shapeCustomer($a);
    $jobs($a, $customer);
    $situation($a);

    // Předmět bez modelu se uloží u zprávy stejně jako od modelu: nevznikl výjimkou mimo krok.
    expect(shapeWriteMyself($a, $customer['room'], 'Dobrý den, posílám cenu.')[0]->subject)->toBe($expected)
        ->and(CompanyContext::run($a->id, fn () => RoomMessage::query()->whereNotNull('subject')->sole()->subject))->toBe($expected);
})->with([
    'model selže, zakázka' => [fn () => FakeModel::swap([fn (): Reply => throw ModelFailed::because('výpadek')]), fn (Company $a, array $c) => shapeJob($a, $c), 'Pokládka podlahy v obýváku'],
    'model selže, bez zakázky' => [fn () => FakeModel::swap([fn (): Reply => throw ModelFailed::because('výpadek')]), fn () => null, 'Hájek podlahy'],
    'model selže, dvě otevřené zakázky' => [fn () => FakeModel::swap([fn (): Reply => throw ModelFailed::because('výpadek')]), fn (Company $a, array $c) => [shapeJob($a, $c), shapeJob($a, $c, 'Schody')], 'Hájek podlahy'],
    'model selže, zakázka uzavřená' => [fn () => FakeModel::swap([fn (): Reply => throw ModelFailed::because('výpadek')]), fn (Company $a, array $c) => CompanyActions::run($a, new OverrideJobStatus(shapeJob($a, $c), JobStatus::Lost, 1, CloseReason::CustomerRejected)), 'Hájek podlahy'],
    'model selže, zakázka čeká na kontrolu (#738)' => [fn () => FakeModel::swap([fn (): Reply => throw ModelFailed::because('výpadek')]), fn (Company $a, array $c) => Proposals::send($a, new RaiseProposal('notice', 'room', $c['room'], ['text' => 'Zakázka ke kontrole.'], JobsUnderReview::key(shapeJob($a, $c)), about: About::noArea()->waiting())), 'Hájek podlahy'],
    'číslo, které v textu není' => [fn () => FakeModel::swap([shapeSubjectReply('Cena 45 000 Kč')]), fn () => null, 'Hájek podlahy'],
    'delší než strop' => [fn () => FakeModel::swap([shapeSubjectReply(str_repeat('podlaha ', 20))]), fn () => null, 'Hájek podlahy'],
    'úsporný režim' => [fn (Company $a) => [FakeModel::swap(), DB::connection(Connections::OWNER)->table('companies')->where('id', $a->id)->update(['mode' => 'reduced', 'mode_reason' => 'hard_cap', 'previous_mode' => 'trial', 'mode_reason_at' => now()])], fn () => null, 'Hájek podlahy'],
    'předmět od modelu vypnutý' => [fn () => [FakeModel::swap(), Config::set('email.subject.write', false)], fn () => null, 'Hájek podlahy'],
]);

it('číslo z předmětu musí být celé číslo z textu, mezery mezi číslicemi se nespojují', function (string $subject, string $body, bool $kept) {
    FakeModel::swap([shapeSubjectReply($subject)]);
    $a = Companies::create('Hájek podlahy');
    $customer = shapeCustomer($a);

    expect(shapeWriteMyself($a, $customer['room'], $body)[0]->subject)->toBe($kept ? $subject : 'Hájek podlahy');
})->with([
    '„5 000“ proti „15 000“' => ['Cena 5 000 Kč', 'Cena je 15 000 Kč.', false],
    '„v 8“ proti „18“ a „28“' => ['Příjezd v 8', 'Přijedu 18. 11., objednávka 28.', false],
    '„9500“ proti „9 500“' => ['Cena 9500 Kč', 'Cena je 9 500 Kč.', false],
    '„9 500“ proti „9 500“' => ['Cena 9 500 Kč', 'Cena je 9 500 Kč.', true],
    'datum „15. 12.“ proti „15.12.“' => ['Termín 15. 12.', 'Přijedu 15.12. ráno.', true],
]);

it('výjimka nebo odmítnutí při zápisu předmětu e-mail nezdrží', function (Closure $check, string $expected) {
    $model = FakeModel::swap([shapeSubjectReply('Termín pokládky')]);
    app()->bind('test.subject_limit', fn () => new class($check) implements HardLimit
    {
        public function __construct(private Closure $check) {}

        public function check(Actor $actor, Action $action): ?string
        {
            return $action instanceof RecordSubject ? ($this->check)() : null;
        }
    });
    app()->tag('test.subject_limit', ActionsServiceProvider::HARD_LIMITS);
    $a = Companies::create('Hájek podlahy');
    $customer = shapeCustomer($a);

    $sent = shapeWriteMyself($a, $customer['room'], 'Můžu přijet ve čtvrtek.');

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->subject)->toBe($expected)
        ->and(CompanyContext::run($a->id, fn () => RoomMessage::query()->whereNotNull('subject')->count()))->toBe(0)
        ->and($model->prompts())->toHaveCount(1);
})->with([
    'zápis vyhodí výjimku: předmět bez modelu' => [fn (): string => throw new RuntimeException('databáze nejede'), 'Hájek podlahy'],
    'zápis odmítnutý: předmět od modelu' => [fn (): string => 'odmítnuto', 'Termín pokládky'],
]);

it('uložený předmět se nepřepíše: platí první zapsaný', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = shapeCustomer($a);
    $actions = app(Actions::class);

    $first = $actions->run(Actor::system($a->id), new RecordSubject($customer['input'], 'Termín pokládky'));
    $second = $actions->run(Actor::system($a->id), new RecordSubject($customer['input'], 'Přesun na pátek'));

    expect($first->data['subject'])->toBe('Termín pokládky')
        ->and($second->data['subject'])->toBe('Termín pokládky')
        ->and(CompanyContext::run($a->id, fn () => RoomMessage::query()->find($customer['input'])->subject))->toBe('Termín pokládky');
});

it('předmět od modelu s řídicími znaky zůstane na jednom řádku a číslo z textu projde', function () {
    FakeModel::swap([shapeSubjectReply("Termín\u{202E} 12.\u{200B} 11.\nv\t8")]);
    $a = Companies::create('Hájek podlahy');
    $customer = shapeCustomer($a);

    expect(shapeWriteMyself($a, $customer['room'], 'Přijedu 12. 11. v 8.')[0]->subject)->toBe('Termín 12. 11. v 8');
});

it('řádek předmětu: firma se zalomením nebo prázdná nerozbije hlavičku, dlouhý text se zkrátí na hranici znaku', function () {
    $long = EmailSubject::line(str_repeat('Žlutý kůň ', 25));

    expect(EmailSubject::line("Hájek\r\npodlahy\t s.r.o. "))->toBe('Hájek podlahy s.r.o.')
        ->and(EmailSubject::line("Hájek\u{202E}podlahy\u{200B}s.r.o."))->toBe('Hájek podlahy s.r.o.')
        ->and(EmailSubject::line('   '))->toBe(EmailSubject::FALLBACK)
        ->and(mb_strlen($long))->toBe(EmailSubject::MAX_LENGTH)
        ->and($long)->toStartWith('Žlutý kůň')->toEndWith('…')
        ->and(mb_check_encoding($long, 'UTF-8'))->toBeTrue();
});

it('opakovaný pokus odejde s uloženým předmětem, model se znovu neptá', function () {
    $model = FakeModel::swap([shapeSubjectReply('Termín pokládky')]);
    $a = Companies::create('Hájek podlahy');
    $customer = shapeCustomer($a);
    shapeWriteMyself($a, $customer['room'], 'Můžu přijet ve čtvrtek.');
    $message = CompanyContext::run($a->id, fn () => RoomMessage::query()->whereNotNull('subject')->sole());

    $again = app(EmailSubject::class)->of(Addressee::of($message));

    expect($again)->toBe('Termín pokládky')
        ->and($model->prompts())->toHaveCount(1);
});

it('první zpráva řemeslníka do e-mailové místnosti: tělo nese podpis „jméno, firma“ a žádné oznámení AI', function () {
    FakeModel::swap([shapeSubjectReply('Ozvání k zakázce')]);
    $a = Companies::create('Hájek podlahy');
    $userId = Proposals::namedTradesman($a, 'Jan Hájek');
    $personId = (string) People::run($a, new CreatePerson('Jana Nováková', roles: [PersonRole::Customer]))->data['person_id'];
    People::run($a, new AddPersonIdentifier($personId, 'email', 'jana.novakova@example.cz'));
    $room = (string) CompanyActions::run($a, new OpenPersonRoom($personId))->data['room_id'];

    // Podpis vloží do textu aplikace při psaní (#1975), při odeslání se nepřidává nic.
    $signOff = CompanyContext::run($a->id, fn () => app(FirstContact::class)->signOff($room, $userId));
    CompanyContext::run($a->id, fn () => app(TradesmanMessages::class)->write(Actor::tradesman($a->id, $userId), $room, "Dobrý den, ozývám se.\n\n{$signOff}", 'email', 'key-'.Str::uuid7()));
    Outbound::dispatch('2026-11-03 10:30');
    $sent = app(FakeEmailSender::class)->sent();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->text)->toBe("Dobrý den, ozývám se.\n\nJan Hájek, Hájek podlahy")
        ->and($sent[0]->text)->not->toContain('AI asistent');
});
