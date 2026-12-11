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
use App\Support\Tenancy\UserContext;

/**
 * Otázka „soukromý i zákazník“ v kontextu tahu řemeslníka (#1571, příběh 74): člověk, kterého má řemeslník v telefonu
 * jako soukromý kontakt, je ve firmě zákazník, a rozhodne řemeslník. Tah, který otázku dostane, ji označí
 * ({@see RaiseContactQuestions}) a jen on má pokyn se zeptat; další tahy ji dostanou už jen jako data, že se Bára
 * zeptala a nemá připomínat (příběh 45), aby odpověď řemeslníka z pozdějšího tahu měla k čemu zapsat. Otázky jsou jen
 * vlastníka rozhovoru, nikdy jiného člena (zakladatel 21. 11. 2026: „Jen vlastník čísla“). Data za subjektem ve
 * vrstvě 5. Čte ve firmě tahu z `CompanyContext::run()` volajícího.
 */
final readonly class ContactQuestionBrief
{
    /** TODO(#746): texty pro model bez evalu. */
    public const string BRIEF = 'Otázka pro řemeslníka, jen v tomhle tahu: tyhle lidi má v telefonu jako soukromé kontakty, ale u firmy jsou zákazníci. '
        .'Zeptej se ho jednou, krátce a vedle toho, co řešíte, jestli jejich zprávy brát jako pracovní, nebo jako soukromé (soukromé se neukládají). '
        .'Až odpoví, zapiš to přes '.AnswerContactQuestionTool::NAME.'. Když neodpoví, nic nerozhoduj a už to nepřipomínej.';

    public const string ASKED = 'Na tyhle lidi ses řemeslníka už zeptala (soukromý kontakt, nebo pracovní?) a odpověď nemáš. Sama to znovu nezmiňuj; '
        .'když na to řemeslník odpoví, zapiš to přes '.AnswerContactQuestionTool::NAME.'.';

    public function __construct(private Actions $actions) {}

    /** @return list<string> */
    public function for(AssistantTurn $turn): array
    {
        $owner = ConversationOwner::of($turn);
        /** @var array<string, string> $pending ID člověka => tah, ve kterém otázka zazněla */
        $pending = UserContext::run($owner, function () use ($turn, $owner): array {
            if (Contacts::unraised($owner)->exists()) {
                $this->actions->run(Actor::assistantFor($turn->companyId, $owner), new RaiseContactQuestions($owner, $turn->id), "{$turn->id}:contact-questions");
            }

            return Contacts::questions($owner)->whereNull('use_for_work')->whereNotNull('raised_turn_id')->orderBy('id')->pluck('raised_turn_id', 'person_id')->all();
        });
        $now = array_keys(array_filter($pending, fn (string $raisedIn): bool => $raisedIn === $turn->id));
        $asked = array_keys(array_filter($pending, fn (string $raisedIn): bool => $raisedIn !== $turn->id));

        return array_values(array_filter([self::brief(self::BRIEF, $now), self::brief(self::ASKED, $asked)], 'is_string'));
    }

    /** @param  list<string>  $people */
    private static function brief(string $text, array $people): ?string
    {
        return $people === [] ? null : $text."\n".json_encode(['contact_questions' => self::people($people)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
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
