<?php

namespace App\Domain\Rooms\Outbound\Windows;

use App\Support\Registry\NamedRegistry;

/**
 * Registr oken zahajovaných zpráv ({@see MessageWindow}).
 *
 * @extends NamedRegistry<MessageWindow>
 */
final class MessageWindows extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Okno zahajovaných zpráv';
    }

    protected function type(): string
    {
        return MessageWindow::class;
    }
}
