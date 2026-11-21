<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\Membership;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Jedna otázka pro člena a člověka: systém ji nabídne, řemeslník ji zodpoví. Bez hashů ve vstupu.
 * Vstup (člen a člověk) prozradí, kdo má koho jako soukromý kontakt, proto ho systémové nabídnutí
 * hned vyprázdní a odpovědi řemeslníka se vyprazdňují se vstupy synchronizace.
 */
final readonly class ResolveContactConflict implements Action, CustomerNever, ForgettableInput, FreeForUser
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
            $asked = UserContext::run($this->userId, fn () => $this->ask($context, $person));
            InvocationInput::clear($context, $context->invocationId, self::class);

            return ['asked' => $asked];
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
        Contacts::announce($context, $this->userId);

        return ['asked' => false, 'use_for_work' => $this->useForWork];
    }

    private function ask(ActionContext $context, Person $person): bool
    {
        if (! $person->roles()->where('role', PersonRole::Customer)->exists()) {
            return false;
        }
        $keys = app(ContactKeys::class);
        /** @var list<string> $numbers */
        $numbers = $person->identifiers()->where('type', 'phone')->pluck('value_normalized')->all();
        $hashes = array_map(fn (string $number) => $keys->hash($this->userId, $number), $numbers);
        if (! Contacts::privacy($this->userId)->whereIn('hmac', $hashes)->exists()) {
            return false;
        }
        $added = DB::table('contact_questions')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'company_id' => $context->companyId(),
            'user_id' => $this->userId, 'person_id' => $person->id,
        ]) > 0;
        if ($added) {
            // Otázka nemění seznam hashů: verze synchronizace se neposouvá (jinak 409 a plný seznam).
            Contacts::announce($context, $this->userId);
        }

        return $added;
    }
}
