<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\CreatesOwner;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\UserAction;
use App\Domain\Users\Consents\Consents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registrace: založí uživatele s ID z kontextu, jeho ověřenou identitu (podle způsobu
 * přihlášení) a povinné souhlasy s verzí textu. Bez všech souhlasů neprojde.
 */
final readonly class RegisterUser implements CreatesOwner, UserAction
{
    /**
     * @param  string  $identityKind  jméno způsobu přihlášení
     * @param  string  $identifier  ověřený identifikátor (E.164, `sub` poskytovatele)
     * @param  list<string>  $consents  jména souhlasů z registru {@see Consents}
     */
    public function __construct(
        public string $identityKind,
        public string $identifier,
        public array $consents,
        public ?string $name = null,
    ) {}

    public function handle(ActionContext $context): array
    {
        $registry = app(Consents::class);
        if ($registry->missingFrom($this->consents) !== [] || array_diff($this->consents, $registry->names()) !== []) {
            throw new Rejection('consents_required', 'Registrace potřebuje všechny povinné souhlasy.');
        }
        $userId = $context->actor->id ?? throw new \LogicException('Registrace potřebuje ID uživatele.');
        $now = now();
        DB::table('users')->insert(['id' => $userId, 'name' => $this->name, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('user_identities')->insert([
            'id' => (string) Str::uuid7(), 'user_id' => $userId, 'kind' => $this->identityKind,
            'identifier' => $this->identifier, 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach (array_unique($this->consents) as $name) {
            DB::table('user_consents')->insert([
                'id' => (string) Str::uuid7(), 'user_id' => $userId, 'kind' => $name,
                'version' => $registry->get($name)->version(), 'given_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return ['user_id' => $userId];
    }
}
