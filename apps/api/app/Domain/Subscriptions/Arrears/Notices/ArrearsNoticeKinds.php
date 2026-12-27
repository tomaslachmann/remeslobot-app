<?php

namespace App\Domain\Subscriptions\Arrears\Notices;

use App\Domain\Subscriptions\SubscriptionsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr vět o nezaplaceném předplatném a konci zkušebního období (pod {@see SubscriptionsServiceProvider::ARREARS_NOTICES}).
 *
 * @extends NamedRegistry<ArrearsNotice>
 */
final class ArrearsNoticeKinds extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Věta o předplatném';
    }

    protected function type(): string
    {
        return ArrearsNotice::class;
    }
}
