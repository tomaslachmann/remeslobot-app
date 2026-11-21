<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Contacts\Contacts;
use App\Domain\Contacts\Events\ContactsChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Delta z telefonu. Reset slouží k plné synchronizaci po změně verze nebo zařízení. */
final readonly class SyncContacts implements CustomerNever, ExpectsVersion, ForgettableInput, FreeForUser
{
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
        if (! $context->actor->actsForUser() || $context->actor->id !== $userId) {
            throw new Rejection('member_required', 'Kontakty synchronizuje jen člen sám sobě.');
        }
        if (! in_array($this->access, ['all', 'limited', 'none'], true)
            || ! array_is_list($this->added) || ! array_is_list($this->removed)
            || count($this->added) > 10000 || count($this->removed) > 10000
            || array_any([...$this->added, ...$this->removed], fn (mixed $hash) => ! self::validHash($hash))
            || array_intersect($this->added, $this->removed) !== []
            || ($this->access === 'none' && $this->added !== [])) {
            throw new Rejection('invalid_contact_sync', 'Neplatná synchronizace kontaktů.');
        }
        Contacts::lock();
        if ($this->access === 'none') {
            Contacts::privacy($userId)->delete();
            Contacts::questions($userId)->delete();
        }
        /** @var object{id: string, access: string, version: int}|null $state */
        $state = Contacts::state($userId)->first();
        $version = $state->version ?? 0;
        if ($version !== $this->expectedVersion) {
            throw new ConflictException('Zastaralá verze synchronizace kontaktů.');
        }
        $id = $state->id ?? (string) Str::uuid7();
        $companyId = $context->companyId();
        if ($this->reset || $this->access === 'none' || ($state?->access === 'all' && $this->access === 'limited')) {
            Contacts::hashes($userId)->delete();
            Contacts::forgetSyncInputs($context, $userId);
        }
        DB::table('contact_syncs')->updateOrInsert(
            ['company_id' => $companyId, 'user_id' => $userId],
            ['id' => $id, 'access' => $this->access, 'version' => $version + 1, 'synced_at' => now()],
        );
        Contacts::hashes($userId)->whereIn('hmac', $this->removed)->delete();
        foreach (array_unique($this->added) as $hash) {
            DB::table('contact_hashes')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'company_id' => $companyId,
                'user_id' => $userId, 'hmac' => $hash, 'synced_at' => now(),
            ]);
        }
        $context->record(ContactsChanged::class, $id, ['version' => $version + 1]);

        return ['access' => $this->access, 'version' => $version + 1];
    }

    private static function validHash(mixed $hash): bool
    {
        return is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash) === 1;
    }
}
