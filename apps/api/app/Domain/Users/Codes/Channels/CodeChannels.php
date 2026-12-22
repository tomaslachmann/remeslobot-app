<?php

namespace App\Domain\Users\Codes\Channels;

use App\Support\Registry\NamedRegistry;

/**
 * Registr kanálů ověřovacího kódu podle jména.
 *
 * @extends NamedRegistry<CodeChannel>
 */
final class CodeChannels extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Kanál ověřovacího kódu';
    }

    protected function type(): string
    {
        return CodeChannel::class;
    }
}
