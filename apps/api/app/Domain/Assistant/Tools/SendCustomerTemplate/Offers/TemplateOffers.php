<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers;

use App\Domain\Assistant\Modes\Watcher\TemplateOffersServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Šablony, které smí poslat myšlení (pod {@see TemplateOffersServiceProvider::TEMPLATE_OFFERS}, #227).
 *
 * @extends NamedRegistry<TemplateOffer>
 */
final class TemplateOffers extends NamedRegistry
{
    /**
     * Všechny druhy tvrzení, které šablony chtějí, bez opakování a v abecedním pořadí (výčet ve schématu nástroje).
     *
     * @return list<string>
     */
    public function claimKinds(): array
    {
        $kinds = array_values(array_unique(array_merge(...array_map(fn (TemplateOffer $offer): array => $offer->claimKinds(), $this->all()))));
        sort($kinds);

        return $kinds;
    }

    protected function kind(): string
    {
        return 'Šablona myšlení';
    }

    protected function type(): string
    {
        return TemplateOffer::class;
    }
}
