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
 * Upomínka v katalogu myšlení jen pro testy: slibující šablona v oblasti zpráv (`messages`) bez tvrzení
 * ({@see ReminderTemplate}). TODO(#53): skutečnou upomínku a její nabídku myšlení přinese #53, pak test
 * přejde na ni a tahle nabídka zmizí.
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

    public function messageKey(array $ids, string $key): string
    {
        return $key;
    }
}
