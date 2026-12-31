<?php

namespace App\Domain\Proposals\Types\Notice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\TradesmanNotices;
use Closure;

/**
 * Zpráva řemeslníkovi (`notice`) z konzumenta událostí, jedna na klíč: když se událost zpracuje znovu,
 * druhá nevznikne. Jediné místo toho pravidla pro hlášení, že něco zákazníkovi neodešlo (#673, #810, #1072).
 * Jiná doména ji zakládá přes port {@see TradesmanNotices} (#83).
 */
final readonly class NoticeOnce implements TradesmanNotices
{
    public function __construct(private Actions $actions, private ConsumerActions $consumerActions) {}

    public function raise(string $companyId, string $subjectType, string $subjectId, string $key, About $about, Closure $text, array $people = []): void
    {
        $actor = Actor::system($companyId);

        // Text je z dnešního jména a persony: stejný klíč s jiným textem by byl konflikt a zasekl konzumenta.
        if ($this->actions->completed($actor, RaiseProposal::class, $key) !== null) {
            return;
        }
        $body = $text();
        if ($body === null) {
            return;
        }

        // Jméno v textu návrhu i ve vstupu `RaiseProposal` smaže výmaz člověka (`ProposalsErasureStep`, ADR 0040).
        $this->consumerActions->run($actor, new RaiseProposal(NoticeType::NAME, $subjectType, $subjectId, ['text' => $body, ...($people === [] ? [] : [NoticeType::PEOPLE => $people])], $key, about: $about), $key);
    }

    public function forJobOrRoom(?string $jobId, ?string $roomId, string $text, string $key, About $about): ?RaiseProposal
    {
        $subject = match (true) {
            $jobId !== null => [JobSubject::NAME, $jobId],
            $roomId !== null => [RoomSubject::NAME, $roomId],
            default => null,
        };

        return $subject === null ? null : new RaiseProposal(NoticeType::NAME, $subject[0], $subject[1], ['text' => $text], $key, about: $about);
    }
}
