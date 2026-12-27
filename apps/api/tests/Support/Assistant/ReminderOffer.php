<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\Modes\Watcher\TemplateOffersServiceProvider;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffers;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomsServiceProvider;
use Tests\Support\Outbound\ReminderTemplate;

/**
 * Slibující šablona v oblasti zpráv (`messages`) v katalogu myšlení jen pro testy: bez tvrzení ({@see ReminderTemplate}),
 * takže test nepotřebuje vystavenou fakturu jako skutečná připomínka platby (`InvoiceReminderOffer`, #53).
 */
final readonly class ReminderOffer implements TemplateOffer
{
    /** Zaregistruje šablonu i nabídku; registry a nástroje tahu, které už vznikly, se složí znovu. */
    public static function register(): void
    {
        app()->tag([ReminderTemplate::class], RoomsServiceProvider::TEMPLATES);
        app()->tag([self::class], TemplateOffersServiceProvider::TEMPLATE_OFFERS);
        foreach ([MessageTemplates::class, TemplateOffers::class, TurnTools::class] as $resolved) {
            app()->forgetInstance($resolved);
        }
    }

    public function name(): string
    {
        return ReminderTemplate::NAME;
    }

    public function description(): string
    {
        return 'upomínka nabídky (jen test)';
    }

    public function claimKinds(): array
    {
        return [];
    }

    public function claims(array $ids, array $focus): array|string
    {
        return [];
    }

    public function jobId(array $ids): ?string
    {
        return null;
    }

    public function messageKey(array $ids, string $key): string
    {
        return $key;
    }
}
