<?php

namespace Tests\Support\Outbound;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;

/**
 * Přepne člověka do režimu „mluvím jen já“ (v aplikaci to udělá #43); jen pro testy.
 */
final readonly class SetReplyMode implements Action, Free
{
    public function __construct(public string $personId, public ReplyMode $mode) {}

    public function handle(ActionContext $context): array
    {
        Person::query()->findOrFail($this->personId)->fill(['reply_mode' => $this->mode])->save();

        return [];
    }
}
