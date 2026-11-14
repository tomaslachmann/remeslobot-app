<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use App\Domain\People\Names\NameForms;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Zapíše pády jména účtu, které model navrhl na pozadí ({@see FillAccountNameForms}, #1060).
 * Odpověď přichází se zpožděním, proto nepřepíše nic novějšího: když účet tvary mezitím dostal
 * (řemeslník je opravil v Nastavení), nebo se mezitím přejmenoval (`$name` je jméno, na které se
 * model ptal), nic nezmění a vrátí `recorded: false`. Stejné pravidlo jako u rodu ({@see RecordAccountGender}).
 */
final readonly class RecordAccountNameForms implements UserAction
{
    /**
     * @param  array<array-key, mixed>  $forms  {@see NameForms::toArray()}; tvar ověří akce
     * @param  string  $name  jméno účtu, jak bylo zapsané, když se model ptal
     */
    public function __construct(
        public array $forms,
        public string $name,
    ) {}

    public function handle(ActionContext $context): array
    {
        $forms = NameForms::fromModel($this->forms) ?? throw new InvalidArgumentException('Tvary jména nemají tvar.');
        $userId = $context->actor->id ?? throw new LogicException('Zápis tvarů jména potřebuje ID uživatele.');
        $recorded = DB::table('users')->where('id', $userId)->whereNull('short_name')->where('name', $this->name)
            ->update([...self::columns($forms), 'updated_at' => now()]);

        return ['recorded' => $recorded === 1];
    }

    /**
     * Tvary jména ve sloupcích `users` (stejné jako `persons`, #458); sdílí je {@see CorrectAccountNameForms}.
     *
     * @return array{short_name: string, initial: string, name_forms: string}
     */
    public static function columns(NameForms $forms): array
    {
        return ['short_name' => $forms->shortName, 'initial' => $forms->initial, 'name_forms' => json_encode($forms->cases, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
    }
}
