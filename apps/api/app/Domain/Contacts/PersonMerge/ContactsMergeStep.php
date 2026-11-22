<?php

namespace App\Domain\Contacts\PersonMerge;

use App\Domain\Actions\ActionContext;
use App\Domain\Company\Membership;
use App\Domain\Contacts\Contacts;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Person;
use App\Support\Tenancy\UserContext;

/**
 * Krok sloučení lidí pro kontakty (#1113): jednorázová otázka člena u soukromého kontaktu
 * (`contact_questions`) ke sloučenému patří výslednému. Člen má k člověku nejvýš jednu otázku, takže
 * když ji má u obou, zůstane otázka výsledného; zodpovězená ze sloučeného jí předá odpověď, jen když
 * výsledný ještě čeká (odpověď řemeslníka se neztratí ani nepřepíše). Hashe a soukromá označení
 * odkazují na čísla, ne na člověka; čísla převádí krok lidí.
 *
 * Zámek kontaktů bere až po zámcích lidí, jak krok smí. Odpověď na otázku (`ResolveContactConflict`) bere
 * stejný zámek, takže na sloučení počká a sloučeného pak odmítne. Otázky jsou pod RLS člena, proto krok projde členství firmy
 * (jako výmaz člověka, `ErasePersonContacts`) a u každého člena běží v jeho kontextu.
 */
final readonly class ContactsMergeStep implements MergeStep
{
    public function name(): string
    {
        return 'contacts';
    }

    public function merge(ActionContext $context, Person $from, Person $into): void
    {
        Contacts::lock();
        /** @var list<string> $users */
        $users = Membership::query()->orderBy('user_id')->pluck('user_id')->unique()->values()->all();
        foreach ($users as $userId) {
            UserContext::run($userId, fn () => self::moveQuestion($context, $userId, $from, $into));
        }
    }

    private static function moveQuestion(ActionContext $context, string $userId, Person $from, Person $into): void
    {
        /** @var object{id: string, use_for_work: bool|null}|null $moved */
        $moved = Contacts::questions($userId)->where('person_id', $from->id)->first();
        if ($moved === null) {
            return;
        }
        /** @var object{id: string, use_for_work: bool|null}|null $kept */
        $kept = Contacts::questions($userId)->where('person_id', $into->id)->first();
        if ($kept === null) {
            Contacts::questions($userId)->where('id', $moved->id)->update(['person_id' => $into->id]);
        } else {
            Contacts::questions($userId)->where('id', $moved->id)->delete();
            if ($kept->use_for_work === null && $moved->use_for_work !== null) {
                Contacts::questions($userId)->where('id', $kept->id)->update(['use_for_work' => $moved->use_for_work]);
            }
        }
        // Čekající otázky člena se změnily, verze synchronizace ne (stejně jako u nové otázky).
        Contacts::announce($context, $userId);
    }
}
