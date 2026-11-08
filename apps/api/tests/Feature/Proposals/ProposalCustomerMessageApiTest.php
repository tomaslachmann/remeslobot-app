<?php

use App\Domain\Company\Company;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rooms\MoveRoomMessages;

/*
 * Šev 1 (#645): karta předání řekne, kdo a co chtěl. Otevřené předání nese člověka a text jeho
 * poslední zprávy z rozsahu vstupů; `payload` zůstává, jak byl uložen.
 */

const HANDOFF_CUSTOMER_PHONE = '+420731000111';

beforeEach(function () {
    $this->travelTo('2026-11-09 08:15:00');
    ['token' => $this->token, 'company' => $companyId, 'user' => $this->owner] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
});

/**
 * Předání do subjektu s koncem rozsahu `$lastInput`; vrátí obsah návrhu.
 *
 * @return array<string, mixed>
 */
function raiseHandoff(mixed $test, string $subject, string $lastInput, ?string $afterInput = null, string $subjectType = 'room'): array
{
    $payload = ['kind' => 'handoff', 'reason' => 'retries_exhausted', 'after_input_id' => $afterInput, 'last_input_id' => $lastInput, 'pending_tools' => [], 'customer_notified' => true];
    // Výpis řadí podle času vzniku; čas v testu stojí.
    $test->travel(1)->seconds();
    Proposals::raise($test->company, 'question', $payload, $subject, subjectType: $subjectType);

    return $payload;
}

/**
 * Výpis návrhů tak, jak ho čte telefon; ověří ho proti kontraktu.
 *
 * @return TestResponse<Response>
 */
function listedHandoffs(mixed $test): TestResponse
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    return $list;
}

/**
 * Zpráva tak, jak ji ukáže historie místnosti (`GET …/rooms/{room}/messages`).
 *
 * @return array<string, mixed>
 */
function handoffHistoryMessage(mixed $test, string $roomId, string $messageId): array
{
    $messages = $test->withToken($test->token)->getJson("/api/companies/{$test->company->id}/rooms/{$roomId}/messages")->assertOk()->json('messages');

    return collect($messages)->firstWhere('id', $messageId) ?? throw new LogicException("Zpráva {$messageId} v historii místnosti není.");
}

/** Zákazník se jménem, který napsal SMS. */
function handoffCustomer(Company $company, string $name = 'Jana Horáková'): string
{
    return People::create($company, $name, HANDOFF_CUSTOMER_PHONE);
}

it('předání řekne, kdo a co chtěl, a obsah návrhu se nemění', function () {
    handoffCustomer($this->company);
    $input = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Kape mi baterie v koupelně, kdy byste mohl?');
    $payload = raiseHandoff($this, (string) $input->roomId, $input->messageId);

    $proposal = listedHandoffs($this)->json('proposals.0');

    expect($proposal['customer_message'])->toMatchArray(['customer' => 'Jana Horáková', 'text' => 'Kape mi baterie v koupelně, kdy byste mohl?', 'truncated' => false])
        ->and($proposal['payload'])->toEqualCanonicalizing($payload);
});

it('zpráva nese kanál a okamžik přijetí stejně jako v historii místnosti (#674)', function () {
    handoffCustomer($this->company);
    $input = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Kape mi baterie.');
    raiseHandoff($this, (string) $input->roomId, $input->messageId);

    $message = listedHandoffs($this)->json('proposals.0.customer_message');
    $history = handoffHistoryMessage($this, (string) $input->roomId, $input->messageId);

    expect(array_keys($message))->toBe(['customer', 'text', 'truncated', 'channel', 'received_at'])
        ->and($message['channel'])->toBe('sms')->toBe($history['channel'])
        ->and($message['received_at'])->toBe($history['created_at'])
        ->and($message['received_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/');
});

it('přesunutá zpráva drží svůj okamžik přijetí', function () {
    $input = Rooms::hiddenCall($this->company, 'call-1', 'Vzkaz: ozvěte se.');
    raiseHandoff($this, (string) $input->roomId, $input->messageId);
    $before = listedHandoffs($this)->json('proposals.0.customer_message.received_at');
    $person = handoffCustomer($this->company);
    $target = (string) CompanyActions::run($this->company, new AssignRoom((string) $input->roomId, $person))->data['room_id'];

    expect(listedHandoffs($this)->json('proposals.0.customer_message'))->toMatchArray(['channel' => 'phone', 'received_at' => $before])
        ->and(handoffHistoryMessage($this, $target, $input->messageId)['created_at'])->toBe($before);
});

it('nese i krátké jméno, když ho člověk má', function () {
    $person = handoffCustomer($this->company);
    People::run($this->company, new RecordPersonNameForms($person, ['short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou']));
    $input = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE);
    raiseHandoff($this, (string) $input->roomId, $input->messageId);

    expect(listedHandoffs($this)->json('proposals.0.customer_message.customer_short'))->toBe('Horáková');
});

it('text je poslední zpráva z rozsahu vstupů, ne pozdější ani dřívější', function () {
    handoffCustomer($this->company);
    $before = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Dřív vyřízená věc.');
    Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'První v rozsahu.');
    $last = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Poslední v rozsahu.');
    Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Až po tahu.');
    raiseHandoff($this, (string) $last->roomId, $last->messageId, $before->messageId);

    expect(listedHandoffs($this)->json('proposals.0.customer_message.text'))->toBe('Poslední v rozsahu.');
});

it('místnost bez člověka: text ano, jméno null', function () {
    $input = Rooms::hiddenCall($this->company, 'call-1', 'Vzkaz: ozvěte se.');
    raiseHandoff($this, (string) $input->roomId, $input->messageId);

    expect(listedHandoffs($this)->json('proposals.0.customer_message'))->toMatchArray(['customer' => null, 'text' => 'Vzkaz: ozvěte se.', 'truncated' => false, 'channel' => 'phone']);
});

it('člověk bez jména: text ano, jméno null', function () {
    $input = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Kape mi baterie.');
    raiseHandoff($this, (string) $input->roomId, $input->messageId);

    expect(listedHandoffs($this)->json('proposals.0.customer_message.customer'))->toBeNull();
});

it('za zákazníka píše kontaktní osoba: jméno je zákazníka, text je její', function () {
    $customer = handoffCustomer($this->company);
    People::create($this->company, 'Petr Horák', '+420731000222');
    $input = Rooms::sms($this->company, '+420731000222', 'Píšu za manželku.', roomPersonId: $customer);
    raiseHandoff($this, (string) $input->roomId, $input->messageId);

    expect(listedHandoffs($this)->json('proposals.0.customer_message'))->toMatchArray(['customer' => 'Jana Horáková', 'text' => 'Píšu za manželku.', 'truncated' => false]);
});

it('po přiřazení místnosti člověku předání ukáže jeho jméno i přesunutou zprávu', function () {
    $input = Rooms::hiddenCall($this->company, 'call-1', 'Vzkaz: ozvěte se.');
    raiseHandoff($this, (string) $input->roomId, $input->messageId);
    $person = handoffCustomer($this->company);
    expect(CompanyActions::run($this->company, new AssignRoom((string) $input->roomId, $person))->ok())->toBeTrue();

    expect(listedHandoffs($this)->json('proposals.0.customer_message.customer'))->toBe('Jana Horáková')
        ->and(listedHandoffs($this)->json('proposals.0.customer_message.text'))->toBe('Vzkaz: ozvěte se.');
});

it('zpráva do už přiřazené místnosti patří i předání z místnosti člověka', function () {
    $person = handoffCustomer($this->company);
    $hidden = Rooms::hiddenCall($this->company, 'call-1', 'První vzkaz.');
    $target = (string) CompanyActions::run($this->company, new AssignRoom((string) $hidden->roomId, $person))->data['room_id'];
    $next = Rooms::hiddenCall($this->company, 'call-1', 'Druhý vzkaz.');
    raiseHandoff($this, $target, $next->messageId);

    expect(listedHandoffs($this)->json('proposals.0.customer_message'))->toMatchArray(['customer' => 'Jana Horáková', 'text' => 'Druhý vzkaz.', 'truncated' => false]);
});

it('přesunutá zpráva kontaktní osoby nese člověka místnosti, kde je teď', function () {
    $jana = handoffCustomer($this->company);
    People::create($this->company, 'Petr Horák', '+420731000222');
    People::create($this->company, 'Eva Malá', '+420731000333');
    $input = Rooms::sms($this->company, '+420731000222', 'Píšu za manželku.', roomPersonId: $jana);
    $target = (string) Rooms::sms($this->company, '+420731000333', 'Dobrý den.')->roomId;
    raiseHandoff($this, (string) $input->roomId, $input->messageId);
    CompanyActions::run($this->company, new MoveRoomMessages((string) $input->roomId, $target));

    expect(listedHandoffs($this)->json('proposals.0.customer_message.customer'))->toBe('Eva Malá');
});

it('místnost bez člověka: záloha je autor zprávy', function () {
    handoffCustomer($this->company);
    $input = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Kape mi baterie.');
    $hidden = (string) Rooms::hiddenCall($this->company, 'call-1')->roomId;
    raiseHandoff($this, (string) $input->roomId, $input->messageId);
    CompanyActions::run($this->company, new MoveRoomMessages((string) $input->roomId, $hidden));

    expect(listedHandoffs($this)->json('proposals.0.customer_message.customer'))->toBe('Jana Horáková');
});

it('smazaný vstup v návrhu chybí, výpis nespadne a ostatní návrhy se ukážou', function () {
    $input = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Kape mi baterie.');
    raiseHandoff($this, (string) $input->roomId, (string) Str::uuid7());
    raiseHandoff($this, (string) $input->roomId, $input->messageId);

    $list = listedHandoffs($this);

    expect($list->json('proposals.0'))->not->toHaveKey('customer_message')
        ->and($list->json('proposals.1.customer_message.text'))->toBe('Kape mi baterie.');
});

it('firma nevidí zprávu cizí firmy ani s jejím ID v obsahu návrhu', function () {
    $foreign = Companies::create('Novák instalace');
    People::create($foreign, 'Tajný Zákazník', HANDOFF_CUSTOMER_PHONE);
    $secret = Rooms::sms($foreign, HANDOFF_CUSTOMER_PHONE, 'Tajná zpráva.');
    $room = (string) Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Moje.')->roomId;
    raiseHandoff($this, $room, $secret->messageId);

    $list = listedHandoffs($this);

    expect($list->json('proposals.0'))->not->toHaveKey('customer_message')
        ->and($list->content())->not->toContain('Tajná zpráva')->not->toContain('Tajný Zákazník')
        ->not->toContain(Rooms::message($foreign, $secret->messageId)->created_at?->toIso8601ZuluString('microsecond') ?? 'chybí čas')
        // Čtení samo stojí na RLS, kontrola subjektu návrhu by cizí zprávu schovala i bez ní.
        ->and(CompanyContext::run($this->company->id, fn () => app(CustomerMessages::class)->ofIds([$secret->messageId])))->toBe([]);
});

it('zpráva z jiné místnosti téže firmy se k předání nepřipojí', function () {
    People::create($this->company, 'Jiný Zákazník', '+420731000222');
    $other = Rooms::sms($this->company, '+420731000222', 'Cizí věc.');
    $room = (string) Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Moje.')->roomId;
    raiseHandoff($this, $room, $other->messageId);

    $list = listedHandoffs($this);

    expect($list->json('proposals.0'))->not->toHaveKey('customer_message')
        ->and($list->content())->not->toContain('Cizí věc');
});

it('předání v rozhovoru zákazníka nemá ani se zprávou zákazníka v obsahu', function () {
    $input = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Kape mi baterie.');
    raiseHandoff($this, $this->owner->id, $input->messageId, subjectType: 'conversation');

    expect(listedHandoffs($this)->json('proposals.0'))->toHaveKey('payload')->not->toHaveKey('customer_message');
});

it('odchozí zpráva není to, co zákazník chtěl', function () {
    $input = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Kape mi baterie.');
    $reply = $this->withToken($this->token)
        ->postJson("/api/companies/{$this->company->id}/rooms/{$input->roomId}/messages", ['text' => 'Přijedu v sobotu.'], IdempotencyKey::header())
        ->assertCreated();
    raiseHandoff($this, (string) $input->roomId, $reply->json('id'));

    expect(listedHandoffs($this)->json('proposals.0'))->not->toHaveKey('customer_message');
});

it('ID vstupu velkými písmeny najde stejnou zprávu', function () {
    $input = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Kape mi baterie.');
    raiseHandoff($this, (string) $input->roomId, strtoupper($input->messageId));

    expect(listedHandoffs($this)->json('proposals.0.customer_message.text'))->toBe('Kape mi baterie.');
});

it('návrh, který na zprávu neodkazuje, pole nemá, i když ho má jiný návrh ve výpisu', function () {
    $input = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'Kape mi baterie.');
    Proposals::raise($this->company, 'notice', ['text' => 'Novák zaplatil.'], (string) $input->roomId);
    $this->travel(1)->seconds();
    Proposals::question($this->company, (string) $input->roomId);
    raiseHandoff($this, (string) $input->roomId, $input->messageId);

    $list = listedHandoffs($this);

    expect($list->json('proposals.0'))->not->toHaveKey('customer_message')
        ->and($list->json('proposals.1'))->not->toHaveKey('customer_message')
        ->and($list->json('proposals.2'))->toHaveKey('customer_message');
});

it('dlouhá zpráva se zkrátí podle znaků a neroztrhne písmeno ani emoji', function (string $body, string $text, bool $truncated) {
    $input = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, $body);
    raiseHandoff($this, (string) $input->roomId, $input->messageId);

    $message = listedHandoffs($this)->json('proposals.0.customer_message');

    expect($message['text'])->toBe($text)->and($message['truncated'])->toBe($truncated);
})->with([
    'přesně na mez' => [str_repeat('ž', CustomerMessages::MAX_LENGTH), str_repeat('ž', CustomerMessages::MAX_LENGTH), false],
    'o znak delší' => [str_repeat('ž', CustomerMessages::MAX_LENGTH + 1), str_repeat('ž', CustomerMessages::MAX_LENGTH), true],
    'rozložené písmeno na mezi' => [str_repeat('a', CustomerMessages::MAX_LENGTH - 1)."c\u{030C}x", str_repeat('a', CustomerMessages::MAX_LENGTH - 1)."c\u{030C}", true],
    'složené emoji na mezi' => [str_repeat('a', CustomerMessages::MAX_LENGTH - 1).'👨‍👩‍👧x', str_repeat('a', CustomerMessages::MAX_LENGTH - 1).'👨‍👩‍👧', true],
]);

it('znak s neomezeně kombinujícími značkami má tvrdý strop', function () {
    $input = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, 'a'.str_repeat("\u{030C}", 100000));
    raiseHandoff($this, (string) $input->roomId, $input->messageId);

    $message = listedHandoffs($this)->json('proposals.0.customer_message');

    expect(mb_strlen($message['text']))->toBe(CustomerMessages::MAX_LENGTH * 4)->and($message['truncated'])->toBeTrue();
});

it('zpráva bez textu jméno neztratí', function () {
    handoffCustomer($this->company);
    $input = Rooms::sms($this->company, HANDOFF_CUSTOMER_PHONE, '');
    raiseHandoff($this, (string) $input->roomId, $input->messageId);

    expect(listedHandoffs($this)->json('proposals.0.customer_message'))->toMatchArray(['customer' => 'Jana Horáková', 'text' => '', 'truncated' => false]);
});

it('počet dotazů nezávisí na počtu předání', function () {
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withToken($this->token)->getJson("/api/companies/{$this->company->id}/proposals")->assertOk();

        return count(DB::getQueryLog());
    };
    $handoff = function (string $phone): void {
        $input = Rooms::sms($this->company, $phone, "Zpráva z {$phone}");
        raiseHandoff($this, (string) $input->roomId, $input->messageId);
    };
    $handoff('+420731000301');
    $one = $queries();
    foreach (['+420731000302', '+420731000303', '+420731000304'] as $phone) {
        $handoff($phone);
    }

    $list = listedHandoffs($this);

    expect($queries())->toBe($one)
        ->and($list->json('proposals.*.customer_message.text'))->toHaveCount(4)
        ->and($list->json('proposals.*.customer_message.channel'))->toBe(['sms', 'sms', 'sms', 'sms'])
        ->and($list->json('proposals.*.customer_message.received_at'))->toHaveCount(4);
});
