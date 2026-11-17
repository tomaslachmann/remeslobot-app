<?php

namespace App\Domain\Push;

/**
 * Oznámení pro telefon v kanonickém tvaru nezávislém na poskytovateli. Tvar API APNs a FCM
 * skládají jen jejich adaptéry.
 *
 * `collapseKey` je klíč, pod kterým novější oznámení na telefonu nahradí starší (seskupení podle
 * zákazníka, nástupce otázky). `category` jmenuje sadu akcí, kterou aplikace registruje; `actions`
 * jsou akce konkrétního oznámení; `data` jsou hodnoty pro aplikaci (jen text).
 */
final readonly class PushMessage
{
    /**
     * @param  list<array{id: string, title: string}>  $actions
     * @param  array<string, string>  $data
     */
    public function __construct(
        public string $title,
        public string $body,
        public string $collapseKey,
        public string $category,
        public array $actions = [],
        public array $data = [],
    ) {}
}
