<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\People\Events\PersonNamed;
use App\Domain\People\Events\PersonNameFormsRecorded;
use App\Domain\People\Names\NameForms;
use App\Domain\People\Person;

/**
 * Řemeslník větou člověka pojmenoval, přejmenoval, nebo opravil, jak se o něm mluví (#458). Jméno
 * i tvary dodal model v nástroji `name_person`, kód je jen uloží. Bez `$displayName` se mění jen
 * tvary; to jde, jen když člověk jméno už má. Odmítnutí `person_has_no_name`, `invalid_name_forms`.
 * Výsledek jmenuje starý a nový stav, aby řemeslník záměnu poznal hned. Nese osobní údaje, u člověka
 * bez jména i telefon nebo e-mail (ADR 0040).
 */
final readonly class NamePerson implements Action, CustomerNever, FreeForUser
{
    /**
     * @param  array<array-key, mixed>  $forms  {@see NameForms::toArray()}; tvar ověří akce
     */
    public function __construct(
        public string $personId,
        public ?string $displayName,
        public array $forms,
    ) {}

    /**
     * @throws Rejection
     */
    public function handle(ActionContext $context): array
    {
        $person = LockedAggregate::find(Person::class, $this->personId);
        $displayName = trim((string) $this->displayName);
        if ($displayName === '' && $person->display_name === null) {
            throw new Rejection('person_has_no_name', 'Člověk zatím nemá jméno, napiš ho.');
        }
        $forms = NameForms::fromModel($this->forms);
        if ($forms === null || ($displayName !== '' && ! NameForms::storable($displayName))) {
            throw new Rejection('invalid_name_forms', 'Jméno nebo jeho tvary nejsou úplné.');
        }

        $before = self::described($person);
        $person->applyNameForms($forms);
        if ($displayName !== '' && $displayName !== $person->display_name) {
            $person->display_name = $displayName;
            $context->record(PersonNamed::class, $person->id);
        }
        $person->save();
        $context->record(PersonNameFormsRecorded::class, $person->id);
        AggregateVersion::advance($person, $person->version);

        // TODO(#296): redakce výsledku vyprázdní celé `before` a `after`, nesou jméno i identifikátor (ADR 0040).
        return ['version' => $person->version, 'before' => $before, 'after' => self::described($person)];
    }

    /** Jak se člověk jmenuje a jak se o něm mluví; bez jména identifikátorem, jako v aplikaci. */
    private static function described(Person $person): string
    {
        $name = $person->display_name ?? $person->shownIdentifier() ?? 'člověk bez jména';

        return $person->short_name === null ? $name : "{$name} (krátce {$person->short_name})";
    }
}
