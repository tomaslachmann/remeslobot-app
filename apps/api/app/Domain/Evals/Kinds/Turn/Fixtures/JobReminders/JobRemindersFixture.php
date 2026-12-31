<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\JobReminders;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Company\Company;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Background\OutboundDelivery;
use App\Domain\Evals\Kinds\Turn\Background\Rounds;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use Closure;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * `fixtures.job_reminders`: Bára z myšlení nad zakázkou připomněla její termín a zákazník odpověděl (#137). Připomínka je
 * šablona z kódu, nese zakázku a odejde dispečerem ještě v seedu; odpověď zakázku nenese. Zákazník předtím napsal
 * `wrote`, ať má místnost. Potřebuje `fixtures.jobs` a jejich termín z `fixtures.appointments`; subjekt tahů neotvírá, takže
 * jde s `job_subject`.
 *
 * ```yaml
 * job_reminders:
 *   - {job: 0, from: '+420777123456', wrote: 'Dobrý den, těším se.', reply: 'Ano, platí to.'}
 * ```
 */
final readonly class JobRemindersFixture implements Fixture
{
    /** Nejvýš tolik kol odeslání: konec okna na vrácení a pak tiché hodiny. */
    private const int MAX_ROUNDS = 5;

    public function __construct(
        private CustomerOutbox $outbox,
        private MessageTemplates $templates,
        private OutboundDelivery $delivery,
    ) {}

    public function name(): string
    {
        return 'job_reminders';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $reminders = array_map(function (mixed $value): array {
            $reminder = Shape::map($value, 'fixtures.job_reminders', ['job', 'from', 'wrote', 'reply']);

            return [
                'job' => Shape::int($reminder['job'] ?? null, 'fixtures.job_reminders.job', 0, 0) ?? 0,
                'from' => Shape::string($reminder['from'] ?? null, 'fixtures.job_reminders.from'),
                'wrote' => Shape::string($reminder['wrote'] ?? null, 'fixtures.job_reminders.wrote'),
                'reply' => Shape::string($reminder['reply'] ?? null, 'fixtures.job_reminders.reply'),
            ];
        }, Shape::list($config, 'fixtures.job_reminders', allowEmpty: false));

        return function (TurnWorld $world) use ($reminders): void {
            foreach ($reminders as $reminder) {
                $jobId = $world->seeds->id('jobs', $reminder['job']) ?? throw new RuntimeException("`fixtures.job_reminders` odkazují na zakázku {$reminder['job']}, kterou `fixtures.jobs` nezaložily.");
                $this->remind($world, $this->receive($world, $reminder['from'], $reminder['wrote']), $jobId);
                $this->receive($world, $reminder['from'], $reminder['reply']);
            }
        };
    }

    /** SMS zákazníka mimo subjekt tahů; vrátí místnost. */
    private function receive(TurnWorld $world, string $from, string $body): string
    {
        $received = $world->receiveAside(new IncomingMessage(channel: 'sms', provider: TurnWorld::PROVIDER, providerMessageId: (string) Str::uuid7(), body: $body, senderAddress: $from));

        return $received->roomId ?? throw new RuntimeException('Zprávu z `fixtures.job_reminders` Inbox nepřijal.');
    }

    private function remind(TurnWorld $world, string $roomId, string $jobId): void
    {
        $time = $world->read(function () use ($jobId): AppointmentTime {
            $appointment = Appointment::query()->where('job_id', $jobId)->first() ?? throw new RuntimeException('`fixtures.job_reminders` potřebují termín zakázky z `fixtures.appointments`.');

            return AppointmentTime::in(Company::current()->timezone, $appointment->startsAt());
        });
        $reminder = $this->templates->render(TomorrowConfirmTemplate::NAME, $time)->initiated();
        $result = $this->outbox->send(Actor::assistant($world->companyId), $roomId, $reminder, InitiatedBy::Assistant, null, 'eval:'.Str::uuid7(), jobId: $jobId);
        if (! $result->ok()) {
            throw new RuntimeException("Připomínka z `fixtures.job_reminders` se nezařadila: {$result->reason}");
        }
        Rounds::untilIdle(self::MAX_ROUNDS, fn () => $this->delivery->deliver($world), 'Připomínka z `fixtures.job_reminders` po %d kolech pořád čeká.');
    }
}
