<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\Reminders\ReminderTemplate as AppointmentReminder;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\Documents\Messages\CreditNoteClaim;
use App\Domain\Documents\Messages\InvoiceClaim;
use App\Domain\Documents\Messages\Issued\CreditNoteIssuedTemplate;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\VisitTemplate;
use Tests\Support\Outbound\VisitTime;

/*
 * Šablony zpráv bez modelu (#215, tabulka testů schválená zakladatelem 14. 11. 2026): zákazník
 * dostane jen pevný text šablony, hodnoty z tvrzení, neutrální pozdrav a oznámení AI; model se
 * nevolá. Šestý řádek tabulky (obsah šablony vzniká jen přes `MessageTemplates`) hlídá
 * `OutboundBoundaryTest`.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

function visitAt(string $local): VisitTime
{
    return new VisitTime(CarbonImmutable::parse($local, 'Europe/Prague'));
}

it('text šablony nese jen pevný text a hodnoty z tvrzení', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $persona = app(AssistantPersonas::class)->of($a->id);

    $rendered = Outbound::rendered(VisitTemplate::NAME, visitAt('2026-11-12 09:00'));
    $other = Outbound::rendered(VisitTemplate::NAME, visitAt('2026-11-13 14:30'));
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], $rendered, InitiatedBy::Reply, $customer['input']));

    expect($rendered->text($persona))->toBe('Přijedeme 12. 11. v 9:00.')
        ->and($other->text($persona))->toBe('Přijedeme 13. 11. v 14:30.')
        ->and($rendered->references())->toBe(['template' => VisitTemplate::NAME])
        ->and($rendered->validUntil()?->equalTo(visitAt('2026-11-12 09:00')->at))->toBeTrue()
        ->and($message->body)->toBe('Přijedeme 12. 11. v 9:00.')
        ->and($message->template)->toBe(VisitTemplate::NAME);
});

it('šablony tahu jsou v registru a vykreslí se bez tvrzení', function () {
    $a = Companies::create('Hájek podlahy');
    $persona = app(AssistantPersonas::class)->of($a->id);
    $templates = app(MessageTemplates::class);

    expect($templates->render(HandoffTemplate::NAME)->text($persona))->toBe('Tohle vám řekne řemeslník sám, napíšu mu to.')
        ->and($templates->render(HandoffTemplate::NAME)->allowedWhenSilent())->toBeTrue()
        ->and($templates->render(ReplyPendingTemplate::NAME)->text($persona))->toBe('Ráda to pro vás ověřím a ozvu se vám.')
        ->and($templates->render(ReplyPendingTemplate::NAME)->allowedWhenSilent())->toBeFalse();
});

it('šablony termínů nesou jen čas a lhůtu z tvrzení termínu, v pásmu firmy', function () {
    $a = Companies::create('Hájek podlahy');
    $persona = app(AssistantPersonas::class)->of($a->id);
    $start = CarbonImmutable::parse('2026-11-09 08:00', 'UTC');
    $confirmBy = CarbonImmutable::parse('2026-11-05 11:00', 'UTC');
    $time = AppointmentTime::in(Timezone::fromName('Europe/Prague'), $start, $confirmBy);

    $reminder = Outbound::rendered(AppointmentReminder::NAME, $time);
    $confirmed = Outbound::rendered(AppointmentConfirmedTemplate::NAME, $time);

    expect($reminder->text($persona))->toBe('Připomínám nabídnutý termín pondělí 9. 11. v 9:00. Hodí se vám? Potvrďte ho prosím, ať ho můžu držet.')
        ->and($reminder->validUntil()?->equalTo($confirmBy))->toBeTrue()
        ->and($reminder->sendWindow())->toBe(WeekendWindow::NAME)
        ->and(Outbound::rendered(AppointmentReminder::NAME, AppointmentTime::in(Timezone::fromName('Europe/Prague'), $start))->validUntil())->toBeNull()
        ->and($confirmed->text($persona))->toBe('Tak jsem to ověřila a platí to: v pondělí 9. listopadu v 9:00 s vámi počítáme. Kdyby se vám to přestalo hodit, stačí mi napsat.')
        ->and($confirmed->validUntil()?->equalTo($start))->toBeTrue()
        ->and($confirmed->sendWindow())->toBe(WeekendWindow::NAME)
        ->and(fn () => Outbound::rendered(AppointmentReminder::NAME))->toThrow(LogicException::class)
        ->and(fn () => Outbound::rendered(AppointmentConfirmedTemplate::NAME))->toThrow(LogicException::class);
});

it('šablona dokladu je v registru, vyžaduje tvrzení dokladu a odkaz do portálu, smí i do „mluvím jen já“ a patří k penězům', function (string $name, string $claim) {
    $template = app(MessageTemplates::class)->get($name);

    // Text s hodnotami z dokladu a odkazem zkouší odeslání (`InvoiceSendTest`, `CreditNoteSendTest`): tvrzení skládá jen doklad, odkaz nese zpráva.
    expect([$template->requires(), $template->link()])->toBe([[$claim], PortalMessageLink::NAME])
        // Téma peníze: dohoda „nikdy nezahajuj“ o penězích (#260) drží i zprávu s dokladem.
        ->and([$template->allowedWhenSilent(), $template->area(), $template->partOfConversation(), $template->topic()])->toBe([true, null, false, MoneyArea::class]);
})->with([
    'faktura' => [InvoiceIssuedTemplate::NAME, InvoiceClaim::class],
    'dobropis (#1447)' => [CreditNoteIssuedTemplate::NAME, CreditNoteClaim::class],
]);

it('odmítne šablonu s jinými tvrzeními, než vyžaduje, a neznámou šablonu', function (string $template, array $claims) {
    expect(fn () => Outbound::rendered($template, ...$claims))->toThrow(LogicException::class);
})->with([
    'tvrzení chybí' => [VisitTemplate::NAME, []],
    'tvrzení navíc u šablony bez tvrzení' => [HandoffTemplate::NAME, [new VisitTime(CarbonImmutable::parse('2026-11-12 09:00'))]],
    'cizí tvrzení vedle vyžadovaného' => [VisitTemplate::NAME, [new VisitTime(CarbonImmutable::parse('2026-11-12 09:00')), new readonly class implements TemplateClaim {}]],
    'cizí tvrzení místo vyžadovaného' => [VisitTemplate::NAME, [new readonly class implements TemplateClaim {}]],
    'dvě tvrzení téhož typu' => [VisitTemplate::NAME, [new VisitTime(CarbonImmutable::parse('2026-11-12 09:00')), new VisitTime(CarbonImmutable::parse('2026-11-13 09:00'))]],
    'faktura bez tvrzení' => [InvoiceIssuedTemplate::NAME, []],
    'dobropis bez tvrzení' => [CreditNoteIssuedTemplate::NAME, []],
    'neznámá šablona' => ['no_such_template', []],
]);

it('bez potvrzeného oslovení začíná zahajovaná šablona neutrálním pozdravem', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    Outbound::queued($a, Outbound::send($a, $customer['room'], Outbound::rendered(HandoffTemplate::NAME), InitiatedBy::Reply, $customer['input']));
    Outbound::dispatch('2026-11-03 10:02');

    $visit = Outbound::queued($a, Outbound::send($a, $customer['room'], Outbound::rendered(VisitTemplate::NAME, visitAt('2026-11-12 09:00')), InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($a, $visit->id))
        ->status->toBe(OutboundStatus::Sent)
        ->ai_disclosure->toBeFalse()
        ->body->toBe('Dobrý den. Přijedeme 12. 11. v 9:00.');
});

it('první šablona v kanálu nese oznámení AI a pozdrav jen jednou', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');

    $visit = Outbound::queued($a, Outbound::send($a, $customer['room'], Outbound::rendered(VisitTemplate::NAME, visitAt('2026-11-12 09:00')), InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($a, $visit->id))
        ->status->toBe(OutboundStatus::Sent)
        ->ai_disclosure->toBeTrue()
        ->body->toBe('Dobrý den, jsem Bára, AI asistentka řemeslníka. Přijedeme 12. 11. v 9:00.');
});

it('šablona odejde bez jediného volání modelu, tedy i bez kontroly tvrzení', function () {
    $model = FakeModel::swap();
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');

    $visit = Outbound::queued($a, Outbound::send($a, $customer['room'], Outbound::rendered(VisitTemplate::NAME, visitAt('2026-11-12 09:00')), InitiatedBy::Assistant));
    $reminder = Outbound::queued($a, Outbound::send($a, $customer['room'], Outbound::rendered(ReminderTemplate::NAME), InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($a, $visit->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($a, $reminder->id)->status)->toBe(OutboundStatus::Sent)
        ->and($model->prompts())->toBe([]);
});
