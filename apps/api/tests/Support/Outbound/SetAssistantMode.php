<?php

namespace Tests\Support\Outbound;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\People\AssistantMode;
use App\Domain\People\Person;

/**
 * Přepne člověka do režimu „mluvím jen já“ (v aplikaci to udělá #43); jen pro testy.
 */
final readonly class SetAssistantMode implements Action
{
    public function __construct(public string $personId, public AssistantMode $mode) {}

    public function handle(ActionContext $context): array
    {
        Person::query()->findOrFail($this->personId)->fill(['assistant_mode' => $this->mode])->save();

        return [];
    }
}
