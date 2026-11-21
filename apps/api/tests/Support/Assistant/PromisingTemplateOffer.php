<?php

namespace Tests\Support\Assistant;

use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;

/**
 * Nabídka slibující šablony (`still_confirming`) v katalogu myšlení jen pro test (#227, review #1261 S4): pojistka
 * zařazení šablony musí slibující šablonu odmítnout, i když ji katalog nabídne. Tvrzení nechce, takže na kontrolu
 * zařazení test dojde bez termínu.
 */
final readonly class PromisingTemplateOffer implements TemplateOffer
{
    public static function register(): void
    {
        app()->tag([self::class], AssistantServiceProvider::TEMPLATE_OFFERS);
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
