<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use App\Domain\Users\Gender\AccountGender;
use App\Domain\Users\Gender\FillAccountGender;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Zapíše rod účtu, který model určil ze jména na pozadí ({@see FillAccountGender}, #992). Odpověď
 * přichází se zpožděním, proto nepřepíše nic novějšího: když účet rod mezitím dostal, nebo se mezitím
 * přejmenoval (`$name` je jméno, na které se model ptal), nic nezmění a vrátí `recorded: false`.
 */
final readonly class RecordAccountGender implements UserAction
{
    /**
     * @param  string  $gender  {@see AccountGender}
     * @param  string  $name  jméno účtu, jak bylo zapsané, když se model ptal
     */
    public function __construct(
        public string $gender,
        public string $name,
    ) {}

    public function handle(ActionContext $context): array
    {
        $gender = AccountGender::tryFrom($this->gender) ?? throw new InvalidArgumentException("Neznámý rod účtu „{$this->gender}“.");
        $userId = $context->actor->id ?? throw new LogicException('Zápis rodu potřebuje ID uživatele.');
        $recorded = DB::table('users')->where('id', $userId)->whereNull('gender')->where('name', $this->name)
            ->update(['gender' => $gender->value, 'updated_at' => now()]);

        return ['recorded' => $recorded === 1];
    }
}
