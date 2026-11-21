<?php

namespace Tests\Support\Assistant;

use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffers;
use App\Domain\Assistant\Tools\TurnTools;

/**
 * Nabídka slibující šablony (`still_confirming`) v katalogu myšlení jen pro test (#227, review #1261 S4): pojistka
 * zařazení šablony musí slibující šablonu odmítnout, i když ji katalog nabídne. Tvrzení nechce, takže na kontrolu
 * zařazení test dojde bez termínu.
 */
final readonly class PromisingTemplateOffer implements TemplateOffer
{
    /** Přidá nabídku do katalogu; registr, nástroje i režimy, které ho už načetly, se sestaví znovu. */
    public static function register(): void
    {
        app()->tag([self::class], AssistantServiceProvider::TEMPLATE_OFFERS);
        foreach ([TemplateOffers::class, TurnTools::class, TurnModes::class] as $resolved) {
            app()->forgetInstance($resolved);
        }
    }

    public function name(): string
    {
        return StillConfirmingTemplate::NAME;
    }

    public function description(): string
    {
        return 'testovací slibující šablona';
    }

    public function claimKinds(): array
    {
        return [];
    }

    public function claims(array $ids, array $focus): array
    {
        return [];
    }

    public function messageKey(array $ids, string $key): string
    {
        return $key;
    }
}
