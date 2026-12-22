<?php

use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\Channels\Email\EmailChannel;
use App\Domain\Rooms\Channels\Phone\PhoneChannel;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\ReceivedMessage;
use App\Domain\Rooms\Screening\SenderScreens;
use App\Domain\Rooms\Senders\SenderIdentification;
use App\Domain\Rooms\Senders\SenderKind;
use App\Domain\Users\AccessTokens;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Roles;
use App\Support\Tenancy\UserContext;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Contacts\ManualPrivateMarks;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Users\SignIns;
use Tests\TestCase;

/*
 * Filtr soukromých kontaktů a čísel členů (#237) přes šev příjmu zprávy (`Inbox::receive`)
 * a sdílenou identifikaci odesílatele (`SenderIdentification`, hovory #45).
 */

const SCREENED_NUMBER = '+420602111222';
const SCREENED_BODY = 'Ahoj, tady máma. Přijedeš v neděli na oběd?';

beforeEach(function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
});

/**
 * Člen zaregistrovaný telefonem (ověřená identita) s vlastní firmou.
 *
 * @return array{company: Company, user: string, phone: string}
 */
function screenedOwner(TestCase $test): array
{
    $phone = SignIns::freshPhone();
    $token = SignIns::newUser($test, $phone);

    return [
        'company' => Companies::find((string) $test->withToken($token)->getJson('/api/me')->json('companies.0.id')),
        'user' => (string) app(AccessTokens::class)->userId($token),
        'phone' => $phone,
    ];
}

/** Člen má číslo v kontaktech telefonu; `$private` ho navíc výslovně potvrdí jako soukromé. */
function screenedContact(Company $company, string $user, string $number, bool $private): void
{
    $private ? ManualPrivateMarks::mark($company->id, $user, $number) : ManualPrivateMarks::inContacts($company->id, $user, $number);
}

function screenedSms(Company $company, string $from, ?string $recipient, string $body = SCREENED_BODY): ReceivedMessage
{
    return Rooms::receive($company, new IncomingMessage('sms', 'vonage', (string) Str::uuid7(), $body, senderAddress: $from, recipientUserId: $recipient));
}

/**
 * Otisk všeho, kde by zpráva mohla zanechat stopu.
 *
 * @return array<string, int>
 */
function screenedTraces(Company $company): array
{
    return CompanyContext::run($company->id, fn () => [
        'persons' => DB::table('persons')->count(),
        'person_identifiers' => DB::table('person_identifiers')->count(),
        'rooms' => DB::table('rooms')->count(),
        'room_messages' => DB::table('room_messages')->count(),
        'action_invocations' => DB::table('action_invocations')->count(),
        'domain_events' => DB::table('domain_events')->count(),
    ]);
}

it('zpráva ze soukromého čísla nezanechá místnost, zprávu, člověka, příkaz, událost ani stopu v logu', function (bool $marked) {
    ['company' => $company, 'user' => $user] = screenedOwner($this);
    screenedContact($company, $user, SCREENED_NUMBER, private: $marked);
    $before = screenedTraces($company);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
        $logged[] = $log->message.' '.json_encode($log->context);
    });

    $received = screenedSms($company, '602 111 222', $user);

    expect($received->excludedBy)->toBe('private_contact')
        ->and($received->messageId)->toBeNull()
        ->and($received->roomId)->toBeNull()
        ->and($received->senderPersonId)->toBeNull()
        ->and(screenedTraces($company))->toBe($before)
        ->and(implode("\n", $logged))->not->toContain('602111222')->not->toContain('máma');

    // Žádný uložený vstup příkazu číslo ani text nenese.
    $inputs = CompanyContext::run($company->id, fn () => DB::table('action_invocations')->pluck('input')->implode("\n"));
    expect($inputs)->not->toContain('602111222')->not->toContain('máma');
})->with(['označené řemeslníkem' => true, 'jen v kontaktech telefonu' => false]);

it('číslo z kontaktů, které už patří člověku ve firmě, píše dál do jeho místnosti a na nic se neptá', function (array $roles) {
    ['company' => $company, 'user' => $user] = screenedOwner($this);
    $person = People::create($company, 'Jana Nováková', SCREENED_NUMBER, $roles);
    screenedContact($company, $user, SCREENED_NUMBER, private: false);

    $received = screenedSms($company, SCREENED_NUMBER, $user);

    expect($received->excludedBy)->toBeNull()
        ->and($received->messageId)->not->toBeNull()
        ->and($received->senderPersonId)->toBe($person)
        ->and(CompanyContext::run($company->id, fn () => UserContext::run($user, fn () => DB::table('contact_questions')->count())))->toBe(0);
})->with(['zákazník' => [[PersonRole::Customer]], 'člověk bez role (kontaktní osoba)' => [[]]]);

it('číslo z kontaktů přestane být soukromé, když si ho řemeslník zapíše jako zákazníka', function () {
    ['company' => $company, 'user' => $user] = screenedOwner($this);
    screenedContact($company, $user, SCREENED_NUMBER, private: false);
    expect(screenedSms($company, SCREENED_NUMBER, $user)->excludedBy)->toBe('private_contact');

    $person = People::create($company, 'Karel Malý', SCREENED_NUMBER, [PersonRole::Customer]);

    expect(screenedSms($company, SCREENED_NUMBER, $user)->senderPersonId)->toBe($person);
});

it('soukromý kontakt platí jen pro člena, kterému číslo patří; bez něj a u kolegy se zpráva uloží', function () {
    ['company' => $company, 'user' => $user] = screenedOwner($this);
    $colleague = Companies::user();
    Companies::addMember($company, $colleague, 'member');
    screenedContact($company, $user, SCREENED_NUMBER, private: true);

    $forColleague = screenedSms($company, SCREENED_NUMBER, $colleague->id);
    $withoutRecipient = screenedSms($company, SCREENED_NUMBER, null);
    $forOwner = screenedSms($company, SCREENED_NUMBER, $user);

    expect($forColleague->excludedBy)->toBeNull()
        ->and($forColleague->messageId)->not->toBeNull()
        ->and($withoutRecipient->excludedBy)->toBeNull()
        ->and($withoutRecipient->roomId)->toBe($forColleague->roomId)
        // Odesílatel je mezitím zákazník: vlastník dostane jednorázovou otázku a do odpovědi je „nevím“ (#236).
        ->and($forOwner->excludedBy)->toBeNull()
        ->and(CompanyContext::run($company->id, fn () => UserContext::run($user, fn () => DB::table('contact_questions')->count())))->toBe(1);
});

it('soukromý kontakt jiné firmy téhož člena zprávu nezastaví', function () {
    ['company' => $company, 'user' => $user] = screenedOwner($this);
    $other = Companies::create('Novák instalace');
    $member = new User;
    $member->id = $user;
    Companies::addMember($other, $member);
    screenedContact($company, $user, SCREENED_NUMBER, private: true);

    expect(screenedSms($other, SCREENED_NUMBER, $user)->excludedBy)->toBeNull()
        ->and(screenedSms($company, SCREENED_NUMBER, $user)->excludedBy)->toBe('private_contact');
});

it('číslo člena firmy se nezaloží jako zákazník a zpráva se neuloží', function () {
    ['company' => $company, 'phone' => $phone] = screenedOwner($this);
    $before = screenedTraces($company);

    $received = screenedSms($company, $phone, null, 'Zkouška, píšu si na firemní číslo.');

    expect($received->excludedBy)->toBe('team_member')
        ->and($received->messageId)->toBeNull()
        ->and(screenedTraces($company))->toBe($before);
});

it('číslo člena jiné firmy je ve firmě běžný odesílatel', function () {
    ['phone' => $phone] = screenedOwner($this);
    $other = Companies::create('Novák instalace');

    $received = screenedSms($other, $phone, null);

    expect($received->excludedBy)->toBeNull()
        ->and(People::load($other, (string) $received->senderPersonId)['roles'])->toBe(['customer']);
});

it('číslo pozvaného, který členství ještě nepřijal, filtr členů nezastaví', function () {
    ['user' => $user, 'phone' => $phone] = screenedOwner($this);
    $other = Companies::create('Novák instalace');
    People::run($other, new AddMember($user, 'member'));

    expect(screenedSms($other, $phone, null)->excludedBy)->toBeNull();
});

it('filtr platí i pro hovor přes sdílenou identifikaci odesílatele', function () {
    ['company' => $company, 'user' => $user, 'phone' => $phone] = screenedOwner($this);
    screenedContact($company, $user, SCREENED_NUMBER, private: true);
    $customer = People::create($company, 'Jan Novák', '+420 777 123 456', [PersonRole::Customer]);
    $senders = app(SenderIdentification::class);

    $private = $senders->identify($company->id, new PhoneChannel, '602 111 222', $user);
    $member = $senders->identify($company->id, new PhoneChannel, $phone, $user);
    $known = $senders->identify($company->id, new PhoneChannel, '777 123 456', $user);

    expect([$private->kind, $private->excludedBy, $private->identifier])->toBe([SenderKind::Excluded, 'private_contact', null])
        ->and([$member->kind, $member->excludedBy])->toBe([SenderKind::Excluded, 'team_member'])
        ->and([$known->kind, $known->personId])->toBe([SenderKind::Known, $customer]);
});

it('když rozlišení kontaktu spadne, výjimka ani její zápis do logu nenese číslo ani text', function () {
    ['company' => $company, 'user' => $user] = screenedOwner($this);
    screenedContact($company, $user, SCREENED_NUMBER, private: true);
    $before = screenedTraces($company);
    config(['contacts.master_secret' => '']);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
        $logged[] = $log->message.' '.implode(' ', array_map(fn (mixed $value) => $value instanceof Throwable ? (string) $value : json_encode($value), $log->context));
    });

    $thrown = null;
    try {
        screenedSms($company, '602 111 222', $user);
    } catch (LogicException $exception) {
        $thrown = $exception;
        // Tak ji zapíše obsluha výjimek: zpráva a celá stopa včetně předchozích výjimek.
        report($exception);
    }

    // Stopu bez argumentů volání drží `zend.exception_ignore_args` (apps/api/Dockerfile); bez něj
    // by `(string)` výjimky číslo nesl jako argument `resolve()` a `hash()`.
    $seen = (string) $thrown.json_encode($thrown?->getTrace()).implode("\n", $logged);
    expect($thrown)->not->toBeNull()
        ->and($logged)->not->toBe([])
        ->and($seen)->toContain('ContactClassifier')
        ->not->toContain('602111222')->not->toContain('602 111 222')->not->toContain('máma')
        ->and(screenedTraces($company))->toBe($before);
});

it('e-mailová adresa odesílatele soukromým kontaktem není a s členem, kterému zpráva patří, nespadne', function () {
    ['company' => $company, 'user' => $user] = screenedOwner($this);

    $sender = app(SenderIdentification::class)->identify($company->id, new EmailChannel, 'Jana.Novakova@example.com', $user);

    expect([$sender->kind, $sender->excludedBy])->toBe([SenderKind::New, null]);
});

it('oba filtry jsou v registru a čísla členů čte jen úzká funkce SECURITY DEFINER', function () {
    ['company' => $company, 'user' => $user, 'phone' => $phone] = screenedOwner($this);
    $function = 'public.find_member_id_by_phone(text)';
    $lookup = fn (string $number) => Membership::userIdByPhone($number);
    $definition = DB::selectOne('select pg_get_function_result(p.oid) as result, p.prosecdef, p.proconfig::text as config from pg_proc p where p.oid = ?::regprocedure', [$function]);

    expect(app(SenderScreens::class)->names())->toEqualCanonicalizing(['team_member', 'private_contact'])
        ->and([$definition->result, $definition->prosecdef, $definition->config])->toBe(['uuid', true, '{"search_path=pg_catalog, pg_temp"}'])
        ->and(DB::scalar("select has_function_privilege('public', ?, 'execute')", [$function]))->toBeFalse()
        ->and(DB::scalar("select has_function_privilege(?, ?, 'execute')", [Roles::APP, $function]))->toBeTrue()
        // Bez kontextu firmy funkce nenajde nikoho, v kontextu jen aktivního člena té firmy.
        ->and($lookup($phone))->toBeNull()
        ->and(CompanyContext::run($company->id, fn () => $lookup($phone)))->toBe($user)
        ->and(CompanyContext::run($company->id, fn () => $lookup(SCREENED_NUMBER)))->toBeNull()
        // Samotná tabulka identit zůstává v kontextu firmy nečitelná.
        ->and(CompanyContext::run($company->id, fn () => DB::table('user_identities')->count()))->toBe(0);
});
