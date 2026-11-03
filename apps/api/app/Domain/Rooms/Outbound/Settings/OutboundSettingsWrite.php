<?php

namespace App\Domain\Rooms\Outbound\Settings;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Events\OutboundSettingsChanged;
use App\Support\Database\TransactionLock;

/**
 * Společná kostra zápisu nastavení odchozích zpráv (okno, privilegia): mění ho jen řemeslník,
 * pod zámkem firmy, a firma bez řádku dostane řádek s výchozím oknem. Akce řeší jen svou změnu.
 */
final class OutboundSettingsWrite
{
    /** Kdy smí parťák psát zákazníkům, mění jen řemeslník; parťák si to sám nezmění (ADR 0033). */
    public static function tradesmanOnly(ActionContext $context): void
    {
        if ($context->actor->kind !== ActorKind::Tradesman) {
            throw new Rejection('tradesman_only', 'Kdy smí parťák psát zákazníkům, mění jen řemeslník.');
        }
    }

    /** Řádek nastavení firmy pod zámkem; když ještě není, nový s výchozím oknem (neuložený). */
    public static function locked(ActionContext $context): OutboundSettings
    {
        TransactionLock::acquire('outbound_settings', $context->companyId());

        return OutboundSettings::query()->first()
            ?? new OutboundSettings(['initiation_window' => InitiationWindow::default(Company::current()->timezone)->toArray(), 'version' => 1]);
    }

    /**
     * Uloží změnu (posun verze, událost); nastavení beze změny nechá být.
     *
     * @return array{outbound_settings_id: string, version: int}
     */
    public static function save(ActionContext $context, OutboundSettings $settings): array
    {
        if ($settings->exists && ! $settings->isDirty()) {
            return ['outbound_settings_id' => $settings->id, 'version' => $settings->version];
        }
        if ($settings->exists) {
            AggregateVersion::advance($settings, $settings->version);
        }
        $settings->save();
        $context->record(OutboundSettingsChanged::class, $settings->id, ['version' => $settings->version]);

        return ['outbound_settings_id' => $settings->id, 'version' => $settings->version];
    }
}
