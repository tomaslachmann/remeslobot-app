<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Tools\HoldAppointment\HoldTexts;
use App\Domain\Company\Persona\AssistantGender;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/*
 * Zpráva řemeslníkovi o podržení termínu (#345) mluví v rodě parťáka, stejně jako oznámení AI
 * (review #404, L7): výchozí Bára v ženském, parťák v mužském rodě v mužském. Věta podle stavu
 * termínu a o nové poptávce; podle druhu termínu se neliší.
 */

/** Zpráva o podržení ve stavu `$state` ve středu 11. 11. 2026 v 9:00. */
function holdNotice(string $state, ?string $enquiryJobId, AssistantGender $gender): string
{
    $hold = new Result(Outcome::Ok, 'invocation', ['appointment_id' => 'a', 'state' => $state, 'version' => 1, 'collides_with_appointment_id' => null]);
    $timezone = Timezone::fromName('Europe/Prague');

    return HoldTexts::notice($hold, CarbonImmutable::parse('2026-11-11 09:00', 'Europe/Prague'), $timezone, $enquiryJobId, $gender);
}

it('zpráva řemeslníkovi je v rodě parťáka', function (string $state, ?string $enquiry, AssistantGender $gender, string $expected) {
    expect(holdNotice($state, $enquiry, $gender))->toBe($expected);
})->with([
    'domluvený, žena' => ['agreed', null, AssistantGender::Female, 'Domluvila jsem termín středa 11. 11. v 9:00. Oblast termínů je povolená; když se ti nehodí, zruš ho.'],
    'domluvený, muž' => ['agreed', null, AssistantGender::Male, 'Domluvil jsem termín středa 11. 11. v 9:00. Oblast termínů je povolená; když se ti nehodí, zruš ho.'],
    'čeká, žena' => ['awaiting_tradesman', null, AssistantGender::Female, 'Podržela jsem termín středa 11. 11. v 9:00, čeká na tvoje potvrzení.'],
    'čeká, muž' => ['awaiting_tradesman', null, AssistantGender::Male, 'Podržel jsem termín středa 11. 11. v 9:00, čeká na tvoje potvrzení.'],
    'nová poptávka, žena' => ['agreed', 'job', AssistantGender::Female, 'Domluvila jsem termín středa 11. 11. v 9:00. Oblast termínů je povolená; když se ti nehodí, zruš ho. K termínu jsem založila novou poptávku.'],
    'nová poptávka, muž' => ['agreed', 'job', AssistantGender::Male, 'Domluvil jsem termín středa 11. 11. v 9:00. Oblast termínů je povolená; když se ti nehodí, zruš ho. K termínu jsem založil novou poptávku.'],
]);
