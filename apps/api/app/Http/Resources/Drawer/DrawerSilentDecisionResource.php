<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Assistant\Thinking\ThinkingLog;
use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Http\Resources\Rooms\RoomResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/**
 * Jedno mlčení nebo „podívám se znovu“ v rozbaleném dni (#197): nad kým Bára zvažovala a jak rozhodla.
 *
 * @property array{decision: Decision, room: array{room_id: string, customer: Person|null}|null} $resource
 *
 * @phpstan-import-type Decision from ThinkingLog
 */
final class DrawerSilentDecisionResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, at: string, kind: string, reason: string, note: string|null, revisit_at: string|null, subject_type: string, subject_id: string, room_id: string|MissingValue, customer: array<string, mixed>|MissingValue} */
    public function toArray(Request $request): array
    {
        $decision = $this->resource['decision'];
        $room = $this->resource['room'];
        $customer = $room['customer'] ?? null;
        $fields = self::decision($decision, Company::current()->timezone->name);

        return [
            'id' => $decision['id'],
            /** Kdy rozhodla (ISO 8601 v pásmu firmy, jako `at` kroku). */
            'at' => $fields['at'],
            /** `silent` (mlčí) nebo `revisit` (podívá se znovu). */
            'kind' => $fields['kind'],
            /** Důvod ze stálého výčtu (`nothing_new`, `already_handled`, `waiting_for_customer`, `waiting_for_tradesman`, `outside_hours`, `agreement_forbids`, `no_decision`, `other`). */
            'reason' => $fields['reason'],
            /** @var string|null */
            'note' => $fields['note'],
            /**
             * U `revisit` okamžik, kdy se Bára podívá znovu (ISO 8601 v pásmu firmy); jinak `null`.
             *
             * @var string|null
             */
            'revisit_at' => $fields['revisit_at'],
            /** Nad čím zvažovala: `room` (člověk), `job` (zakázka) nebo `company` (porada nad firmou). */
            'subject_type' => $decision['subject_type'],
            'subject_id' => $decision['subject_id'],
            /**
             * Aktuální místnost zákazníka, kterého se zvažování týkalo; chybí u firmy a u subjektu bez zákazníka.
             *
             * @var string
             *
             * @optional
             */
            'room_id' => $room === null ? new MissingValue : $room['room_id'],
            'customer' => $customer === null ? new MissingValue : RoomResource::person($customer),
        ];
    }

    /**
     * Rozhodnutí myslícího tahu, jak ho nese i krok deníku: kdy padlo (ISO 8601 v pásmu firmy, jako `at` kroku), druh (`acted`, `revisit`,
     * `silent`), důvod ze stálého výčtu (`nothing_new`, `waiting_for_customer`…), poznámka a u `revisit` okamžik,
     * kdy se Bára podívá znovu.
     *
     * @param  Decision  $decision
     * @param  string  $timezone  pásmo firmy
     * @return array{at: string, kind: string, reason: string, note: string|null, revisit_at: string|null}
     */
    public static function decision(array $decision, string $timezone): array
    {
        return [
            'at' => $decision['decided_at']->setTimezone($timezone)->toIso8601String(),
            'kind' => $decision['kind'],
            'reason' => $decision['reason'],
            'note' => $decision['note'],
            'revisit_at' => $decision['revisit_at']?->setTimezone($timezone)->toIso8601String(),
        ];
    }
}
