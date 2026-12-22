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
use App\Domain\Contacts\Contacts;
use App\Domain\Contacts\Events\ContactsChanged;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Jedna otázka pro člena a člověka: systém ji nabídne, řemeslník ji zodpoví. Bez hashů ve vstupu.
 * Vstup (člen a člověk) prozradí, kdo má koho jako soukromý kontakt. Systémové nabídnutí proto
 * nikdy neskončí odmítnutím se vstupem: vstup vyprázdní vždy a chybné volání je chyba v kódu,
 * po které se nic nezapíše. Odpovědi řemeslníka se vyprazdňují se vstupy synchronizace. Odpovídá řemeslník
 * v aplikaci, nebo Bára za něj z jeho věty (`answer_contact_question`, #1571).
 */
final readonly class ResolveContactConflict implements Action, CustomerNever, ForgettableInput, FreeForUser
{
    public function __construct(public string $userId, public string $personId, public ?bool $useForWork = null) {}

    public function handle(ActionContext $context): array
    {
        Contacts::lock();
        if ($context->actor->kind === ActorKind::System) {
            return ['asked' => $this->offer($context)];
        }
        // Řemeslník v aplikaci, nebo Bára za něj z jeho věty (#1571).
        if (! $context->actor->actsForUser() || $context->actor->id !== $this->userId
            || Contacts::memberId() !== $this->userId || $this->useForWork === null) {
            throw new Rejection('answer_required', 'Otázku zodpoví jen její řemeslník.');
        }
        // Sloučení přesouvá otázky pod zámkem kontaktů, takže po něm je hotové; sloučeného odmítne stráž (#1113).
        $person = UnmergedPerson::find($this->personId);
        /** @var object{id: string, use_for_work: bool|null}|null $question */
        $question = Contacts::questions($this->userId)->where('person_id', $person->id)->first();
        if ($question === null || $question->use_for_work !== null) {
            throw new Rejection('question_not_pending', 'Otázka už nečeká na odpověď.');
        }
        Contacts::questions($this->userId)->where('id', $question->id)->update(['use_for_work' => $this->useForWork]);
        Contacts::announce($context, $this->userId, ['change' => ContactsChanged::QUESTION_ANSWERED, 'use_for_work' => $this->useForWork]);

        return ['asked' => false, 'use_for_work' => $this->useForWork];
    }

    /** Nabídne otázku; člen, který mezitím přestal být aktivní, ani neexistující člověk ji nedostanou. */
    private function offer(ActionContext $context): bool
    {
        if ($this->useForWork !== null || UserContext::current() !== null) {
            throw new LogicException('Systém otázku jen nabízí v kontextu firmy, za řemeslníka neodpovídá.');
        }
        // `findOrFail` by skončil odmítnutím `missing_aggregate` a vstup by ve stopě zůstal. Sloučeného nabídka vede
        // na výsledného (#1113): otázka patří člověku, kterého řemeslník v Šuplíku vidí.
        $person = Person::query()->find(PersonMerge::currentId($this->personId));
        $asked = false;
        if ($person instanceof Person && Membership::activeFor($this->userId) !== null) {
            $asked = UserContext::run($this->userId, fn (): bool => $this->ask($context, $person));
        }
        InvocationInput::clear($context, $context->invocationId, self::class);

        return $asked;
    }

    private function ask(ActionContext $context, Person $person): bool
    {
        if (! $person->roles()->where('role', PersonRole::Customer)->exists() || ! Contacts::marksPrivate($this->userId, $person)) {
            return false;
        }
        // Výmaz drží člověka `FOR UPDATE` a čeká na zámek kontaktů, který drží tahle nabídka: čekání cizího klíče na člověka
        // by skončilo deadlockem. Mazanému člověku se otázka nenabízí (#296).
        if (Person::query()->whereKey($person->id)->lock('for key share skip locked')->first() === null) {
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
