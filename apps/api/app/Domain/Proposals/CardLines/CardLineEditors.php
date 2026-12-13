<?php

namespace App\Domain\Proposals\CardLines;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;
use App\Support\Registry\NamedRegistry;

/**
 * Registr úprav položek z karty ({@see CardLineEditor}) pod tagem {@see self::TAG}, podle typu odloženého příkazu
 * karty. Karta, jejíž příkaz žádný modul nemá (otázka, jiná karta), položky upravit nedovolí.
 *
 * @extends NamedRegistry<CardLineEditor>
 */
final class CardLineEditors extends NamedRegistry
{
    /** Tag modulů registru v kontejneru. */
    public const string TAG = 'proposals.card_line_editors';

    public const string NOT_EDITABLE = 'lines_not_editable';

    /**
     * Modul úpravy položek karty `$card`.
     *
     * @throws Rejection {@see self::NOT_EDITABLE}
     */
    public function of(Proposal $card): CardLineEditor
    {
        $command = data_get($card->payload, 'command.type');

        return (is_string($command) ? $this->find($command) : null) ?? throw new Rejection(self::NOT_EDITABLE, 'Na téhle kartě položky upravit nejde.');
    }

    protected function kind(): string
    {
        return 'Úprava položek z karty';
    }

    protected function type(): string
    {
        return CardLineEditor::class;
    }
}
