<?php

namespace App\Domain\Proposals\Types\Notice;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\CarriesEnquiryType;
use App\Domain\Proposals\Types\InformsOnly;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\RoomReturn;
use App\Domain\Proposals\Types\Settlement;
use Illuminate\Database\Eloquent\Builder;

/**
 * Oznámení: jen informace pro řemeslníka (`{"text": …}`). Odpovědí je „beru na vědomí“
 * (`{"acknowledged": true}`); bez ní se nic nepřipomíná a nic se neprovede. Nepovinné
 * `customer_input_id` odkazuje na zprávu zákazníka, o které oznámení je (#856); výpis z něj složí
 * `customer_message` stejně jako u předání. Oznámení bez odkazu zůstává jen větou.
 *
 * Nepovinné `job_id` dělá z oznámení kartu poptávky té zakázky (CONTEXT: Karta poptávky, #1198): věta je jen
 * nadpis pro telefon, fakta ze záznamů a zápis poptávky k ní výpis pro aplikaci skládá při každém čtení
 * ({@see self::enquiryJob()}), takže se karta doplňuje na místě. Zakládá ji konec tahu zákazníka.
 *
 * Oznámení nečeká na rozhodnutí (#1822, zakladatel 6. 12. 2026: „Ne, stačí zobrazit“): {@see InformsOnly}. Platí pro každé,
 * i pro kartu poptávky (`job_id`, doplňuje se na místě dál) a oznámení o domluveném termínu; čekají jen otázky a schválení.
 */
final readonly class NoticeType implements CarriesEnquiryType, InformsOnly
{
    public const string NAME = 'notice';

    /** Pole obsahu s odkazem na zprávu zákazníka. */
    public const string CUSTOMER_INPUT = 'customer_input_id';

    /** Pole obsahu se zakázkou karty poptávky (#1198). */
    public const string JOB = 'job_id';

    /** Pole obsahu s lidmi, o kterých text je a z předmětu oznámení neplynou: Bára podle něj ví, o koho jde, a výmaz člověka text najde (ADR 0040). */
    public const string PEOPLE = 'person_ids';

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $payload, SubjectRef $subject): void
    {
        PayloadSchema::only($payload, self::shape(), 'invalid_payload');
        PayloadFields::text($payload, 'text', 'invalid_payload');
        if (array_key_exists(self::CUSTOMER_INPUT, $payload)) {
            PayloadFields::id($payload, self::CUSTOMER_INPUT, 'invalid_payload');
        }
        if (array_key_exists(self::JOB, $payload)) {
            PayloadFields::id($payload, self::JOB, 'invalid_payload');
        }
        if (array_key_exists(self::PEOPLE, $payload)) {
            foreach (PayloadFields::texts($payload, self::PEOPLE, 'invalid_payload') as $person) {
                PayloadFields::id(['id' => $person], 'id', 'invalid_payload');
            }
        }
    }

    /**
     * Oznámení s `job_id` je kartou poptávky té zakázky; ostatní oznámení poptávku nenesou, ani s termínem (#1198).
     * Zakázku nese i oznámení o termínu, který Bára rovnou domluvila (#1794): řemeslník dostane zakázku, adresu a kontakt.
     */
    public function enquiryJob(Proposal $proposal): ?string
    {
        $jobId = $proposal->payload[self::JOB] ?? null;

        return is_string($jobId) ? strtolower($jobId) : null;
    }

    public function informing(Builder $query): void
    {
        $query->where('type', self::NAME);
    }

    public function informs(Proposal $proposal): bool
    {
        return true;
    }

    public function payloadSchema(string $object): string
    {
        return PayloadSchema::json(self::shape());
    }

    /**
     * Tvar obsahu: schéma pro kontrakt i seznam polí pro validaci.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function shape(): array
    {
        return PayloadSchema::object(['text' => PayloadSchema::TEXT], [self::CUSTOMER_INPUT => PayloadSchema::ID, self::JOB => PayloadSchema::ID, self::PEOPLE => PayloadSchema::listOf(PayloadSchema::ID)]);
    }

    public function signable(): bool
    {
        return false;
    }

    public function requiresSignature(array $payload): bool
    {
        return false;
    }

    public function followUp(): ?string
    {
        return null;
    }

    public function answer(Proposal $proposal, array $answer): Answer
    {
        PayloadFields::only($answer, ['acknowledged'], [], 'invalid_answer');
        if ($answer['acknowledged'] !== true) {
            throw new Rejection('invalid_answer', 'Oznámení jde jen vzít na vědomí.');
        }

        return new Answer(['acknowledged' => true]);
    }

    public function answerOptions(Proposal $proposal): AnswerOptions
    {
        return new AnswerOptions([['acknowledged' => true]]);
    }

    public function appointmentIds(Proposal $proposal): array
    {
        return $proposal->subject_type === AppointmentSubject::NAME ? [$proposal->subject_id] : [];
    }

    /**
     * @throws Rejection
     */
    public function customerInputId(Proposal $proposal): ?string
    {
        return PayloadFields::id($proposal->payload, self::CUSTOMER_INPUT, 'invalid_payload', nullable: true);
    }

    public function settle(Proposal $proposal): Settlement
    {
        return new Settlement(SettlementOutcome::Answered);
    }

    /** Oznámení říká, co se stalo, a to platí dál. */
    public function onRoomReturn(Proposal $proposal): RoomReturn
    {
        return RoomReturn::keep();
    }
}
