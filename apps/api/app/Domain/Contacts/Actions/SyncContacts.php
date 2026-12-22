<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Domain\Contacts\Events\ContactsChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Delta z telefonu. Reset slouží k plné synchronizaci po změně verze nebo zařízení. */
final readonly class SyncContacts implements CustomerNever, ExpectsVersion, ForgettableInput, FreeForUser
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
        $companyId = $context->companyId();
        // Telefon pošle celý seznam: po resetu, nebo když přístup zúží z plného na omezený.
        $fullList = $this->access !== 'none' && ($this->reset || ($state?->access === 'all' && $this->access === 'limited'));
        // Dávka, která nic nemění, není úkon, o kterém by se měl dozvědět rozhovor.
        $changes = $this->added !== [] || $this->removed !== [] || $this->reset || $state?->access !== $this->access;
        if ($this->access === 'none') {
            Contacts::forgetMember($userId);
        } elseif ($fullList) {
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

        $change = $changes ? [
            'change' => ContactsChanged::SYNCED, 'access' => $this->access, 'full_list' => $fullList,
            'added_numbers' => count(array_unique($this->added)), 'removed_numbers' => count(array_unique($this->removed)),
        ] : [];

        return ['access' => $this->access, 'version' => Contacts::bump($context, $userId, $change)];
    }
}
