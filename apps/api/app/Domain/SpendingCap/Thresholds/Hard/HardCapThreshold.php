<?php

namespace App\Domain\SpendingCap\Thresholds\Hard;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\Spending\SpendCapAlarms;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Skips\ReducedMode\ReducedModeSkip;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Domain\SpendingCap\Thresholds\SpendThreshold;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * Tvrdý strop útraty (`ai.spending_caps.hard_crowns`, 300 Kč): firma přejde do úsporného režimu
 * s důvodem `hard_cap` (jediný přepínač {@see SwitchReducedMode}, přepíná jen systém) a provozovatel
 * dostane alarm. Začátkem dalšího měsíce se firma vrátí sama (#1118).
 *
 * Firma v úsporném režimu z jiného důvodu (konec zkušebního období, neprošlá platba) v něm zůstane,
 * důvod z útraty ho nepřepíše; alarm říká, v jakém důvodu firma je. Větu jí hlídání nepošle.
 */
final readonly class HardCapThreshold implements SpendThreshold
{
    public const string NAME = 'hard_cap';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function hellers(): int
    {
        return Config::integer('ai.spending_caps.hard_crowns') * 100;
    }

    public function reached(string $companyId, LocalDate $month, int $hellers): void
    {
        // Firma už v úsporném režimu (z jakéhokoli důvodu): bez přepnutí, ať každé další volání modelu
        // nezapíše prázdný příkaz. Alarm s jejím důvodem jde provozovateli nejvýš jednou za měsíc.
        $current = CompanyContext::run($companyId, fn () => Company::current()->mode_reason);
        if ($current !== null) {
            SpendCapAlarms::hardCapReached($companyId, (string) $month, $hellers, $current);

            return;
        }
        // Přepnutí jen v měsíci útraty, ověřené pod zámkem firmy: job z konce měsíce nepřepne firmu na celý další.
        $result = $this->actions->run(Actor::system($companyId), SwitchReducedMode::enter(HardCapReason::NAME, $month));
        if (! $result->ok()) {
            throw new RuntimeException("Firma {$companyId} nepřešla po tvrdém stropu do úsporného režimu: {$result->reason}");
        }
        $reason = $result->data['reason'] ?? null;
        SpendCapAlarms::hardCapReached($companyId, (string) $month, $hellers, is_string($reason) ? $reason : null);
    }

    /**
     * Věta slibuje, co od tvrdého stropu dělá tah zákazníka ({@see ReducedModeSkip}, #1121): zákazník dostane
     * jednou za den potvrzení příjmu ({@see ReceiptConfirmationTemplate}) a řemeslník předání jeho zprávy.
     */
    public function notice(AssistantPersona $persona): string
    {
        $you = $persona->tradesmanAddress->pick('ti', 'vám');

        return $this->monthlyShare($this->hellers()).", takže do konce měsíce zákazníkům jen potvrdím příjem zpráv a předám {$you} je; začátkem dalšího měsíce zase pojedu naplno.";
    }

    /**
     * Začátek věty oznámení: kolik procent měsíčního objemu (tvrdého stropu) útrata `$hellers` je,
     * dolů na celé procento. Firmě se částky neříkají, jen procenta (zakladatel 17. 11. 2026, #1120).
     */
    public function monthlyShare(int $hellers): string
    {
        return sprintf('Z mého měsíčního objemu je tenhle měsíc pryč už %d %%', intdiv($hellers * 100, $this->hellers()));
    }
}
