<?php

namespace App\Domain\Assistant\Tools\Outcome;

use App\Domain\Drawer\Records\RecordAddress;

/**
 * K dotčeným záznamům se vybavuje paměť. Změna sledovaného záznamu také zneplatní
 * snímek, ale paměť se k němu nevybavuje. Součást odpovědi se neukládá vůbec.
 */
final class OutcomeMemory
{
    /** @var list<RecordAddress> */
    public private(set) array $touched = [];

    /** @var list<RecordAddress> */
    public private(set) array $watched = [];

    public private(set) bool $replaysInputOnly = false;

    public private(set) bool $partOfAnswer = false;

    /** @param  list<RecordAddress>  $addresses */
    public function touching(array $addresses): self
    {
        $copy = clone $this;
        $copy->touched = $addresses;

        return $copy;
    }

    /** @param  list<RecordAddress>  $addresses */
    public function watching(array $addresses): self
    {
        $copy = clone $this;
        $copy->watched = $addresses;

        return $copy;
    }

    public function inputOnly(): self
    {
        $copy = clone $this;
        $copy->replaysInputOnly = true;

        return $copy;
    }

    public function inAnswer(): self
    {
        $copy = clone $this;
        $copy->partOfAnswer = true;

        return $copy;
    }
}
