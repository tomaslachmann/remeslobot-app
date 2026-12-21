<?php

use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\People\Actions\CreatePerson;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\People;

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 09:00'));
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->scene = Appointments::scene(Companies::find($this->company), workerId: $user->id);
    $this->base = "/api/companies/{$this->company}/calendar";
    $this->slot = Appointments::slot('2026-11-12 10:00');
    $this->window = '/window?'.http_build_query(['starts_at' => '2026-11-12T08:00:00+01:00', 'ends_at' => '2026-11-12T16:00:00+01:00']);
});

it('čte aktuální dohodu v pásmu firmy bez změny a vrátí jen zobrazovaný telefon', function () {
    $s = $this->scene;
    Jobs::asTradesman($s->company, new SetJobSite($s->jobId, 'Dlouhá 12, Kolín'));
    $id = $s->agreed($this->slot);
    $before = $s->events();
    $detail = $this->withToken($this->token)->getJson("{$this->base}/appointments/{$id}")->assertOk()
        ->assertJsonPath('id', $id)->assertJsonPath('state', 'agreed')
        ->assertJsonPath('parts.0.starts_at', '2026-11-12T10:00:00+01:00')
        ->assertJsonPath('parts.0.ends_at', '2026-11-12T11:00:00+01:00')
        ->assertJsonPath('phone', '+420 777 123 456')->assertJsonPath('address', 'Dlouhá 12, Kolín')
        ->assertJsonPath('visit', null)->assertJsonMissingPath('identifiers');
    ApiContract::matches($detail, 'GET', '/companies/{company}/calendar/appointments/{appointment}');
    expect($s->events())->toEqual($before);

    $this->travelTo(Appointments::at('2026-11-12 12:00'));
    $visit = $this->withToken($this->token)->getJson("{$this->base}/appointments/{$id}")->assertOk()
        ->assertJsonPath('visit.photo_count', 0)->assertJsonPath('visit.invoices', []);
    ApiContract::matches($visit, 'GET', '/companies/{company}/calendar/appointments/{appointment}');
});

it('vrátí zrušený termín bez adresy a bez telefonu', function () {
    $s = $this->scene;
    $person = People::run($s->company, new CreatePerson('Jan Malý'))->data['person_id'];
    $other = new Appointments($s->company, $s->workerId, $person, Jobs::create($s->company, $person));
    $id = $other->agreed($this->slot);
    Appointments::ok($other->cancel($other->tradesman(), $id));
    $this->withToken($this->token)->getJson("{$this->base}/appointments/{$id}")->assertOk()
        ->assertJsonPath('state', 'cancelled')->assertJsonPath('customer', 'Jan Malý')
        ->assertJsonPath('address', null)->assertJsonPath('phone', null)->assertJsonPath('visit', null);
});

it('okno ověří znovu podle pracovní doby, po návrhu ukáže překryv i čekající stranu', function () {
    $url = $this->base.$this->window;
    $free = $this->withToken($this->token)->getJson($url)->assertOk()
        ->assertJsonPath('available', true)->assertJsonPath('survey_offerable', true)->assertJsonPath('proposals', []);
    ApiContract::matches($free, 'GET', '/companies/{company}/calendar/window');
    $this->withToken($this->token)->getJson(str_replace('08%3A', '07%3A', $url))->assertOk()->assertJsonPath('available', false);
    $id = $this->scene->held($this->scene->tradesman(), $this->slot);
    $stale = $this->withToken($this->token)->getJson($url)->assertOk()
        ->assertJsonPath('available', false)->assertJsonPath('survey_offerable', false)->assertJsonPath('proposals.0.appointment_id', $id);
    ApiContract::matches($stale, 'GET', '/companies/{company}/calendar/window');
    $this->withToken($this->token)->getJson("{$this->base}/appointments/{$id}")->assertOk()
        ->assertJsonPath('state', 'awaiting_customer')->assertJsonPath('proposed_by', 'tradesman')
        ->assertJsonPath('address', null)->assertJsonPath('hold_expires_at', fn ($value) => is_string($value));
});

it('nečte cizí firmu ani cizí ID ve vlastní firmě, kolega má stejný přístup', function () {
    $id = $this->scene->agreed($this->slot);
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->withToken($token)->getJson("{$this->base}/appointments/{$id}")->assertNotFound();
    $this->withToken($token)->getJson($this->base.$this->window)->assertNotFound();
    $this->withToken($token)->getJson("/api/companies/{$company}/calendar/appointments/{$id}")->assertNotFound();
    Companies::addMember($this->scene->company, $user, 'member');
    $this->withToken($token)->getJson("{$this->base}/appointments/{$id}")->assertOk()->assertJsonPath('id', $id);
});

it('neplatný nebo vícedenní rozsah není okno', function () {
    $this->withToken($this->token)->getJson($this->base.'/window')->assertUnprocessable();
    $this->withToken($this->token)->getJson($this->base.str_replace('12T16', '13T16', $this->window))->assertNotFound();
});

it('u návštěvy čte vystavenou fakturu zakázky s poslední platbou', function () {
    $s = $this->scene;
    $id = $s->agreed($this->slot);
    $this->travelTo(Appointments::at('2026-11-12 13:00'));
    $invoice = DocumentDrafts::create($s->company, job: $s->jobId);
    expect(CompanyActions::run($s->company, new IssueDocumentContent($invoice, lumpSum: 237500))->reason)->toBeNull();
    expect(CompanyActions::run($s->company, new RecordManualPayment($invoice, 237500), actor: $s->tradesman())->ok())->toBeTrue();
    $visit = $this->withToken($this->token)->getJson("{$this->base}/appointments/{$id}")->assertOk()
        ->assertJsonPath('visit.invoices.0.number', '2026000001')
        ->assertJsonPath('visit.invoices.0.amount', '2 375 Kč')
        ->assertJsonPath('visit.invoices.0.paid', true)
        ->assertJsonPath('visit.invoices.0.last_payment_on', '2026-11-12');
    ApiContract::matches($visit, 'GET', '/companies/{company}/calendar/appointments/{appointment}');
});
