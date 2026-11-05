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
 * Uloží větu o změnách, kterou tah `tradesman` připravil předem (#461), pro rozhovor uživatele
 * s otiskem změn, nad kterými vznikla; nahradí předchozí. Pokus musí být zarezervovaný
 * ({@see ReserveChangeSentence}). Volá ho {@see PreparedSentences}; píše jen systém.
 *
 * Text věty jmenuje lidi, a proto je soukromá vlastnost: do vstupu příkazu
 * (`action_invocations.input`, jen veřejné vlastnosti) se nedostane a výmaz člověka ho tam
 * nemusí redigovat (ADR 0040).
 *
 * Třída rizika: zápis bez dopadu ven (`Free`); strana zákazníka do rozhovoru řemeslníka nesahá
 * nikdy (`CustomerNever`).
 */
final readonly class KeepChangeSentence implements Action, CustomerNever, Free
{
    public function __construct(
        public string $userId,
        public string $fingerprint,
        private string $sentence,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $row = LockedSentence::of($context, $this->userId);
        if (! $row->exists) {
            throw new Rejection('not_reserved', 'Větu o změnách lze uložit jen po zarezervovaném pokusu.');
        }
        $row->fill(['fingerprint' => $this->fingerprint, 'sentence' => $this->sentence, 'prepared_at' => now()])->save();

        return [];
    }
}
