<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\RenameCompany;
use App\Domain\Company\Company;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Users\Actions\RenameUser;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\TestCase;

/*
 * Podpis první zprávy „Píšu sám“ (#1591, zakladatel 13. 12. 2026: „Podpis viditelný na kartě (Doporučeno)“): místnost
 * ho dá aplikaci v `sign_off`, aby ho řemeslník viděl na konci textu dřív, než zprávu odešle. Psaní nepřidává nic,
 * odejde přesně to, co aplikace pošle.
 *
 * | situace | chování |
 * |---|---|
 * | člověk nenapsal a žádná zpráva mu nedošla ani nečeká | `sign_off` „Jan Hájek, Hájek podlahy“; text s ním odejde beze změny |
 * | po první zprávě | `sign_off` chybí |
 * | text bez podpisu | odejde bez podpisu, nic se nepřidá |
 * | člověk už psal | `sign_off` chybí |
 */

afterEach(fn () => Outbound::resetClock());

/**
 * Vlastník „Jan Hájek“ firmy „Hájek podlahy“ a místnost člověka se zapsaným číslem, který nikdy nepsal.
 *
 * @return array{token: string, company: Company, url: string}
 */
function writeSignOffRoom(TestCase $test): array
{
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId, 'user' => $user] = CompanyDetailsApi::owner($test);
    app(Actions::class)->run(Actor::user($user->id), new RenameUser('Jan Hájek'))->ok() ?: throw new LogicException('Účet se nepřejmenoval.');
    CompanyActions::run(Companies::find($companyId), new RenameCompany('Hájek podlahy', CompanyDetailsApi::version($test, $token, $companyId)));
    $company = Companies::find($companyId);
    $room = (string) CompanyActions::run($company, new OpenPersonRoom(People::create($company, 'Jan Novák', '+420731000111')))->data['room_id'];

    return ['token' => $token, 'company' => $company, 'url' => "/api/companies/{$companyId}/rooms/{$room}"];
}

/**
 * Podpis, který místnost dá aplikaci, nebo `null`, když chybí.
 *
 * @param  array{token: string, company: Company, url: string}  $room
 */
function writeSignOff(TestCase $test, array $room): ?string
{
    $shown = $test->withToken($room['token'])->getJson($room['url'])->assertOk();
    ApiContract::matches($shown, 'GET', '/companies/{company}/rooms/{room}');

    return $shown->json('sign_off');
}

it('první zpráva: aplikace dostane podpis a text s ním odejde přesně, jak ho řemeslník viděl; další zpráva podpis nemá', function () {
    $room = writeSignOffRoom($this);
    $signOff = writeSignOff($this, $room);
    $shown = "Dobrý den, zítra v osm jsem u vás.\n\n{$signOff}";

    $id = $this->withToken($room['token'])->postJson("{$room['url']}/messages", ['text' => $shown], IdempotencyKey::header())->assertCreated()->json('id');
    Outbound::dispatch('2026-11-03 10:02');

    expect($signOff)->toBe('Jan Hájek, Hájek podlahy')
        ->and(Outbound::message($room['company'], $id))->status->toBe(OutboundStatus::Sent)->body->toBe($shown)
        ->and(array_column(Outbound::sms(), 'text', 'phone')['+420731000111'] ?? null)->toBe($shown)
        ->and(writeSignOff($this, $room))->toBeNull();
});

it('zpráva čekající na vrácení už je první: druhá podpis nemá, text bez podpisu odejde bez něj', function () {
    $room = writeSignOffRoom($this);

    $id = $this->withToken($room['token'])->postJson("{$room['url']}/messages", ['text' => 'Zítra v osm.'], IdempotencyKey::header())->assertCreated()->json('id');
    $waiting = writeSignOff($this, $room);
    Outbound::dispatch('2026-11-03 10:02');

    expect($waiting)->toBeNull()
        ->and(Outbound::message($room['company'], $id)->body)->toBe('Zítra v osm.');
});

it('člověk, který už psal: podpis chybí', function () {
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $customer = Outbound::customer($company, 'sms');

    expect(writeSignOff($this, ['token' => $token, 'company' => $company, 'url' => "/api/companies/{$companyId}/rooms/{$customer['room']}"]))->toBeNull();
});
