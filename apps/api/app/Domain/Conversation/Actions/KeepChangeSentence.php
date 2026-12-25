<?php

namespace App\Domain\Conversation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ForgetsRefusedInput;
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
 * Text věty jmenuje lidi a jako celý vstup příkazu je i v `action_invocations.input`, bez vazby na
 * člověka (ADR 0040).
 *
 * Výmaz kohokoli ve firmě plošně smaže věty firmy i vstupy všech `KeepChangeSentence` (krok `assistant_derived_texts`,
 * #1570); podle jména hledat nejde (ADR 0041). Věta, která se neuložila (výmaz mezitím smazal rezervaci), ve vstupu
 * nezůstane ({@see ForgetsRefusedInput}).
 *
 * Třída rizika: zápis bez dopadu ven (`Free`); strana zákazníka do rozhovoru řemeslníka nesahá
 * nikdy (`CustomerNever`).
 */
final readonly class KeepChangeSentence implements Action, CustomerNever, ForgetsRefusedInput, Free
{
    public function __construct(
        public string $userId,
        public string $fingerprint,
        public string $sentence,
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
