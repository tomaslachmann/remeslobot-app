<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\Membership;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Domain\Contacts\Events\ContactsChanged;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Jedna otázka pro člena a člověka: systém ji nabídne, řemeslník ji zodpoví. Bez hashů ve vstupu. */
final readonly class ResolveContactConflict implements Action, CustomerNever, FreeForUser
{
    public function __construct(public string $userId, public string $personId, public ?bool $useForWork = null) {}

    public function handle(ActionContext $context): array
    {
        if (Membership::activeFor($this->userId) === null) {
            throw new Rejection('member_required', 'Otázka patří aktivnímu členovi.');
        }
        $person = Person::query()->findOrFail($this->personId);
        Contacts::lock();
        if ($context->actor->kind === ActorKind::System) {
            if ($this->useForWork !== null || UserContext::current() !== null) {
                throw new Rejection('invalid_contact_question', 'Systém za řemeslníka neodpovídá.');
            }

            return UserContext::run($this->userId, fn () => $this->ask($context, $person));
        }
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id !== $this->userId
            || Contacts::memberId() !== $this->userId || $this->useForWork === null) {
            throw new Rejection('answer_required', 'Otázku zodpoví jen její řemeslník.');
        }
        /** @var object{id: string, use_for_work: bool|null}|null $question */
        $question = Contacts::questions($this->userId)->where('person_id', $person->id)->first();
        if ($question === null || $question->use_for_work !== null) {
            throw new Rejection('question_not_pending', 'Otázka už nečeká na odpověď.');
        }
        Contacts::questions($this->userId)->where('id', $question->id)->update(['use_for_work' => $this->useForWork]);
        $this->changed($context);

        return ['asked' => false, 'use_for_work' => $this->useForWork];
    }

    /** @return array{asked: bool} */
    private function ask(ActionContext $context, Person $person): array
    {
        if (! $person->roles()->where('role', PersonRole::Customer)->exists()) {
            return ['asked' => false];
        }
        /** @var list<string> $numbers */
        $numbers = $person->identifiers()->where('type', 'phone')->pluck('value_normalized')->all();
        $key = app(ContactKeys::class)->forUser($this->userId);
        $hashes = array_map(fn (string $number) => hash_hmac('sha256', $number, $key), $numbers);
        if (! Contacts::privacy($this->userId)->whereIn('hmac', $hashes)->exists()) {
            return ['asked' => false];
        }
        $added = DB::table('contact_questions')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'company_id' => $context->companyId(),
            'user_id' => $this->userId, 'person_id' => $person->id,
        ]) > 0;
        if ($added) {
            $this->changed($context);
        }

        return ['asked' => $added];
    }

    private function changed(ActionContext $context): void
    {
        /** @var object{id: string, version: int} $state */
        $state = Contacts::state($this->userId)->first();
        Contacts::state($this->userId)->update(['version' => $state->version + 1]);
        $context->record(ContactsChanged::class, $state->id, ['version' => $state->version + 1]);
    }
}
