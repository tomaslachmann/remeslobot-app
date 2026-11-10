<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Recollection;
use App\Domain\Memories\Recall\Recollections;
use App\Domain\Memories\Recall\Touched;

/**
 * Vybavování z paměti, kterou Bára drží (#915, #902): posluchače řekne režim tahu, co před ním smí
 * zaznít, hlídá paměť sama ({@see Recollections}). Platnost se čte k začátku tahu, stejně jako
 * scénář a tón, aby se kontext tahu při obnovení nezměnil.
 *
 * Paměť Šuplík nezná: který druh záznamu je který subjekt paměti, říká tahle strana
 * ({@see SUBJECTS}). Nový subjekt, ke kterému se má paměť vybavovat při dotyku, sem přidá řádek.
 */
final readonly class HeldMemoryRecall implements MemoryRecall
{
    /** Druh záznamu šuplíku => subjekt paměti, o kterém záznam je. */
    private const array SUBJECTS = [
        PeopleRecordKind::NAME => MemorySubject::Person,
        JobsRecordKind::NAME => MemorySubject::Job,
    ];

    public function __construct(
        private TurnModes $modes,
        private Recollections $recollections,
    ) {}

    /** Adresa záznamu šuplíku, o kterém paměť je: {@see SUBJECTS} opačným směrem. */
    public static function addressOf(Touched $subject): RecordAddress
    {
        return new RecordAddress((string) array_search($subject->subject, self::SUBJECTS, true), $subject->id);
    }

    public function standing(AssistantTurn $turn): Recollection
    {
        return $this->recollections->standing($this->audience($turn), $turn->startedAt);
    }

    public function subjects(RecordAddress ...$touched): array
    {
        $subjects = [];
        foreach ($touched as $address) {
            if (isset(self::SUBJECTS[$address->kind])) {
                $subjects[$address->toString()] = $address;
            }
        }

        return array_values($subjects);
    }

    public function alreadyRead(RecordAddress ...$touched): array
    {
        return array_values(array_map(
            fn (RecordAddress $address): string => $address->id,
            array_filter($touched, fn (RecordAddress $address): bool => $address->kind === MemoriesRecordKind::NAME),
        ));
    }

    public function about(AssistantTurn $turn, array $subjects, array $except): Recollection
    {
        $touched = array_map(fn (RecordAddress $address): Touched => new Touched(self::SUBJECTS[$address->kind], $address->id), $this->subjects(...$subjects));

        return $this->recollections->about($this->audience($turn), $turn->startedAt, $touched, $except);
    }

    public function stillHeld(AssistantTurn $turn, array $ids): array
    {
        return $this->recollections->stillHeld($this->audience($turn), $turn->startedAt, $ids);
    }

    private function audience(AssistantTurn $turn): MemoryAudience
    {
        return $this->modes->of($turn->mode)->memoryAudience($turn);
    }
}
