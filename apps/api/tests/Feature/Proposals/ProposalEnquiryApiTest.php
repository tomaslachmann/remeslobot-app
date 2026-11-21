<?php

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Proposals\Types\ProposalTypes;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Proposals;

/*
 * Poptávka na kartě ve výpisu pro aplikaci (#1198, CONTEXT: Karta poptávky): karta poptávky nese svou zakázku
 * i s místem realizace, karta s termínem zakázku svého prvního termínu. Výpis se ověřuje proti kontraktu.
 */

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ['token' => $this->token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $this->scene = Appointments::scene(Companies::find($companyId));
    $this->room = Proposals::room($this->scene->company);
});

/**
 * Výpis návrhů tak, jak ho dostane telefon, ověřený proti kontraktu.
 *
 * @return list<array<string, mixed>>
 */
function listedEnquiryCards(mixed $test): array
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->scene->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    return $list->json('proposals');
}

it('karta poptávky nese svou zakázku i s adresou ze záznamů, zápis zatím žádný', function () {
    $jobId = Jobs::create($this->scene->company, $this->scene->customerId, 'Oprava podlahy', 'Dlouhá 12, Kolín', 'sms');
    Proposals::raise($this->scene->company, NoticeType::NAME, ['text' => 'Nová poptávka: Oprava podlahy', NoticeType::JOB => $jobId], $this->room);

    [$card] = listedEnquiryCards($this);

    expect($card['enquiry'])->toBe([
        'job_id' => $jobId,
        'title' => 'Oprava podlahy',
        'site' => ['address' => 'Dlouhá 12, Kolín', 'verified' => false],
        'brief' => null,
    ]);
});

it('oznámení bez zakázky poptávku nenese, ani když je k termínu', function () {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Proposals::raise($this->scene->company, NoticeType::NAME, ['text' => 'Zákazník potvrdil termín.'], $id, subjectType: AppointmentSubject::NAME);

    [$card] = listedEnquiryCards($this);

    expect(array_column($card['appointments'], 'appointment_id'))->toBe([$id])
        ->and($card)->not->toHaveKey('enquiry');
});

it('srážka nese poptávku zakázky prvního termínu, ne druhého', function () {
    $later = $this->scene->held($this->scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    $other = $this->scene->otherCustomer();
    $kept = $other->held($this->scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    Proposals::raise($this->scene->company, 'question', [
        'kind' => 'appointment_collision', 'appointment_id' => $later, 'version' => 1, 'kept_appointment_id' => $kept, 'kept_version' => 1, 'alternatives' => [],
    ], $this->room);

    [$card] = listedEnquiryCards($this);

    expect(array_column($card['appointments'], 'appointment_id'))->toBe([$later, $kept])
        ->and($card['enquiry']['job_id'])->toBe($this->scene->jobId)
        ->and($card['enquiry']['job_id'])->not->toBe($other->jobId);
});

it('oznámení s neplatným job_id validace odmítne', function (mixed $jobId) {
    $validate = fn () => app(ProposalTypes::class)->get(NoticeType::NAME)->validate(['text' => 'Nová poptávka.', NoticeType::JOB => $jobId], new SubjectRef('room', '00000000-0000-4000-8000-000000000009'));

    expect($validate)->toThrow(Rejection::class);
})->with(['není uuid' => ['oprava-podlahy'], 'číslo' => [12], 'null' => [null]]);
