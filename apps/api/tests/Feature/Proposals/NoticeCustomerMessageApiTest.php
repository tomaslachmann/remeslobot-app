<?php

use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * #856: oznámení, které odkazuje na zprávu zákazníka, řekne ve výpisu kdo a co, stejně jako předání
 * (#645). Oznámení bez odkazu se nemění.
 */

const NOTICE_CUSTOMER_PHONE = '+420731000111';

beforeEach(function () {
    $this->travelTo('2026-11-09 08:15:00');
    ['token' => $this->token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
});

/**
 * Výpis návrhů tak, jak ho čte telefon; ověří ho proti kontraktu.
 *
 * @return TestResponse<Response>
 */
function listedNotices(mixed $test): TestResponse
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    return $list;
}

/** Oznámení „znovu ozval“ s odkazem na zprávu `$input` v místnosti `$room`. */
function noticeAbout(mixed $test, string $room, string $input): void
{
    Proposals::id(Proposals::raise($test->company, NoticeType::NAME, ['text' => 'Zákazník se znovu ozval.', NoticeType::CUSTOMER_INPUT => $input], $room));
}

it('oznámení s odkazem na zprávu řekne kdo a co a vede do místnosti té zprávy', function () {
    People::create($this->company, 'Jana Horáková', NOTICE_CUSTOMER_PHONE);
    $input = Rooms::sms($this->company, NOTICE_CUSTOMER_PHONE, 'Ozve se mi někdo ohledně té podlahy?');
    noticeAbout($this, (string) $input->roomId, $input->messageId);

    $notice = listedNotices($this)->json('proposals.0');

    expect($notice['customer_message'])->toMatchArray(['customer' => 'Jana Horáková', 'text' => 'Ozve se mi někdo ohledně té podlahy?', 'truncated' => false, 'channel' => 'sms'])
        ->and($notice['room_id'])->toBe($input->roomId)
        ->and($notice['payload']['text'])->toBe('Zákazník se znovu ozval.');
});

it('člověk bez jména: zpráva ano, jméno null, číslo nese člověk návrhu', function () {
    $input = Rooms::sms($this->company, NOTICE_CUSTOMER_PHONE, 'Kdy přijedete?');
    noticeAbout($this, (string) $input->roomId, $input->messageId);

    $notice = listedNotices($this)->json('proposals.0');

    expect($notice['customer_message'])->toMatchArray(['customer' => null, 'text' => 'Kdy přijedete?'])
        ->and($notice['customer'])->toMatchArray(['name' => null, 'identifier' => '+420 731 000 111']);
});

it('dlouhá zpráva je zkrácená stejně jako u předání', function () {
    $input = Rooms::sms($this->company, NOTICE_CUSTOMER_PHONE, str_repeat('a', CustomerMessages::MAX_LENGTH + 40));
    noticeAbout($this, (string) $input->roomId, $input->messageId);

    expect(listedNotices($this)->json('proposals.0.customer_message'))->toMatchArray(['text' => str_repeat('a', CustomerMessages::MAX_LENGTH), 'truncated' => true]);
});

it('jiné oznámení k místnosti se zprávami customer_message nemá a jeho obsah se nemění', function () {
    $room = (string) Rooms::sms($this->company, NOTICE_CUSTOMER_PHONE, 'Kape mi baterie.')->roomId;
    Proposals::id(Proposals::raise($this->company, NoticeType::NAME, ['text' => 'Horáková poslala novou poptávku.'], $room));

    $notice = listedNotices($this)->json('proposals.0');

    expect($notice)->not->toHaveKey('customer_message')
        ->and($notice['payload'])->toBe(['text' => 'Horáková poslala novou poptávku.']);
});

it('zpráva z jiné místnosti se k oznámení nedostane', function () {
    $input = Rooms::sms($this->company, '+420731000222', 'Cizí místnost.');
    $room = (string) Rooms::sms($this->company, NOTICE_CUSTOMER_PHONE, 'Moje místnost.')->roomId;
    noticeAbout($this, $room, $input->messageId);

    expect(listedNotices($this)->json('proposals.0'))->not->toHaveKey('customer_message');
});

it('odkaz musí být UUID: jiný obsah oznámení nevznikne', function (mixed $reference) {
    $room = (string) Rooms::sms($this->company, NOTICE_CUSTOMER_PHONE)->roomId;

    expect(Proposals::raise($this->company, NoticeType::NAME, ['text' => 'Zákazník se znovu ozval.', NoticeType::CUSTOMER_INPUT => $reference], $room)->ok())->toBeFalse();
})->with(['text' => ['zpráva-1'], 'null' => [null]]);
