<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Assistant\Tools\Devices\DevicesTool;
use App\Domain\Assistant\Tools\ProposeDeviceSignOut\ProposeDeviceSignOutTool;
use App\Domain\Proposals\Commands\SignOutDevice\SignOutDeviceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Execution\FailedSteps;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Users\Actions\RegisterSigningKey;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;

/*
 * Odhlášení ztraceného telefonu přes Báru (#1633, story #82 UC-5) šev tahu s fake modelem: Bára přečte zařízení
 * `list_devices`, vybere ze seznamu a `propose_device_sign_out` založí kartu s podpisem nad stejnou akcí jako odhlášení
 * z Účtu (`SignOutOtherDevice`, #515). Které zařízení řemeslník myslí a že se při víc shodách zeptá, je porozumění modelu
 * a měří ho eval (TODO(#1638)); samotnou akci a podpis z Účtu ověřuje `DevicesApiTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „ztratil jsem starý iPhone“ | seznam zařízení s platformou a časy, počtem a faktem, že Bára neví, ze kterého píše; karta s podpisem „Odhlásit zařízení iPhone (přihlášené …, s rokem)?“; do souhlasu se nic nezmění, ani s povolenou oblastí |
 * | řemeslník kartu schválí s podpisem tohoto telefonu | ztracené zařízení zmizí i s přihlášením a klíčem, karta schválená (ne stažená), krok v deníku |
 * | souhlas bez podpisu | nic se nezmění |
 * | kartu chce schválit jiný člen firmy (i s podpisem svého zařízení) | kartu nevidí, nic se nezmění |
 * | souhlas podepsaný právě odhlašovaným zařízením | nic se nezmění, karta neprojde (`current_device`) |
 * | už odhlášené (nebo cizí) zařízení | chyba „Nic se nenavrhlo:“, že mezi jeho zařízeními není, žádná karta |
 * | jediné zařízení řemeslníka | chyba „Nic se nenavrhlo:“ s tím, kde se odhlásí sám, žádná karta |
 * | zařízení mezi kartou a souhlasem odhlášené jinou cestou (z Účtu, vypršením) | systém kartu stáhne (fakt `device_signed_out` u výsledku karty), v rozhovoru jen výsledek karty bez tahu, souhlas už nejde |
 * | zařízení zmizí, než stažení doběhne (souběh se souhlasem) | po souhlasu karta schválená, bez důvodu neprovedení |
 * | na zařízení se mezi kartou a souhlasem přihlásí znovu | zůstane přihlášené, karta neprojde s důvodem pro Báru (`signed_in_again`), nová karta nese nové přihlášení |
 * | totéž zařízení podruhé | druhá karta nevznikne, čeká první; jiné zařízení dá vlastní kartu |
 * | vstup karty s jiným přihlášením nebo platformou, než zařízení má | příkaz ho nepřijme |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    $worker = $this->scene->workerId;
    // Telefon, ze kterého řemeslník píše a podepisuje, a starý iPhone přihlášený 2. 11. 2026 v 9:30 pražského času.
    $this->phone = DeviceKey::registeredFor($worker);
    $this->lost = DeviceKey::registeredFor($worker);
    DB::connection(Connections::OWNER)->table('devices')->where('id', $this->lost->deviceId)->update(['created_at' => '2026-11-02 08:30:05+00']);
    // Řemeslník napíše větu, Bára přečte zařízení a navrhne odhlásit `$deviceId`; vrátí výsledky nástrojů [text, chyba].
    $this->signOut = function (string $deviceId, string $said = 'Ztratil jsem starý iPhone, odhlas ho.'): array {
        $model = TradesmanTurns::ask($this->scene, $said, [
            Reply::withToolCall(DevicesTool::NAME, [], id: 'call_devices'),
            Reply::withToolCall(ProposeDeviceSignOutTool::NAME, ['device_id' => $deviceId], id: 'call_sign_out'),
            Reply::withText('Potvrď mi to ještě v telefonu.'),
        ]);
        Turns::drainEvents();

        return array_map(fn (array $result): array => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model));
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SignOutDeviceCommand::NAME])
        ->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'signed' => $card->requires_signature, 'payload' => json_decode($card->payload, true), 'hash' => $card->payload_hash])->all());
    // Řemeslník čekající kartu schválí klíčem zařízení `$key`, nebo bez podpisu.
    $this->approve = function (?DeviceKey $key): void {
        $card = array_values(array_filter(($this->cards)(), fn (array $card) => $card['outcome'] === null))[0];
        $signature = $key?->sign(ProposalSignature::message($this->scene->company->id, $card['id'], $card['hash'], ['decision' => 'approve']));
        Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => 'approve'], $signature === null ? null : new DeviceSignature($card['hash'], $signature));
        Turns::drainEvents();
    };
    $this->devices = fn (): array => UserContext::run($worker, fn () => DB::table('devices')->where('user_id', $worker)->orderBy('id')->pluck('id')->all());
});

afterEach(fn () => Turns::repairInserts());

it('starý iPhone: Bára vidí zařízení s časy, karta s podpisem; do souhlasu se nic nezmění, ani s povolenou oblastí', function (bool $granted) {
    GrantedAreas::install($granted);
    $before = ($this->devices)();

    [$listed, $proposed] = ($this->signOut)($this->lost->deviceId);
    [$card] = ($this->cards)();

    expect($listed[1])->toBeFalse()
        ->and(json_decode($listed[0], true)['body'])->toMatchArray(['count' => 2, 'writing_from' => 'Ze kterého z těchto zařízení řemeslník právě píše, nevíš; nepoznáš to ani z času přihlášení nebo posledního použití.'])
        ->and(json_decode($listed[0], true)['body']['devices'])->toContain(['id' => $this->lost->deviceId, 'platform' => 'iPhone', 'signed_in' => 'pondělí 2. 11. 2026, 9:30', 'last_used' => null])
        ->and($card['payload']['text'])->toBe('Odhlásit zařízení iPhone (přihlášené pondělí 2. 11. 2026, 9:30)? Přestane na něm platit přihlášení i potvrzování, dokud se na něm znovu nepřihlásíš.')
        ->and($proposed)->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['signed'])->toBeTrue()
        ->and($card['payload']['command']['input'])->toEqual(['device_id' => $this->lost->deviceId, 'signed_in_at' => '2026-11-02T08:30:05Z', 'platform' => 'ios'])
        ->and(($this->devices)())->toBe($before);
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('po souhlasu s podpisem tohoto telefonu je ztracené zařízení odhlášené a krok je v deníku', function () {
    ($this->signOut)($this->lost->deviceId);

    ($this->approve)($this->phone);
    $card = ($this->cards)()[0];

    expect(($this->devices)())->toBe([$this->phone->deviceId])
        ->and($card['outcome'])->toBe(SettlementOutcome::Approved->value)
        ->and(Proposals::load($this->scene->company, $card['id'])->withdrawal)->toBeNull()
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('assistant_steps')->where('proposal_id', $card['id'])->whereNotNull('result')->exists()))->toBeTrue();
});

it('souhlas bez podpisu nic neodhlásí', function () {
    $before = ($this->devices)();
    ($this->signOut)($this->lost->deviceId);

    ($this->approve)(null);

    expect(($this->devices)())->toBe($before);
});

it('souhlas podepsaný právě odhlašovaným zařízením nic neodhlásí, karta neprojde', function () {
    $before = ($this->devices)();
    ($this->signOut)($this->lost->deviceId);

    ($this->approve)($this->lost);

    expect(($this->devices)())->toBe($before)
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Failed->value)
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('assistant_steps')->where('proposal_id', ($this->cards)()[0]['id'])->whereNotNull('result')->value('result')))
        ->json()->toEqual(['reason' => 'Tohle zařízení se odhlašuje obyčejným odhlášením.', 'outcome' => 'rejected']);
});

it('už odhlášené i cizí zařízení: chyba „nic se nenavrhlo“ pro Báru, žádná karta', function () {
    $this->lost->revoke($this->scene->workerId);
    BlindFake::knows($this->lost->deviceId, 'odhlášené zařízení už seznam nevrací, Bára má jeho id z dřívějška');
    $foreign = DeviceKey::registeredFor(Companies::user()->id);
    BlindFake::knows($foreign->deviceId, 'zařízení jiného uživatele Bára nevidí, test ověřuje, že ho nejde navrhnout');

    $signedOut = ($this->signOut)($this->lost->deviceId)[1];
    $other = ($this->signOut)($foreign->deviceId)[1];

    expect([$signedOut, $other])->each->toBe([ProposeDeviceSignOutTool::NOT_AMONG_DEVICES, true])
        ->and(($this->cards)())->toBe([]);
});

it('jediné zařízení řemeslníka: chyba „nic se nenavrhlo“ s tím, kde se odhlásí sám, žádná karta', function () {
    $this->lost->revoke($this->scene->workerId);

    expect(($this->signOut)($this->phone->deviceId)[1])->toBe([ProposeDeviceSignOutTool::ONLY_DEVICE, true])
        ->and(($this->cards)())->toBe([]);
});

it('nové přihlášení na zařízení mezi kartou a souhlasem: zůstane přihlášené, karta neprojde s důvodem, nová karta nese nové přihlášení', function () {
    $before = ($this->devices)();
    ($this->signOut)($this->lost->deviceId);
    DB::connection(Connections::OWNER)->table('devices')->where('id', $this->lost->deviceId)->update(['created_at' => '2026-12-19 10:00:00+00']);

    ($this->approve)($this->phone);
    [$failed] = ($this->cards)();
    // Důvod jde k Báře stávající cestou výsledků karet (FailedSteps, `failure_reason` u výsledku karty v dalším tahu).
    $reason = CompanyContext::run($this->scene->company->id, fn () => app(FailedSteps::class)->reasons([$failed['id']]));
    ($this->signOut)($this->lost->deviceId, 'Tak ho odhlas znovu.');

    expect(($this->devices)())->toBe($before)
        ->and($failed['outcome'])->toBe(SettlementOutcome::Failed->value)
        ->and($reason)->toBe([$failed['id'] => ['failure_reason' => 'Na zařízení se mezitím někdo znovu přihlásil, takže zůstalo přihlášené.']])
        ->and(array_map(fn (array $card) => [$card['payload']['command']['input']['signed_in_at'], $card['outcome']], ($this->cards)()))
        ->toBe([['2026-11-02T08:30:05Z', SettlementOutcome::Failed->value], ['2026-12-19T10:00:00Z', null]]);
});

it('zařízení odhlášené mezi kartou a souhlasem jinou cestou: systém kartu stáhne, Bára dostane výsledek karty s faktem odhlášení bez tahu', function () {
    app(Actions::class)->run(Actor::user($this->scene->workerId), new RegisterSigningKey($android = (string) Str::uuid7(), 'android', null, DeviceKey::generate()->public));
    ($this->signOut)($this->lost->deviceId);
    ($this->signOut)($android, 'A odhlas i ten Android.');
    // Karty podle zařízení: obě vznikly ve stejném okamžiku testu, pořadí podle vzniku není jisté.
    $byDevice = fn (): array => array_column(array_map(fn (array $card) => [...$card, 'device' => $card['payload']['command']['input']['device_id']], ($this->cards)()), null, 'device');
    $card = $byDevice()[$this->lost->deviceId];
    // Karta jiného příkazu, jehož vstup náhodou nese totéž zařízení, se stahovat nemá.
    Proposals::registerTestModules();
    $foreign = Proposals::approval($this->scene->company, Proposals::room($this->scene->company));
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $foreign)->update(['payload' => json_encode(['text' => 'Jiná karta?', 'command' => ['type' => 'test_command', 'input' => ['device_id' => $this->lost->deviceId]]], JSON_THROW_ON_ERROR)]);
    $before = TradesmanTurns::entries($this->scene);

    // Odhlášení z Účtu, obyčejné odhlášení i vypršení tokenu mažou zařízení stejnou akcí (SignOutDevice).
    $this->lost->revoke($this->scene->workerId);
    Turns::drainEvents();
    $outcome = CompanyContext::run($this->scene->company->id, fn () => app(CardOutcomes::class)->of([$card['id'] => Proposals::load($this->scene->company, $card['id'])])[$card['id']] ?? []);

    // Karta jiného zařízení čeká dál.
    expect(array_map(fn (array $card) => $card['outcome'], $byDevice()))->toEqual([$this->lost->deviceId => SettlementOutcome::Withdrawn->value, $android => null])
        ->and(Proposals::load($this->scene->company, $foreign)->withdrawal)->toBeNull()
        ->and(Proposals::load($this->scene->company, $card['id'])->withdrawal)->toEqual(['for' => strtolower($this->scene->workerId), 'facts' => [], 'reason' => 'device_signed_out'])
        ->and($outcome['device_signed_out'] ?? null)->toBeTrue()
        ->and(TradesmanTurns::entries($this->scene))->toBe([...$before, ['proposal_outcome', []]])
        ->and(Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => 'approve'])->reason)->not->toBeNull();
});

it('zařízení zmizí, než stažení karty doběhne: po souhlasu karta schválená, bez důvodu neprovedení', function () {
    ($this->signOut)($this->lost->deviceId);
    // Souběh: zařízení je pryč, ale stažení karty ještě nedoběhlo (smazání mimo akci odhlášení nic nevyvolá).
    DB::connection(Connections::OWNER)->table('devices')->where('id', $this->lost->deviceId)->delete();

    ($this->approve)($this->phone);
    [$card] = ($this->cards)();

    expect($card['outcome'])->toBe(SettlementOutcome::Approved->value)
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(FailedSteps::class)->reasons([$card['id']])))->toBe([])
        ->and(($this->devices)())->toBe([$this->phone->deviceId]);
});

it('kartu odhlášení zařízení jiný člen firmy neschválí ani s podpisem svého zařízení', function () {
    $before = ($this->devices)();
    ($this->signOut)($this->lost->deviceId);
    [$card] = ($this->cards)();
    $member = Proposals::tradesman($this->scene->company);
    $signature = DeviceKey::registeredFor($member)->sign(ProposalSignature::message($this->scene->company->id, $card['id'], $card['hash'], ['decision' => 'approve']));

    expect(fn () => Proposals::answer($this->scene->company, $member, $card['id'], ['decision' => 'approve'], new DeviceSignature($card['hash'], $signature)))
        ->toThrow(ModelNotFoundException::class);
    Turns::drainEvents();
    expect(($this->devices)())->toBe($before)
        ->and(($this->cards)()[0]['outcome'])->toBeNull();
});

it('totéž zařízení podruhé kartu nezdvojí; druhé zařízení dá vlastní kartu', function () {
    app(Actions::class)->run(Actor::user($this->scene->workerId), new RegisterSigningKey($android = (string) Str::uuid7(), 'android', null, DeviceKey::generate()->public));

    ($this->signOut)($this->lost->deviceId);
    ($this->signOut)($this->lost->deviceId, 'Odhlas ten starý iPhone.');
    [, $second] = ($this->signOut)($android, 'A odhlas i ten Android.');

    expect(array_map(fn (array $card) => [$card['payload']['command']['input']['device_id'], $card['outcome']], ($this->cards)()))->toBe([[$this->lost->deviceId, null], [$android, null]])
        ->and($second[0])->toContain('„Odhlásit zařízení Android (přihlášené ');
});

it('kartu se zařízením, které se mezitím přihlásilo znovu nebo má jinou platformu, příkaz nepřijme', function (array $change) {
    $input = [...SignOutDeviceCommand::input(['id' => $this->lost->deviceId, 'platform' => 'ios', 'signed_in_at' => '2026-11-02T08:30:05Z']), ...$change];

    expect(fn () => CompanyContext::run($this->scene->company->id, fn () => app(SignOutDeviceCommand::class)->validate($input, new SubjectRef(ConversationSubject::NAME, $this->scene->workerId))))
        ->toThrow(Rejection::class, 'Takové přihlášené zařízení řemeslník nemá');
})->with(['nové přihlášení' => [['signed_in_at' => '2026-12-19T10:00:00Z']], 'jiná platforma' => [['platform' => 'android']]]);
