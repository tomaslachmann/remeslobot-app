<?php

namespace App\Domain\Proposals\Commands\MoveAppointments;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\RejectedMissingAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Company\Company;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\RecordAppointmentMoves;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CarriesMessageText;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Commands\InformsCustomer;
use App\Domain\Proposals\Commands\OfferedTimeMessage\OfferedTimeMessageCommand;
use App\Domain\Proposals\Commands\ProposeAppointmentTime\ProposeAppointmentTimeCommand;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Database\Transaction;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Přesun víc termínů jednou kartou (#1611, zakladatel 25. 11. 2026: „Zapsat a nabídnout přesuny (Doporučeno)“): když
 * řemeslník zapíše nepřítomnost nebo obsazený čas, do kterého padají termíny. Každá položka je přesně to, co provádí
 * karta přesunu jednoho termínu (#1601): nový čas ({@see ProposeAppointmentTimeCommand}) a zpráva zákazníkovi
 * ({@see OfferedTimeMessageCommand}); vlastní cestu přesunu ani odeslání příkaz nemá.
 *
 * Položky na sobě nezávisí: stav termínu, čas v kalendáři i zákazy zprávy se ověří při provedení a položka, která
 * neprojde (termín mezitím zrušený, čas obsazený), se celá vrátí a přeskočí, ostatní proběhnou. Čas bez zprávy ani
 * zpráva bez času tak nezůstanou. Když neprojde žádná, karta skončí „neprovedeno“ s důvodem. Kdo dostal nový čas a kdo ne,
 * se Bára dozví z výsledku ({@see self::outcomeNote()}).
 *
 * Kdo kartu schválí, řídí dohoda o termínech jako u přesunu jednoho termínu (zakladatel 23. 12. 2026: „Řídí dohoda
 * o termínech (Doporučeno)“): musí povolit přesun každého termínu na kartě pro jeho zákazníka ({@see GrantedByAgreement}),
 * jinak celá karta čeká na řemeslníka.
 */
final readonly class MoveAppointmentsCommand implements CarriesMessageText, GrantedByAgreement, InformsCustomer, ReportsOutcome
{
    public const string NAME = 'move_appointments';

    /** Kolik termínů nejvýš unese jedna karta: každý dostane jiný den a hledá se na dva týdny (moje volba, implementace). */
    public const int MAX_ITEMS = 10;

    private const string CODE = 'invalid_payload';

    /** Přesun a zpráva položky; klíč pole položky je i pořadí provedení. */
    private const string PROPOSE = 'propose';

    private const string MESSAGE = 'message';

    /** Termín se od vzniku karty změnil: konflikt verze nebo chybějící termín mají jen technickou zprávu. */
    public const string CHANGED = 'Termín se mezitím změnil nebo zrušil.';

    /** Krok odmítl bez důvodu. */
    public const string NOT_MOVED = 'Termín se nepovedlo přesunout.';

    public function __construct(private Actions $actions, private ProposeAppointmentTimeCommand $propose, private OfferedTimeMessageCommand $message) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Položka karty: jediné místo, kde se skládá. `customer` a `job` jsou pro kartu (kdo a co), `entry_id` je zápis,
     * kvůli kterému se termín přesouvá, a `after` jeho konec; podle nich se karta počítá znovu.
     *
     * @param  array<string, mixed>  $propose  vstup {@see ProposeAppointmentTimeCommand}
     * @param  array<string, string>  $message  vstup {@see OfferedTimeMessageCommand}
     * @return array{room_id: string, customer: string|null, job: string, entry_id: string, after: string, propose: array<string, mixed>, message: array<string, string>}
     */
    public static function item(string $roomId, ?string $customer, string $job, string $entryId, string $after, array $propose, array $message): array
    {
        return ['room_id' => $roomId, 'customer' => $customer, 'job' => $job, 'entry_id' => $entryId, 'after' => $after, self::PROPOSE => $propose, self::MESSAGE => $message];
    }

    /**
     * Termíny, které karta se vstupem `$input` přesouvá.
     *
     * @return list<string>
     */
    public static function appointmentIds(mixed $input): array
    {
        $ids = array_map(fn (mixed $item): mixed => data_get($item, self::PROPOSE.'.appointment_id'), is_array($items = data_get($input, 'items')) ? $items : []);

        return array_values(array_filter($ids, is_string(...)));
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        if ($subject->type !== ConversationSubject::NAME) {
            throw new Rejection('invalid_subject', 'Přesun víc termínů patří do rozhovoru řemeslníka.');
        }
        PayloadFields::only($input, ['items'], [], self::CODE);
        $items = $input['items'];
        if (! is_array($items) || ! array_is_list($items) || $items === [] || count($items) > self::MAX_ITEMS) {
            throw new Rejection(self::CODE, 'Karta potřebuje 1 až '.self::MAX_ITEMS.' termínů.');
        }
        foreach ($items as $item) {
            if (! is_array($item)) {
                throw new Rejection(self::CODE, 'Termín karty musí být objekt.');
            }
            /** @var array<string, mixed> $item */
            PayloadFields::only($item, ['room_id', 'customer', 'job', 'entry_id', 'after', self::PROPOSE, self::MESSAGE], [], self::CODE);
            $room = new SubjectRef(RoomSubject::NAME, (string) PayloadFields::id($item, 'room_id', self::CODE));
            PayloadFields::nullableText($item, 'customer', self::CODE);
            PayloadFields::text($item, 'job', self::CODE);
            PayloadFields::id($item, 'entry_id', self::CODE);
            if (IsoTimeRange::instant($item['after']) === null) {
                throw new Rejection(self::CODE, 'Konec zapsaného času potřebuje ISO 8601 s posunem.');
            }
            $this->propose->validate(PayloadFields::object($item, self::PROPOSE, self::CODE), $room);
            $this->message->validate(PayloadFields::object($item, self::MESSAGE, self::CODE), $room);
        }
        $ids = array_map(strtolower(...), self::appointmentIds($input));
        if ($ids !== array_unique($ids)) {
            throw new Rejection(self::CODE, 'Každý termín smí být na kartě jen jednou.');
        }
    }

    /** Znění všech zpráv karty, každé u svého zákazníka: Bára ho ví, i když se řemeslník zeptá, co jim napíše. */
    public function messageText(array $input): ?string
    {
        /** @var list<array{customer: string|null, message: array{text: string}}> $items ověřený vstup */
        $items = is_array($input['items'] ?? null) ? $input['items'] : [];

        return $items === [] ? null : implode("\n", array_map(fn (array $item): string => ($item['customer'] ?? 'zákazník beze jména').': '.$item['message']['text'], $items));
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    /** Přesuny všech termínů karty; zprávu k nim nese tentýž souhlas jako u karty jednoho termínu. */
    public function grantedActions(array $input): array
    {
        /** @var list<array{propose: array<string, mixed>}> $items ověřený vstup */
        $items = $input['items'];

        return array_merge(...array_map(fn (array $item): array => $this->propose->grantedActions($item[self::PROPOSE]), $items));
    }

    /** Zprávy všech termínů karty; všechny mají stejné okno. */
    public function messageWindows(array $input): array
    {
        return $this->message->messageWindows($input);
    }

    /** Původní i nový čas každého termínu: nestihne-li se jediný, čeká na řemeslníka celá karta. */
    public function mustKnowBy(array $input): array
    {
        /** @var list<array{propose: array<string, mixed>, message: array<string, mixed>}> $items ověřený vstup */
        $items = $input['items'];

        return array_merge(...array_map(fn (array $item): array => [...$this->propose->mustKnowBy($item[self::PROPOSE]), ...$this->message->mustKnowBy($item[self::MESSAGE])], $items));
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{items: list<array{room_id: string, customer: string|null, job: string, propose: array{appointment_id: string}, message: array{starts_at: string}}>} $input ověřený vstup */
        $input = $command->input;
        $moved = [];
        $skipped = [];
        foreach ($input['items'] as $item) {
            $id = $item['propose']['appointment_id'];
            $reason = $this->move($actor, $command, $item['room_id'], $id, [self::PROPOSE => $item['propose'], self::MESSAGE => $item['message']]);
            if ($reason === null) {
                $moved[] = ['appointment_id' => $id, 'starts_at' => $item['message']['starts_at']];
            } else {
                $skipped[] = ['appointment_id' => $id, 'reason' => $reason];
            }
        }
        if ($moved === []) {
            return Result::rejected(new Rejection('nothing_moved', 'Žádný termín se nepřesunul a zákazníkům nic neodešlo. '.implode(' ', array_unique(array_column($skipped, 'reason')))));
        }

        return $this->actions->run(
            $actor,
            new RecordAppointmentMoves($command->proposalId, $moved, $skipped, CustomerReplyCommand::followUpAt($command->companyId, $command->answer)?->getTimestamp()),
            $command->idempotencyKey,
        );
    }

    /**
     * Nový čas a zpráva jednoho termínu jako jeden celek; `null` = proběhlo, jinak proč se termín přeskočil a nic z něj
     * nezůstalo. Každý krok má vlastní klíč odvozený z klíče karty a termínu, ať se zprávy různých zákazníků nepletou.
     *
     * @param  array<string, array<string, mixed>>  $inputs
     */
    private function move(Actor $actor, ApprovedCommand $command, string $roomId, string $appointmentId, array $inputs): ?string
    {
        // Řemeslník schválil přesun i zprávu: obojí má strop jako u exekutora, zprávu píše Bára.
        $steps = [self::PROPOSE => [$this->propose, $actor], self::MESSAGE => [$this->message, Actor::assistant($command->companyId)->under(VerdictCeiling::explicit())]];
        try {
            Transaction::run(function () use ($command, $roomId, $appointmentId, $inputs, $steps): void {
                foreach ($steps as $field => [$step, $as]) {
                    $approved = new ApprovedCommand(
                        $command->companyId,
                        $command->approvedBy,
                        $command->proposalId,
                        $command->payloadHash,
                        new SubjectRef(RoomSubject::NAME, $roomId),
                        $inputs[$field],
                        $command->answer,
                        "{$command->idempotencyKey}:{$appointmentId}:{$field}",
                    );
                    $result = $step->execute($as, $approved);
                    if (! $result->ok()) {
                        throw new Rejection('not_moved', $result->outcome === Outcome::Conflict ? self::CHANGED : $result->reason ?? self::NOT_MOVED);
                    }
                }
            });
        } catch (RejectedMissingAggregate) {
            return self::CHANGED;
        } catch (Rejection $rejection) {
            return $rejection->getMessage();
        }

        return null;
    }

    /** Kdo dostal nový čas, kdo ne a proč, a kdy zprávy odejdou, když čekají. TODO(#746): text pro model bez evalu. */
    public function outcomeNote(Result $result): ?string
    {
        /** @var array{moved?: list<array{appointment_id: string, starts_at: string}>, skipped?: list<array{appointment_id: string, reason: string}>, messages_at_unix?: int|null} $data data {@see RecordAppointmentMoves} */
        $data = $result->data;
        $moved = $data['moved'] ?? [];
        $skipped = $data['skipped'] ?? [];
        if ($moved === []) {
            return null;
        }
        $timezone = Company::current()->timezone;
        $waits = $data['messages_at_unix'] ?? null;
        $messages = $waits === null ? 'Zpráva s novým časem jde těmto zákazníkům'
            : 'Zpráva s novým časem odejde '.SpokenTime::on(CarbonImmutable::createFromTimestampUTC($waits), $timezone).' těmto zákazníkům';
        $note = $messages.': '.implode('; ', array_map(fn (array $item): string => self::customer($item['appointment_id']).' '.self::spoken($item['starts_at'], $timezone), $moved))
            .'. Domluvené termíny platí, dokud zákazník nový nepotvrdí.';

        return $skipped === [] ? $note
            : $note.' Beze změny zůstaly: '.implode(' ', array_map(fn (array $item): string => self::customer($item['appointment_id']).': '.$item['reason'], $skipped));
    }

    private static function spoken(string $startsAt, Timezone $timezone): string
    {
        $at = IsoTimeRange::instant($startsAt);

        return $at === null ? '' : SpokenTime::on($at, $timezone);
    }

    private static function customer(string $appointmentId): string
    {
        $appointment = Appointment::query()->find($appointmentId);
        $person = $appointment === null ? null : Person::query()->find(JobCustomer::of($appointment->job_id));

        return $person?->shownName() ?? 'zákazník beze jména';
    }
}
