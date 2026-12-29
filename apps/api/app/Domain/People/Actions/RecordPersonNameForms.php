<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\People\Events\PersonNameFormsRecorded;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Names\NameForms;
use InvalidArgumentException;

/**
 * Zapíše tvary jména a rod, které model doplnil na pozadí; doplní jen to, co člověku chybí (rod i staršímu záznamu,
 * který tvary už má, #2537). Odpověď modelu přichází se zpožděním, proto nepřepíše nic novějšího: když se člověk
 * mezitím jmenuje jinak, než na co se model ptal (`$askedName`), když tvary mezitím dostal (řemeslník ho větou přejmenoval nebo
 * opravil, {@see NamePerson} je ukládá vždy s jménem), nebo mezitím přišel o jméno (výmaz #296,
 * tvary jsou jeho osobní údaje a nesmí se vrátit), nic nezmění a vrátí `recorded: false`.
 */
final readonly class RecordPersonNameForms implements Action, CustomerNever, FreeForUser, PersonalInput
{
    /**
     * @param  array<array-key, mixed>  $forms  {@see NameForms::toArray()}; tvar ověří akce
     */
    public function __construct(
        public string $personId,
        public array $forms,
        public ?string $askedName = null,
    ) {}

    public static function personalInput(): array
    {
        return ['forms', 'askedName'];
    }

    public function handle(ActionContext $context): array
    {
        $person = UnmergedPerson::lock($this->personId);
        $forms = NameForms::fromModel($this->forms) ?? throw new InvalidArgumentException('Tvary jména nemají tvar.');
        if ($person->display_name !== null && ($this->askedName === null || $this->askedName === $person->display_name)) {
            match (true) {
                $person->short_name === null => $person->applyNameForms($forms),
                $person->gender === null => $person->knowGender($forms->gender),
                default => null,
            };
        }
        if (! $person->isDirty()) {
            return ['recorded' => false, 'version' => $person->version];
        }

        $person->save();
        $context->record(PersonNameFormsRecorded::class, $person->id);
        AggregateVersion::advance($person, $person->version);

        return ['recorded' => true, 'version' => $person->version];
    }
}
