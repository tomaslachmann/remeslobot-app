<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\Devices\DevicesTool;
use App\Domain\Assistant\Tools\ProposeDeviceSignOut\ProposeDeviceSignOutTool;
use App\Domain\Proposals\Commands\SignOutDevice\SignOutDeviceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\DeviceInfo;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\Proposals;
use Tests\Support\Signatures\DeviceKey;

/*
 * Zařízení, ze kterého řemeslník píše (#1633, živá zkouška C1): server ho zná z tokenu požadavku a zpráva ho nese
 * (`device_id`, aplikace ho nevidí), takže `list_devices` zařízení tohoto tahu označí pravdivě a `propose_device_sign_out`
 * ho odmítne hned stejným pravidlem jako akce (`current_device`). Šev je HTTP API zprávy a tah s fake modelem.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | píše z telefonu A, má čtyři zařízení | `list_devices` označí A `writing_from_this: true`, ostatní `false`; fakt `writing_from`: A odhlásit navrhnout nejde, odhlásí se sám v Účtu („Odhlásit se“) |
 * | „odhlas ho“ na A | chyba „Nic se nenavrhlo:“, že z něj právě píše, a kde se odhlásí sám; žádná karta |
 * | další tah po odmítnutí | paměť nástrojů nese odmítnutí jako chybu „Nic se nenavrhlo:“, v podkladech žádná čekající věc |
 * | „odhlas ho“ na B | karta s podpisem |
 * | tah bez zařízení (zpráva bez tokenu zařízení) | fakt „nevíš“, žádné označení |
 * | slova napsaná do karty s podpisem zařízení B | další tah označí B |
 * | v jednom tahu zpráva z A a pak odpověď na kartu z B | označí B (naposledy psalo) |
 * | aplikace pošle `device_id` sama v těle | server ho nebere, zařízení je z tokenu; v pohledu aplikace není |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    $worker = $this->scene->workerId;
    // Telefon A a B s klíči a přihlášením, další dva iPhony jen zaregistrované.
    $this->phoneA = DeviceKey::registeredFor($worker);
    $this->phoneB = DeviceKey::registeredFor($worker);
    DeviceKey::registeredFor($worker);
    DeviceKey::registeredFor($worker);
    $token = fn (DeviceKey $key): string => UserContext::run($worker, fn () => app(AccessTokens::class)->issue($worker, new DeviceInfo($key->deviceId, 'ios')));
    $this->tokenA = $token($this->phoneA);
    // Zpráva z aplikace s tokenem `$token`; pak tah, ve kterém Bára přečte zařízení a případně navrhne odhlášení.
    $this->put = fn (string $token, string $text, array $extra = []) => $this->withToken($token)->putJson(
        "/api/companies/{$this->scene->company->id}/conversation/messages/".Str::uuid7(),
        ['text' => $text, ...$extra],
    );
    $this->turn = function (?string $signOut = null): array {
        $model = FakeModel::swap([
            Reply::withToolCall(DevicesTool::NAME, [], id: 'call_devices'),
            ...($signOut === null ? [] : [Reply::withToolCall(ProposeDeviceSignOutTool::NAME, ['device_id' => $signOut], id: 'call_sign_out')]),
            Reply::withText('Hotovo.'),
        ]);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();
        $results = array_map(fn (array $result): array => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model));

        return [json_decode($results[0][0], true)['body'], $results[1] ?? null];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SignOutDeviceCommand::NAME])->get()->all());
});

/** Zařízení ze seznamu, která Bára vidí jako to, ze kterého řemeslník píše. */
function writingDevices(array $listed): array
{
    return array_values(array_map(fn (array $device) => $device['id'], array_filter($listed['devices'], fn (array $device) => ($device['writing_from_this'] ?? null) === true)));
}

it('píše z telefonu A: list_devices označí A, ostatní ne, a řekne, že A odhlásit navrhnout nejde a kde se odhlásí sám', function () {
    ($this->put)($this->tokenA, 'Ztratil jsem telefon, kde všude jsem přihlášený?')->assertOk();

    [$listed] = ($this->turn)();

    expect($listed['count'])->toBe(4)
        ->and($listed['writing_from'])->toBe('Zařízení s writing_from_this: true je to, ze kterého řemeslník právě píše. Takové zařízení odhlásit navrhnout nejde; řemeslník se na něm odhlásí sám v aplikaci, v Účtu tlačítkem „Odhlásit se“ dole na obrazovce.')
        ->and(writingDevices($listed))->toBe([$this->phoneA->deviceId])
        ->and(array_column($listed['devices'], 'writing_from_this'))->toHaveCount(4)->each->toBeBool();
});

it('„odhlas ho“ na zařízení, ze kterého píše: chyba „nic se nenavrhlo“ s tím, kde se odhlásí sám, žádná karta; na jiném zařízení karta s podpisem', function () {
    ($this->put)($this->tokenA, 'Odhlas ten telefon.')->assertOk();
    [, $own] = ($this->turn)($this->phoneA->deviceId);

    ($this->put)($this->tokenA, 'Tak odhlas ten druhý.')->assertOk();
    [, $other] = ($this->turn)($this->phoneB->deviceId);
    $cards = ($this->cards)();

    expect($own)->toBe(['Nic se nenavrhlo: z tohoto zařízení řemeslník právě píše. Takové zařízení odhlásit navrhnout nejde; řemeslník se na něm odhlásí sám v aplikaci, v Účtu tlačítkem „Odhlásit se“ dole na obrazovce.', true])
        ->and($cards)->toHaveCount(1)
        ->and(json_decode($cards[0]->payload, true)['command']['input']['device_id'])->toBe($this->phoneB->deviceId)
        ->and($cards[0]->requires_signature)->toBeTrue()
        ->and($other[0])->toBe(CardInResults::said(json_decode($cards[0]->payload, true)['text']));
});

it('tah, jehož zpráva zařízení nenese: fakt „nevíš“, žádné označení', function () {
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Kde všude jsem přihlášený?']);

    [$listed] = ($this->turn)();

    expect($listed['writing_from'])->toBe(DevicesTool::WRITING_FROM_UNKNOWN)
        ->and(writingDevices($listed))->toBe([])
        ->and($listed['devices'][0])->not->toHaveKey('writing_from_this');
});

it('slova napsaná do karty s podpisem telefonu B: další tah označí B', function () {
    $card = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'text', 'text' => 'Který telefon jsi ztratil?', 'options' => ['iPhone', 'Android']], $this->scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();
    $hash = Proposals::load($this->scene->company, $card)->payload_hash;
    $answer = ['text' => 'Ten starý, odhlas ho.'];

    Proposals::answer($this->scene->company, $this->scene->workerId, $card, $answer, new DeviceSignature($hash, $this->phoneB->sign(ProposalSignature::message($this->scene->company->id, $card, $hash, $answer))));
    Turns::drainEvents();
    [$listed] = ($this->turn)();

    expect(writingDevices($listed))->toBe([$this->phoneB->deviceId]);
});

it('v jednom tahu zpráva z A a pak podepsaná odpověď z B: zařízení tahu je B, to, které psalo naposledy', function () {
    ($this->put)($this->tokenA, 'Ztratil jsem telefon.')->assertOk();
    $card = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'text', 'text' => 'Který telefon jsi ztratil?', 'options' => ['iPhone', 'Android']], $this->scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();
    $hash = Proposals::load($this->scene->company, $card)->payload_hash;
    $answer = ['text' => 'Ten starý.'];

    Proposals::answer($this->scene->company, $this->scene->workerId, $card, $answer, new DeviceSignature($hash, $this->phoneB->sign(ProposalSignature::message($this->scene->company->id, $card, $hash, $answer))));
    Turns::drainEvents();
    [$listed] = ($this->turn)();

    expect(writingDevices($listed))->toBe([$this->phoneB->deviceId]);
});

it('device_id v těle zprávy server nebere: zařízení je z tokenu a v pohledu aplikace není', function () {
    $put = ($this->put)($this->tokenA, 'Ahoj.', ['device_id' => $this->phoneB->deviceId])->assertOk();

    expect(TradesmanTurns::entries($this->scene))->toContain(['text_user', ['text' => 'Ahoj.', 'device_id' => $this->phoneA->deviceId]])
        ->and($put->json())->not->toHaveKey('device_id');
});

it('po odmítnutí zařízení, ze kterého píše: další tah má odmítnutí v paměti jako chybu a žádnou čekající věc', function () {
    ($this->put)($this->tokenA, 'Odhlas tenhle telefon.')->assertOk();
    ($this->turn)($this->phoneA->deviceId);

    ($this->put)($this->tokenA, 'Jo, odhlas ho.')->assertOk();
    $next = FakeModel::swap([Reply::withText('Hotovo.')]);
    TradesmanTurns::run($this->scene);
    Turns::drainEvents();

    expect(ToolMemories::remembered($next->prompts()[0], ProposeDeviceSignOutTool::NAME)['result'])->toBe(ToolMemoryBlock::ERROR.ProposeDeviceSignOutTool::WRITING_FROM_IT)
        ->and(TradesmanTurns::subject(ToolMemories::system($next))['conversation'])->not->toHaveKey('open_proposals')
        ->and(($this->cards)())->toBe([]);
});
