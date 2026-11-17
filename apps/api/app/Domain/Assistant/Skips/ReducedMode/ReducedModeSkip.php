<?php

namespace App\Domain\Assistant\Skips\ReducedMode;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Modes\Customer\CustomerMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCap;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCapState;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Skips\TurnSkip;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Support\Tenancy\CompanyContext;

/**
 * Úsporný režim a tvrdý strop útraty (CONTEXT: Úsporný režim, návrh §1.6; #1121): parťák zákazníkům jen potvrzuje
 * příjem a model nevolá. Tah zákazníka skončí zálohou {@see FallbackReason::ReducedMode}: zákazník dostane potvrzení
 * příjmu ({@see ReceiptConfirmationTemplate}) a řemeslník předání, takže zpráva zákazníka se neztratí.
 *
 * Platí pro úsporný režim s jakýmkoli důvodem (`hard_cap`, `trial_end`, `payment_failed`): CONTEXT ho popisuje
 * stejně pro všechny. A platí i pro útratu nad tvrdým stropem, dokud ji přepínač ještě nepřevedl do úsporného
 * režimu ({@see SpendingCap}, `Hard`): model nad stropem se nevolá ani v té chvíli. Neznámá útrata (chybí kurz)
 * je `Soft`, zákazník tedy odpověď dostane (rozhodnutí manažera v review #1129).
 *
 * Týká se tahů `customer` a `phone`, i navazujících: ani ty model nezavolají, zákazník od nich nic nedostane
 * (zdroj šablonu při záloze nepouští) a předání řekne řemeslníkovi, že na jeho slova zákazník odpověď nemá.
 * Tahy `watcher` hlídají stráže podnětů, `tradesman` a ostatní se pojistky netýkají.
 *
 * Stav čte při každém pokusu: tah převzatý po pádu, mezitím co se firma vrátila z úsporného režimu, model
 * zavolá. Zákazník i tak dostane nejvýš jednu zprávu tahu (invariant §1.3, {@see CustomerMode::notifiesCustomer()}).
 */
final readonly class ReducedModeSkip implements TurnSkip
{
    /** Režimy, ve kterých parťák mluví se zákazníkem. */
    private const array MODES = [AssistantMode::Customer, AssistantMode::Phone];

    public function __construct(private SpendingCap $cap) {}

    public function name(): string
    {
        return 'reduced_mode';
    }

    public function reason(AssistantTurn $turn): ?FallbackReason
    {
        if (! in_array($turn->mode, self::MODES, true)) {
            return null;
        }
        $receiptOnly = CompanyContext::run($turn->companyId, fn (): bool => Company::query()->findOrFail($turn->companyId)->mode === CompanyMode::Reduced
            || $this->cap->state($turn->companyId) === SpendingCapState::Hard);

        return $receiptOnly ? FallbackReason::ReducedMode : null;
    }
}
