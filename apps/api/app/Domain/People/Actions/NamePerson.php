<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\People\Events\PersonNamed;
use App\Domain\People\Events\PersonNameFormsRecorded;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Names\NameForms;
use App\Domain\People\Person;

/**
 * Řemeslník větou člověka pojmenoval, přejmenoval, nebo opravil, jak se o něm mluví (#458). Jméno
 * i tvary dodal model v nástroji `name_person`, kód je jen uloží. Bez `$displayName` se mění jen
 * tvary; to jde, jen když člověk jméno už má. Oslovení (`$vocative`, #56) je údaj, který řemeslník řekl nebo potvrdil:
 * kód ho z jména neodvozuje (ADR 0041), jen ohlídá tvar a uloží; `null` ho nechá, prázdné zruší (pozdrav je pak zase
 * jen „Dobrý den“) a nové jméno bez nového oslovení ho zruší taky ({@see Person::rename()}; výsledek to řekne v `vocative_dropped`). Odmítnutí `person_has_no_name`, `invalid_name_forms`, `invalid_vocative`.
 * Výsledek jmenuje starý a nový stav, aby řemeslník záměnu poznal hned. Nese osobní údaje, u člověka
 * bez jména i telefon nebo e-mail (ADR 0040).
 */
final readonly class NamePerson implements Action, CustomerNever, FreeForUser, PersonalInput
{
    /**
     * @param  array<array-key, mixed>  $forms  {@see NameForms::toArray()}; tvar ověří akce
     */
    public function __construct(
        public string $personId,
        public ?string $displayName,
        public array $forms,
        public ?string $vocative = null,
    ) {}

    public static function personalInput(): array
    {
        return ['displayName', 'forms', 'vocative'];
    }

    /**
     * @throws Rejection
     */
    public function handle(ActionContext $context): array
    {
        $person = UnmergedPerson::lock($this->personId);
        $displayName = trim((string) $this->displayName);
        if ($displayName === '' && $person->display_name === null) {
            throw new Rejection('person_has_no_name', 'Člověk zatím nemá jméno, napiš ho.');
        }
        $forms = NameForms::forAction($this->forms, $displayName);
        $vocative = $this->vocative === null ? null : trim($this->vocative);
        if ($vocative !== null && ! NameForms::salutationAllowed($vocative)) {
            throw new Rejection('invalid_vocative', 'Oslovení musí být krátké a bez řídicích znaků (prázdné ho zruší).');
        }

        $before = self::described($person);
        $confirmed = $person->vocative;
        if ($displayName !== '' && $displayName !== $person->display_name) {
            $person->rename($displayName);
            $context->record(PersonNamed::class, $person->id);
        }
        // Až po přejmenování: to zruší rod starého jména.
        $person->applyNameForms($forms);
        if ($vocative !== null) {
            $person->vocative = $vocative === '' ? null : $vocative;
        }
        $person->save();
        $context->record(PersonNameFormsRecorded::class, $person->id);
        AggregateVersion::advance($person, $person->version);

        // Výmaz člověka vyprázdní i `before` a `after` ve výsledku (`PeopleErasureStep`).
        return ['version' => $person->version, 'before' => $before, 'after' => self::described($person), 'vocative_dropped' => $confirmed !== null && $vocative === null && $person->vocative === null];
    }

    /** Jak se člověk jmenuje, jak se o něm mluví a jak se oslovuje; bez jména identifikátorem, jako v aplikaci. */
    private static function described(Person $person): string
    {
        $name = $person->display_name ?? $person->shownIdentifier() ?? 'člověk bez jména';

        $shapes = array_filter([$person->short_name === null ? null : "krátce {$person->short_name}", $person->vocative === null ? null : "oslovení „{$person->vocative}“"]);

        return $shapes === [] ? $name : "{$name} (".implode(', ', $shapes).')';
    }
}
