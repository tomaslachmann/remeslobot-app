<?php

namespace App\Domain\Rooms\Outbound\Settings;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Events\OutboundSettingsChanged;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Support\Database\TransactionLock;

/**
 * Řemeslník odpověděl, jestli jeho výslovný zákaz víkendu v okně zpráv platí i pro připomínky
 * termínů ({@see WeekendWindow}). Odpověď se pamatuje jako privilegium firmy (zakladatel
 * 3. 11. 2026: „privilegia davame vpodstate na vse“). Mění ji jen řemeslník, stejně jako okno.
 * TODO(#194): přesunout do trvalého místa pro dohody a privilegia.
 */
final readonly class SetWeekendReminders implements Action
{
    public function __construct(public bool $allowed) {}

    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman) {
            throw new Rejection('tradesman_only', 'Kdy smí parťák psát zákazníkům, mění jen řemeslník.');
        }
        TransactionLock::acquire('outbound_settings', $context->companyId());
        $settings = OutboundSettings::query()->first()
            ?? new OutboundSettings(['initiation_window' => InitiationWindow::default(Company::current()->timezone)->toArray(), 'version' => 1]);

        if ($settings->exists && $settings->weekend_reminders === $this->allowed) {
            return ['outbound_settings_id' => $settings->id, 'version' => $settings->version];
        }
        if ($settings->exists) {
            AggregateVersion::advance($settings, $settings->version);
        }
        $settings->weekend_reminders = $this->allowed;
        $settings->save();
        $context->record(OutboundSettingsChanged::class, $settings->id, ['version' => $settings->version]);

        return ['outbound_settings_id' => $settings->id, 'version' => $settings->version];
    }
}
