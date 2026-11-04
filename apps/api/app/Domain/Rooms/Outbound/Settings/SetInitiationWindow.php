<?php

namespace App\Domain\Rooms\Outbound\Settings;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Company\Company;
use App\Support\Time\WorkingHours;
use InvalidArgumentException;

/**
 * Řemeslník nastaví, kdy parťák smí zákazníkům sám psát (tiché hodiny jsou mimo okno). Parťák
 * si okno sám nezmění (rozhodnutí manažera k #36 z ADR 0033): jiného aktéra než řemeslníka
 * akce odmítne. Pevnou zeď 22:00–06:00 nastavení nepřebije, platí vždy. Okno je týden ve tvaru
 * {@see WorkingHours}. Napojení na větu (dohoda, #260 a #261; #42) a seznámení (#75) přijde
 * v jejich ticketech.
 */
final readonly class SetInitiationWindow implements Action, AlwaysConfirm, ConcernsNoCustomer
{
    /**
     * @param  array<mixed>  $week  ISO den (1 = pondělí) => úseky [['09:00', '18:00'], …]
     */
    public function __construct(public array $week) {}

    public function handle(ActionContext $context): array
    {
        OutboundSettingsWrite::tradesmanOnly($context);
        try {
            $week = WorkingHours::fromArray(Company::current()->timezone, $this->week)->toArray();
        } catch (InvalidArgumentException $e) {
            throw new Rejection('invalid_initiation_window', $e->getMessage());
        }
        $settings = OutboundSettingsWrite::locked($context);
        $settings->initiation_window = $week;

        return OutboundSettingsWrite::save($context, $settings);
    }
}
