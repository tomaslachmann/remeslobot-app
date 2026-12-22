<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\Stops\StopFacts;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Rules;

/*
 * Výsledek úkonu, kterým řemeslník zadá zákaz, řekne, které zprávy čekající ve frontě teď neodejdou (#2064, živá zkouška 34):
 * Bára pak neřekne „odejde“ ani „zastavit ji neumím“. Dohodu zadává řemeslník v rozhovoru (`agree_rule` po „Ano.“); zákaz
 * kontaktu a „mluvím jen já“ zadává v aplikaci, výčet je pro všechny tři stejný.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | ve frontě čeká zpráva, kterou zahajuje Bára (původ `tradesman`), pak zákaz kontaktu / „nikdy nezahajuj“ / „mluvím jen já“ | věta: komu, úryvek, kdy měla odejít a proč neodejde (fakt, ne kód) |
 * | ve frontě nic nečeká / čekající zprávu zákaz nedrží (zákaz u jiného zákazníka) | žádná věta, výsledek beze změny |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-03 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->customer = Outbound::customer($this->company, 'sms');
});

afterEach(fn () => Outbound::resetClock());

/** Zahajovaná šablona Báry na pokyn řemeslníka, zařazená do fronty zákazníkovi `$room`. */
function stoppedQueueSend(Company $company, string $room): RoomMessage
{
    $template = new MessageTemplates([new ReminderTemplate])->render(new ReminderTemplate()->name());

    return Outbound::queued($company, Outbound::send($company, $room, $template->initiated(), InitiatedBy::Tradesman));
}

function stoppedQueueNote(Company $company): ?string
{
    return CompanyContext::run($company->id, fn () => app(AgreeRuleCommand::class)->outcomeNote(new Result(Outcome::Ok, null, [])));
}

dataset('stopped_queue_bans', [
    'zákaz kontaktu' => [fn (Company $company, string $person) => expect(CompanyActions::run($company, new SetContactRefusal($person, true))->ok())->toBeTrue(), ClaimMessage::CONTACT_REFUSED],
    '„nikdy nezahajuj“' => [fn (Company $company, string $person) => Rules::agree($company, 'never_initiate', 'person', $person, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']), ClaimMessage::AGREEMENT_FORBIDS],
    '„mluvím jen já“' => [fn (Company $company, string $person) => Outbound::silent($company, $person), ClaimMessage::SILENT_MODE],
]);

it('zákaz po zařazení: výsledek řekne, která čekající zpráva neodejde, komu, kdy měla odejít a proč', function (Closure $ban, string $code) {
    $message = stoppedQueueSend($this->company, $this->customer['room']);
    $ban($this->company, $this->customer['person']);
    $due = $message->dueAt();

    expect(stoppedQueueNote($this->company))->toBe(sprintf(
        'Zprávy, které čekaly na odeslání, teď neodejdou: Jan Novák, „%s“, měla odejít %s. %s',
        CustomerMessages::shortened($message->body, 60),
        SpokenTime::of($due, $this->company->timezone),
        StopFacts::why($code),
    ));
})->with('stopped_queue_bans');

it('bez čekající zprávy nebo se zákazem u jiného zákazníka: výsledek beze změny', function (bool $queued) {
    if ($queued) {
        stoppedQueueSend($this->company, $this->customer['room']);
        $other = Outbound::customer($this->company, 'sms', '+420731000222');
        expect(CompanyActions::run($this->company, new SetContactRefusal($other['person'], true))->ok())->toBeTrue();
    } else {
        expect(CompanyActions::run($this->company, new SetContactRefusal($this->customer['person'], true))->ok())->toBeTrue();
    }

    expect(stoppedQueueNote($this->company))->toBeNull();
})->with(['nic nečeká' => [false], 'zákaz u jiného zákazníka' => [true]]);
