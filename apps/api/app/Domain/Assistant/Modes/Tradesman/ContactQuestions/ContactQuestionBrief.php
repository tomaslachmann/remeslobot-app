<?php

namespace App\Domain\Assistant\Modes\Tradesman\ContactQuestions;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Tools\AnswerContactQuestion\AnswerContactQuestionTool;
use App\Domain\Contacts\Actions\RaiseContactQuestions;
use App\Domain\Contacts\Contacts;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;

/**
 * Otázka „soukromý i zákazník“ v kontextu tahu řemeslníka (#1571, příběh 74): člověk, kterého má řemeslník v telefonu
 * jako soukromý kontakt, je ve firmě zákazník, a rozhodne řemeslník. Nepoložené otázky dostane tah s pokynem se zeptat
 * a označí je ({@see RaiseContactQuestions}) až po zaznamenané odpovědi ({@see raise()}): tah, který skončí zálohou,
 * nic neoznačí a pokyn dostane další tah. Označené dostávají další tahy už jen jako data bez připomínání (příběh 45),
 * aby odpověď řemeslníka z pozdějšího tahu měla k čemu zapsat. Skládání kontextu do databáze nezapisuje. Lidí je
 * v každé části nejvýš {@see SHOWN} a zbytek počtem; nepoložené za stropem dostane s pokynem další tah. Otázky jsou
 * jen vlastníka rozhovoru, nikdy jiného člena (zakladatel 21. 11. 2026: „Jen vlastník čísla“). Data za subjektem ve
 * vrstvě 5. {@see for()} čte ve firmě tahu z `CompanyContext::run()` volajícího.
 */
final readonly class ContactQuestionBrief
{
    /** Nejvýš tolik lidí v jedné části kontextu (review #1947, L3). */
    public const int SHOWN = 5;

    /** TODO(#746): texty pro model bez evalu. */
    public const string BRIEF = 'Otázka pro řemeslníka, jen v tomhle tahu: tyhle lidi má v telefonu jako soukromé kontakty, ale u firmy jsou zákazníci. '
        .'Zeptej se ho jednou, krátce a vedle toho, co řešíte, jestli jejich zprávy brát jako pracovní, nebo jako soukromé (soukromé se neukládají). '
        .'Až odpoví, zapiš to přes '.AnswerContactQuestionTool::NAME.'. Když neodpoví, nic nerozhoduj a už to nepřipomínej.';

    public const string ASKED = 'V dřívějším tahu jsi měla pokyn zeptat se řemeslníka na tyhle lidi (soukromý kontakt, nebo pracovní?) a odpověď nemáš. '
        .'Sama to znovu nezmiňuj; když na to řemeslník odpoví, zapiš to přes '.AnswerContactQuestionTool::NAME.'.';

    public function __construct(private Actions $actions, private Contacts $contacts) {}

    /** @return list<string> */
    public function for(AssistantTurn $turn): array
    {
        [$unraised, $raised] = UserContext::run(ConversationOwner::of($turn), fn (): array => $this->split());

        return array_values(array_filter([self::brief(self::BRIEF, $unraised), self::brief(self::ASKED, $raised)], 'is_string'));
    }

    /** Tah zaznamenal odpověď řemeslníkovi: označí otázky, které dostal s pokynem (idempotentně pod klíčem tahu). */
    public function raise(AssistantTurn $turn): void
    {
        $owner = ConversationOwner::of($turn);
        CompanyContext::run($turn->companyId, fn () => UserContext::run($owner, function () use ($turn, $owner): void {
            if ($this->split()[0] !== []) {
                $this->actions->run(Actor::assistantFor($turn->companyId, $owner), new RaiseContactQuestions($owner, $turn->id, self::SHOWN), "{$turn->id}:contact-questions");
            }
        }));
    }

    /** @return array{0: list<string>, 1: list<string>} ID lidí nepoložených a položených otázek */
    private function split(): array
    {
        $split = [[], []];
        foreach ($this->contacts->pendingQuestions() as $question) {
            $split[$question['raised_turn_id'] === null ? 0 : 1][] = $question['person_id'];
        }

        return $split;
    }

    /** @param  list<string>  $people */
    private static function brief(string $text, array $people): ?string
    {
        if ($people === []) {
            return null;
        }
        $more = count($people) - self::SHOWN;
        $data = ['contact_questions' => self::people(array_slice($people, 0, self::SHOWN)), ...($more > 0 ? ['more_people' => $more] : [])];

        return $text."\n".json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Lidé otázek pro model: ID a jméno (bez jména `null`, kontakt dohledá `get_person_contact`). Sdílí ho nástroj
     * {@see AnswerContactQuestionTool} u čekajících otázek.
     *
     * @param  list<string>  $ids
     * @return list<array{person_id: string, name: string|null}>
     */
    public static function people(array $ids): array
    {
        /** @var list<array{person_id: string, name: string|null}> */
        return Person::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'display_name'])
            ->map(fn (Person $person): array => ['person_id' => $person->id, 'name' => $person->display_name])->values()->all();
    }
}
