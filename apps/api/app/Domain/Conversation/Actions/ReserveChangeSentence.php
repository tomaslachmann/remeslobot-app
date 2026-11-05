<?php

namespace App\Domain\Conversation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Conversation\Changes\Prepared\LockedSentence;
use App\Domain\Conversation\Changes\Prepared\PreparedSentences;

/**
 * Před voláním modelu zarezervuje pokus o větu o změnách (#461) v den firmy `$attemptedOn`:
 * do denního stropu `$limit` se počítá každý pokus, i ten, kterému model větu nevrátí nebo selže.
 * Nad stropem pokus odmítne (`daily_limit`) a řemeslník dostane větu z kódu. Volá ji
 * {@see PreparedSentences}; píše jen systém.
 *
 * Třída rizika: zápis bez dopadu ven (`Free`); strana zákazníka do rozhovoru řemeslníka nesahá
 * nikdy (`CustomerNever`).
 */
final readonly class ReserveChangeSentence implements Action, CustomerNever, Free
{
    public function __construct(
        public string $userId,
        public string $attemptedOn,
        public int $limit,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $row = LockedSentence::of($context, $this->userId);
        $sameDay = $row->exists && $row->attempted_on === $this->attemptedOn;
        if ($sameDay && $row->attempts >= $this->limit) {
            throw new Rejection('daily_limit', 'Pokusů o větu o změnách bylo dnes dost, platí věta z kódu.');
        }
        $row->fill(['attempted_on' => $this->attemptedOn, 'attempts' => $sameDay ? $row->attempts + 1 : 1])->save();

        return ['attempts' => $row->attempts];
    }
}
