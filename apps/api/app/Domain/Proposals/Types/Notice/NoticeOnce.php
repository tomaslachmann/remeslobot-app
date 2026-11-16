<?php

namespace App\Domain\Proposals\Types\Notice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Proposals\Actions\RaiseProposal;
use Closure;

/**
 * Zpráva řemeslníkovi (`notice`) z konzumenta událostí, jedna na klíč: když se událost zpracuje znovu,
 * druhá nevznikne. Jediné místo toho pravidla pro hlášení, že něco zákazníkovi neodešlo (#673, #810, #1072).
 */
final readonly class NoticeOnce
{
    public function __construct(private Actions $actions, private ConsumerActions $consumerActions) {}

    /**
     * Položí zprávu nad subjektem `$subjectType`/`$subjectId` pod klíčem `$key`, pokud tam ještě není. Text
     * dodá `$text` až potom; `null` = zpráva nevznikne.
     *
     * @param  Closure(): ?string  $text
     */
    public function raise(string $companyId, string $subjectType, string $subjectId, string $key, Closure $text): void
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

        // TODO(#296): jméno v textu návrhu i ve vstupu `RaiseProposal` smaže až redakce při výmazu člověka (ADR 0040).
        $this->consumerActions->run($actor, new RaiseProposal(NoticeType::NAME, $subjectType, $subjectId, ['text' => $body], $key), $key);
    }
}
