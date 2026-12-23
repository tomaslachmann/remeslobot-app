<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\ForgetsRefusedInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Contacts\Access\ContactsAccessRequired;
use App\Domain\Contacts\Access\ContactsPermission;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Domain\Contacts\Events\ContactsChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Delta z telefonu. Reset slouží k plné synchronizaci po změně verze nebo zařízení.
 *
 * TODO(#238): po výpadku mezi dávkami hlásí stav `all`, i když je na serveru jen část seznamu, a číslo ze zbytku není
 * soukromé, dokud telefon seznam nepošle celý znovu. Poslední dávku by musel označit telefon (nové pole kontraktu).
 */
final readonly class SyncContacts implements CustomerNever, ExpectsVersion, ForgetsRefusedInput, FreeForUser
{
    public const array ACCESS = ['all', 'limited', 'none'];

    /**
     * @param  array<array-key, string>  $added
     * @param  array<array-key, string>  $removed
     */
    public function __construct(
        public string $access,
        public array $added,
        public array $removed,
        public int $expectedVersion,
        public bool $reset = false,
    ) {}

    public function handle(ActionContext $context): array
    {
        $userId = Contacts::memberId();
        // Jen řemeslník sám: parťák za něj kontakty nesmaže ani nepřepíše.
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id !== $userId) {
            throw new Rejection('member_required', 'Kontakty synchronizuje jen člen sám sobě.');
        }
        if (! in_array($this->access, self::ACCESS, true)
            || ! array_is_list($this->added) || ! array_is_list($this->removed)
            || count($this->added) > 10000 || count($this->removed) > 10000
            || array_any([...$this->added, ...$this->removed], fn (mixed $hash) => ! ContactKeys::isHash($hash))
            || array_intersect($this->added, $this->removed) !== []
            || ($this->access === 'none' && $this->added !== [])) {
            throw new Rejection('invalid_contact_sync', 'Neplatná synchronizace kontaktů.');
        }
        Contacts::lock();
        /** @var object{id: string, access: string, version: int}|null $state */
        $state = Contacts::state($userId)->first();
        if (($state->version ?? 0) !== $this->expectedVersion) {
            throw new ConflictException('Zastaralá verze synchronizace kontaktů.');
        }
        // Až po verzi: dávka rozběhnutá před odebráním dostane 409 a telefon si přístup přečte znovu. `none` jen maže, projde vždy.
        if ($this->access !== 'none' && ! app(ContactsPermission::class)->granted($userId)) {
            throw ContactsAccessRequired::rejection();
        }
        $companyId = $context->companyId();
        if ($this->access === 'none') {
            Contacts::forgetMember($userId);
        } elseif ($this->reset || ($state?->access === 'all' && $this->access === 'limited')) {
            Contacts::hashes($userId)->delete();
        }
        if ($state === null) {
            DB::table('contact_syncs')->insert([
                'id' => (string) Str::uuid7(), 'company_id' => $companyId, 'user_id' => $userId,
                'access' => $this->access, 'version' => 0, 'synced_at' => now(),
            ]);
        } else {
            Contacts::state($userId)->update(['access' => $this->access, 'synced_at' => now()]);
        }
        Contacts::hashes($userId)->whereIn('hmac', $this->removed)->delete();
        foreach (array_unique($this->added) as $hash) {
            DB::table('contact_hashes')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'company_id' => $companyId,
                'user_id' => $userId, 'hmac' => $hash, 'synced_at' => now(),
            ]);
        }
        // Ve vstupech zůstane nejvýš tato dávka (pseudonymizované údaje mimo uživatelskou RLS).
        Contacts::forgetSyncInputs($context, $userId);

        // Rozhovoru se hlásí jen změna přístupu (i první import), tu udělal řemeslník. Dávku se stejným přístupem posílá
        // telefon sám na pozadí a Bára s ní nic neudělá.
        $change = ($state->access ?? 'none') === $this->access ? [] : ['change' => ContactsChanged::ACCESS_CHANGED, 'access' => $this->access];

        return ['access' => $this->access, 'version' => Contacts::bump($context, $userId, $change)];
    }
}
