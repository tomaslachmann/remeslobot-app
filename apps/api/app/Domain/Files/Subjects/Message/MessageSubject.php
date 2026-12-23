<?php

namespace App\Domain\Files\Subjects\Message;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Files\Subjects\ErasedWithPerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\PersonErasure\ExchangedMessages;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as FilesQuery;

/**
 * Soubor zprávy. Zápis zamkne zprávu `FOR SHARE`, takže souběžný výmaz člověka (#1569) počká a soubor uvidí, nebo
 * počká zápis a zprávu už nenajde. Ke zprávě vymazaného v místnosti jiného zákazníka, ze které zůstal jen řádek, se
 * soubor odmítne (`person_erased`).
 */
final class MessageSubject implements ErasedWithPerson
{
    public function name(): string
    {
        return 'message';
    }

    /** @throws Rejection */
    public function exists(string $id): bool
    {
        try {
            $message = AggregateLookup::shared(RoomMessage::class, $id);
        } catch (ModelNotFoundException) {
            return false;
        }
        if (ExchangedMessages::withErased($message)) {
            throw new Rejection(UnmergedPerson::ERASED, 'Údaje člověka, který zprávu psal, jsou vymazané, soubor k ní uložit nejde.');
        }

        return true;
    }

    public function jobId(string $id): ?string
    {
        $jobId = RoomMessage::query()->whereKey($id)->value('job_id');

        return is_string($jobId) ? $jobId : null;
    }

    public function idsOfJob(string $jobId): Builder
    {
        return RoomMessage::query()->where('job_id', $jobId)->select('id');
    }

    public function customerId(string $id): ?string
    {
        return RoomCustomer::ofMessage($id);
    }

    /** Zprávy z místnosti člověka v tu chvíli už neexistují; jiný důvod, proč zpráva chybí, není, zprávy maže jen výmaz. */
    public function whereErased(FilesQuery $files, array $personIds): void
    {
        $files->whereIn('subject_id', ExchangedMessages::of($personIds)->select('id'))
            ->orWhereNotExists(RoomMessage::query()->whereColumn('room_messages.id', 'files.subject_id')->select('id')->toBase());
    }

    public function keptByRetention(): bool
    {
        return false;
    }
}
