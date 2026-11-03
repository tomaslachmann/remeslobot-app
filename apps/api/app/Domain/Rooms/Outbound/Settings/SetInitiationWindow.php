<?php

namespace App\Domain\Rooms\Outbound\Settings;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Events\OutboundSettingsChanged;
use App\Support\Database\TransactionLock;
use App\Support\Time\WorkingHours;
use InvalidArgumentException;

/**
 * Řemeslník nastaví, kdy parťák smí zákazníkům sám psát (tiché hodiny jsou mimo okno). Parťák
 * si okno sám nezmění (rozhodnutí manažera k #36 z ADR 0033): jiného aktéra než řemeslníka
 * akce odmítne. Pevnou zeď 22:00–06:00 nastavení nepřebije, platí vždy. Okno je týden ve tvaru
 * {@see WorkingHours}. Napojení na větu (#57, #42) a seznámení (#75) přijde v jejich ticketech.
 */
final readonly class SetInitiationWindow implements Action
{
    /**
     * @param  array<mixed>  $week  ISO den (1 = pondělí) => úseky [['09:00', '18:00'], …]
     */
    public function __construct(public array $week) {}

    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman) {
            throw new Rejection('tradesman_only', 'Kdy smí parťák psát zákazníkům, mění jen řemeslník.');
        }
        try {
            $week = WorkingHours::fromArray(Company::current()->timezone, $this->week)->toArray();
        } catch (InvalidArgumentException $e) {
            throw new Rejection('invalid_initiation_window', $e->getMessage());
        }
        TransactionLock::acquire('outbound_settings', $context->companyId());
        $settings = OutboundSettings::query()->first();

        if ($settings === null) {
            $settings = OutboundSettings::query()->create(['initiation_window' => $week, 'version' => 1]);
        } elseif ($settings->initiation_window !== $week) {
            AggregateVersion::advance($settings, $settings->version);
            $settings->initiation_window = $week;
            $settings->save();
        } else {
            return ['outbound_settings_id' => $settings->id, 'version' => $settings->version];
        }
        $context->record(OutboundSettingsChanged::class, $settings->id, ['version' => $settings->version]);

        return ['outbound_settings_id' => $settings->id, 'version' => $settings->version];
    }
}
