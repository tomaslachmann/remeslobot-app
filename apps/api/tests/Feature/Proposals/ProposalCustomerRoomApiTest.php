<?php

use App\Domain\Company\Company;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\Rooms\Actions\AssignRoom;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Šev 1 (#547): od karty návrhu se řemeslník dostane k zákazníkovi. Výpis návrhů nese místnost
 * zákazníka a člověka v ní, u termínu místnost zákazníka jeho zakázky.
 */

const ROOM_CUSTOMER_PHONE = '+420731000111';

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ['token' => $this->token, 'company' => $companyId, 'user' => $this->owner] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
});

/**
 * Výpis návrhů tak, jak ho čte telefon; ověří ho proti kontraktu.
 *
 * @return TestResponse<Response>
 */
function listedCustomerRooms(mixed $test): TestResponse
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    return $list;
}

/** Oznámení v subjektu; výpis řadí podle času vzniku a čas v testu stojí. */
function raiseCustomerNotice(mixed $test, string $subject, string $subjectType = 'room'): string
{
    $test->travel(1)->seconds();

    return Proposals::id(Proposals::raise($test->company, 'notice', ['text' => 'Hotovo.'], $subject, subjectType: $subjectType));
}

/** Zákazník s místností, protože napsal SMS; vrátí ID člověka. */
function customerWithRoom(Company $company, string $name = 'Jana Horáková', string $phone = ROOM_CUSTOMER_PHONE): string
{
    $person = People::create($company, $name, $phone);
    Rooms::sms($company, $phone);

    return $person;
}

/** Podržený termín v zakázce zákazníka; vrátí jeho ID. */
function appointmentOf(Appointments $scene, string $person, string $local = '2026-11-10 10:00'): string
{
    return (new Appointments($scene->company, $scene->workerId, $person, Jobs::create($scene->company, $person)))
        ->held($scene->tradesman(), Appointments::slot($local));
}

it('návrh v místnosti nese jejího člověka ve tvaru hlavičky místnosti, s pády krátkého jména', function () {
    $person = customerWithRoom($this->company);
    People::run($this->company, new RecordPersonNameForms($person, ['short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou']));
    $room = Proposals::room($this->company, ROOM_CUSTOMER_PHONE);
    raiseCustomerNotice($this, $room);

    $proposal = listedCustomerRooms($this)->json('proposals.0');
    $header = $this->withToken($this->token)->getJson("/api/companies/{$this->company->id}/rooms/{$room}")->assertOk()->json('person');

    expect($proposal['room_id'])->toBe($room)
        ->and($proposal['customer'])->toBe($header)
        ->and($proposal['customer'])->toMatchArray(['id' => $person, 'name' => 'Jana Horáková', 'short_name' => 'Horáková', 'initial' => 'H'])
        ->and($proposal['customer']['name_forms']['dative'])->toBe('Horákové');
});

it('člověk bez jména se ukáže identifikátorem', function () {
    $room = Proposals::room($this->company, ROOM_CUSTOMER_PHONE);
    raiseCustomerNotice($this, $room);

    expect(listedCustomerRooms($this)->json('proposals.0.customer'))->toMatchArray(['name' => null, 'identifier' => '+420 731 000 111']);
});

it('skryté číslo: místnost je, zákazník chybí, aplikace řekne neznámý ze skrytého čísla', function () {
    $room = (string) Rooms::hiddenCall($this->company, 'call-1')->roomId;
    raiseCustomerNotice($this, $room);

    expect(listedCustomerRooms($this)->json('proposals.0'))->toHaveKey('room_id', $room)->not->toHaveKey('customer');
});

it('po přiřazení skrytého čísla vede návrh do místnosti člověka a nese jeho jméno', function () {
    $hidden = (string) Rooms::hiddenCall($this->company, 'call-1')->roomId;
    raiseCustomerNotice($this, $hidden);
    $person = People::create($this->company, 'Jana Horáková', ROOM_CUSTOMER_PHONE);
    $target = (string) CompanyActions::run($this->company, new AssignRoom($hidden, $person))->data['room_id'];

    $proposal = listedCustomerRooms($this)->json('proposals.0');

    expect($proposal['room_id'])->toBe($target)->not->toBe($hidden)
        ->and($proposal['customer']['name'])->toBe('Jana Horáková');
});

it('návrh k termínu vede do místnosti zákazníka jeho zakázky', function () {
    $scene = Appointments::scene($this->company);
    $person = customerWithRoom($this->company);
    $room = Proposals::room($this->company, ROOM_CUSTOMER_PHONE);
    raiseCustomerNotice($this, appointmentOf($scene, $person), 'appointment');

    expect(listedCustomerRooms($this)->json('proposals.0'))->toMatchArray(['room_id' => $room])
        ->and(listedCustomerRooms($this)->json('proposals.0.customer.name'))->toBe('Jana Horáková');
});

it('termín zákazníka bez místnosti volbu nedostane', function () {
    $scene = Appointments::scene($this->company);
    raiseCustomerNotice($this, appointmentOf($scene, People::create($this->company, 'Jana Horáková', ROOM_CUSTOMER_PHONE)), 'appointment');

    expect(listedCustomerRooms($this)->json('proposals.0'))->toHaveKey('room_id', null)->not->toHaveKey('customer');
});

it('návrh nad zakázkou vede do místnosti zákazníka zakázky (#1158)', function () {
    $person = customerWithRoom($this->company);
    $room = Proposals::room($this->company, ROOM_CUSTOMER_PHONE);
    raiseCustomerNotice($this, Jobs::create($this->company, $person), 'job');

    expect(listedCustomerRooms($this)->json('proposals.0'))->toMatchArray(['room_id' => $room])
        ->and(listedCustomerRooms($this)->json('proposals.0.customer.name'))->toBe('Jana Horáková');
});

it('zakázka zákazníka bez místnosti volbu nedostane (#1158)', function () {
    raiseCustomerNotice($this, Jobs::create($this->company, People::create($this->company, 'Jana Horáková', ROOM_CUSTOMER_PHONE)), 'job');

    expect(listedCustomerRooms($this)->json('proposals.0'))->toHaveKey('room_id', null)->not->toHaveKey('customer');
});

it('návrh z rozhovoru místnost ani zákazníka nemá', function () {
    raiseCustomerNotice($this, $this->owner->id, 'conversation');

    expect(listedCustomerRooms($this)->json('proposals.0'))->toHaveKey('room_id', null)->not->toHaveKey('customer');
});

it('firma A u návrhu nevidí místnost ani jméno zákazníka firmy B', function (string $subjectType) {
    $scene = Appointments::scene(Companies::create('Novák instalace'), '602333444');
    $person = customerWithRoom($scene->company, 'Tajný Zákazník', ROOM_CUSTOMER_PHONE);
    $foreignRoom = Proposals::room($scene->company, ROOM_CUSTOMER_PHONE);
    $subject = match ($subjectType) {
        'room' => $foreignRoom,
        'appointment' => appointmentOf($scene, $person),
        'job' => Jobs::create($scene->company, $person),
    };
    $notice = raiseCustomerNotice($this, Proposals::room($this->company, '+420731000999'));
    // Návrh firmy A, který na cizí subjekt míří: uložený odkaz RLS neprojde a ven se nedostane.
    CompanyActions::run($this->company, new RunStatement('update proposals set subject_type = ?, subject_id = ? where id = ?', [$subjectType, $subject, $notice]));

    $list = listedCustomerRooms($this);

    expect($list->json('proposals.0'))->toHaveKey('id', $notice)->toHaveKey('room_id', null)->not->toHaveKey('customer')
        ->and($list->getContent())->not->toContain($foreignRoom)->not->toContain('Tajný Zákazník')->not->toContain($person);
})->with(['místnost' => 'room', 'termín' => 'appointment', 'zakázka' => 'job']);

it('cizí návrh ve výpisu není, ani jeho zákazník', function () {
    $other = Companies::create('Novák instalace');
    People::create($other, 'Tajný Zákazník', ROOM_CUSTOMER_PHONE);
    $foreignRoom = Proposals::room($other, ROOM_CUSTOMER_PHONE);
    Proposals::raise($other, 'notice', ['text' => 'Cizí.'], $foreignRoom);

    $list = listedCustomerRooms($this);

    expect($list->json('proposals'))->toBe([])
        ->and($list->getContent())->not->toContain($foreignRoom)->not->toContain('Tajný Zákazník');
});

it('výpis se počtem dotazů nemění s počtem návrhů a zákazníků', function () {
    $scene = Appointments::scene($this->company);
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        listedCustomerRooms($this);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    raiseCustomerNotice($this, Proposals::room($this->company, '+420731000100'));
    raiseCustomerNotice($this, appointmentOf($scene, customerWithRoom($this->company, 'První Zákazník', '+420731000200')), 'appointment');
    $hidden = (string) Rooms::hiddenCall($this->company, 'call-1')->roomId;
    raiseCustomerNotice($this, $hidden);
    CompanyActions::run($this->company, new AssignRoom($hidden, People::create($this->company, 'Přiřazený Zákazník', '+420731000300')));
    $few = $queries();

    foreach (range(1, 4) as $i) {
        raiseCustomerNotice($this, Proposals::room($this->company, "+42073100040{$i}"));
        raiseCustomerNotice($this, appointmentOf($scene, customerWithRoom($this->company, "Zákazník {$i}", "+42073100050{$i}"), "2026-11-1{$i} 10:00"), 'appointment');
        $another = (string) Rooms::hiddenCall($this->company, "call-more-{$i}")->roomId;
        raiseCustomerNotice($this, $another);
        CompanyActions::run($this->company, new AssignRoom($another, People::create($this->company, "Přiřazený {$i}", "+42073100060{$i}")));
    }

    expect(count(listedCustomerRooms($this)->json('proposals')))->toBe(15)
        ->and($few)->toBeGreaterThan(0)
        ->and($queries())->toBe($few);
});

it('karta stropu nese kanál stažené zprávy a kontrakt ho pustí', function () {
    $room = Proposals::room($this->company, ROOM_CUSTOMER_PHONE);
    $message = '00000000-0000-4000-8000-000000000001';
    Proposals::raise($this->company, 'question', ['kind' => 'initiated_limit', 'local_date' => '2026-11-09', 'limit' => 3, 'withdrawal' => ['message_id' => $message, 'attempt' => 1, 'text' => 'Dobrý den.', 'channel' => 'sms']], $room);

    expect(listedCustomerRooms($this)->json('proposals.0.payload.withdrawal.channel'))->toBe('sms');
});

it('kanál karty stropu je text, jiný tvar je odmítnutí', function () {
    $room = Proposals::room($this->company, ROOM_CUSTOMER_PHONE);

    $result = Proposals::raise($this->company, 'question', ['kind' => 'initiated_limit', 'local_date' => '2026-11-09', 'limit' => 3, 'withdrawal' => ['message_id' => '00000000-0000-4000-8000-000000000001', 'attempt' => 1, 'channel' => 7]], $room);

    expect($result->ok())->toBeFalse();
});

it('adresa na kartě stropu je jen ve výpisu firmy: bez přihlášení a pro člena jiné firmy ji nikdo nevidí', function () {
    $room = Proposals::room($this->company, ROOM_CUSTOMER_PHONE);
    $address = 'jan.novak@example.test';
    Proposals::raise($this->company, 'question', ['kind' => 'initiated_limit', 'local_date' => '2026-11-09', 'limit' => 3, 'withdrawal' => ['message_id' => '00000000-0000-4000-8000-000000000001', 'attempt' => 1, 'text' => 'Dobrý den.', 'channel' => 'email', 'address' => $address]], $room);

    expect(listedCustomerRooms($this)->json('proposals.0.payload.withdrawal.address'))->toBe($address);

    $this->flushHeaders()->getJson("/api/companies/{$this->company->id}/proposals")->assertUnauthorized();
    ['token' => $other] = CompanyDetailsApi::owner($this);
    $foreign = $this->withToken($other)->getJson("/api/companies/{$this->company->id}/proposals");

    expect($foreign->status())->toBeGreaterThanOrEqual(400)->and($foreign->getContent())->not->toContain($address);
});
