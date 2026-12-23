<?php

namespace App\Domain\Proposals\Types\Question;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RaisedOutsideTurnType;
use App\Domain\Proposals\Types\RoomReturn;
use App\Support\Registry\Named;

/**
 * Obsah otázky (druh návrhu `question`): modul v podsložce `Contents/<Obsah>` registrovaný pod
 * {@see ProposalsServiceProvider::QUESTION_CONTENTS}. Jméno modulu je diskriminátor `kind`
 * v obsahu návrhu (`{"kind": "text", …}`), podle kterého obsah pozná i aplikace. Druh otázky
 * se podle obsahu nevětví: ověření a nabídnuté možnosti říká modul. Modul dědí
 * {@see QuestionContentModule}, který dává výchozí vlastnosti (fail-closed).
 */
interface QuestionContent extends Named
{
    /**
     * Ověří obsah návrhu včetně `kind`; pole navíc jsou chyba.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws Rejection
     */
    public function validate(array $payload, string $code): void;

    /**
     * JSON Schema obsahu včetně `kind` (`{"type": "object", …}`), jak ho kontrakt API popíše
     * aplikaci ({@see PayloadSchema}). Obsah, který projde {@see validate()}, mu odpovídá.
     */
    public function payloadSchema(): string;

    /**
     * Možnosti, ze kterých řemeslník smí vybrat odpovědí `{"option": …}`; prázdné = jen vlastní slova.
     *
     * @param  array<string, mixed>  $payload  ověřený obsah
     * @return list<string>
     */
    public function options(array $payload): array;

    /**
     * Odložený příkaz, který odpověď deterministicky provede (třeba „Uvolnit“ uvolní termín),
     * nebo `null`: odpověď pak dostane parťák v dalším tahu a kód jí nerozumí.
     *
     * @param  array<string, mixed>  $payload  ověřený obsah
     * @param  array<string, mixed>  $answer  uložená odpověď
     */
    public function command(array $payload, array $answer): ?CommandCall;

    /**
     * Nahrazuje otázka s tímto obsahem, položená z volání nástroje v tahu, zálohu předání
     * (rozhodnutí k #345 S3 „otázka z nástroje nahrazuje předání“, Q2)? Ano jen u otázky, která
     * řemeslníkovi nese, co zákazník chce a na co čeká (`ask_tradesman`); poznámka o paměti
     * z G3 předání nenahrazuje. Výchozí `false`: otázka tohoto obsahu sama předání nenahradí.
     * Tento příznak se neptá na odkaz `waiting_for` na otázku z dřívějšího tahu: ten předání nahradí
     * u jakéhokoli obsahu, který registr zná, a nové pokryje oznámení (#397).
     */
    public function replacesHandoff(): bool;

    /**
     * Smí otázku s tímto obsahem nahradit nová otázka (CONTEXT: Nahrazení otázky, #397)? Výchozí
     * `false`: obsah s příkazem stojí dál vedle nové otázky. U obsahu s rozsahem zpráv rozhoduje modul
     * podle uloženého obsahu (předání z tvrzení ano, záloha tahu ne, #221).
     *
     * @param  array<string, mixed>  $payload  uložený obsah
     */
    public function supersedable(array $payload): bool;

    /**
     * Znění otázky, kterou parťák řemeslníkovi položil a na odpověď čeká (#703); odpověď na ni je
     * řemeslníkova zpráva, jako by ji napsal. Výchozí `null`: odpověď na tento obsah zprávou není.
     *
     * @param  array<string, mixed>  $payload  ověřený obsah
     */
    public function spokenQuestion(array $payload): ?string;

    /**
     * Co řemeslník odpovědí `$answer` řekl, slovy, která se zapíšou do rozhovoru jako jeho zpráva (#1214). Výchozí
     * ({@see QuestionContentModule}): vybraná možnost, nebo jeho vlastní slova ({@see Answer::wordsOf()}). Obsah,
     * jehož možnosti jsou kódy, řekne jejich popisek, ať řemeslník v rozhovoru nevidí slovo, které neřekl.
     *
     * @param  array<string, mixed>  $payload  ověřený obsah
     * @param  array<string, mixed>  $answer  uložená odpověď
     */
    public function spokenAnswer(array $payload, array $answer): ?string;

    /**
     * Téma rozhodnutí, o kterém řemeslník touto kartou rozhoduje ({@see DecisionTopic}, #1181), nebo `null`.
     * K jednomu tématu u subjektu čeká nejvýš jedna karta. Termínové karty mají téma termínu; otázka z nástroje
     * a předání z tvrzení nesou téma, které určil model. Rozhoduje obsah, ne znění: kód jazyku nerozumí (ADR 0041).
     * Výchozí: téma z pole `topic_kind`, když ho obsah nese.
     *
     * @param  array<string, mixed>  $payload  ověřený obsah
     */
    public function decisionTopic(array $payload): ?string;

    /**
     * Zakládá otázku s tímto obsahem někdo mimo tah volání: konzument logu (nepotvrzený termín) nebo jiný tah
     * (návrh řešení srážky z myšlení po podržení, #352) nebo příjem zprávy (číslo z kontaktů, #238)? Volání, které ji zajistilo, ji pak nese jako
     * `pendingQuestion` dřív, než vznikne, a k tématu karty se počítá (#1181).
     * Odkaz na kartu, která už existuje, se tak nepočítá: o tom, jestli čeká, rozhoduje sama karta.
     * Karta v rozhovoru řemeslníka, která takhle vznikla, se mu oznámí na telefon ({@see RaisedOutsideTurnType}).
     * Výchozí `false`.
     */
    public function raisedOutsideTurn(): bool;

    /**
     * Smí otázku s tímto obsahem Bára sama zavřít podle odpovědi řemeslníka v rozhovoru (#616)?
     * Výchozí `false`: všechno ostatní zůstává na tlačítkách, kde řemeslník vidí, co potvrzuje
     * (zakladatel 8. 11. 2026: „Jen předání (Recommended)“).
     *
     * @param  array<string, mixed>  $payload  ověřený obsah
     */
    public function closesInConversation(array $payload): bool;

    /**
     * Termíny, na které obsah odkazuje, v pořadí podle obsahu; prázdné = žádný. Výchozí prázdné.
     * Poškozený uložený obsah je odmítnutí, ne pád: čtení historie ho přežije.
     *
     * @param  array<string, mixed>  $payload  uložený obsah
     * @return list<string>
     *
     * @throws Rejection
     */
    public function appointmentIds(array $payload): array;

    /**
     * ID poslední zprávy zákazníka, na kterou obsah odkazuje; `null` = žádná. Výchozí `null`.
     *
     * @param  array<string, mixed>  $payload  ověřený obsah
     */
    public function customerInputId(array $payload): ?string;

    /**
     * Má Bára uloženou odpověď na tuhle otázku předat zákazníkovi, kvůli kterému otázka vznikla (#810)?
     * Výchozí `false`: vlastní cestu mají otázky s příkazem (#772) a ostatní jsou jen pro řemeslníka.
     *
     * @param  array<string, mixed>  $answer  uložená odpověď
     */
    public function relaysAnswer(array $answer): bool;

    /**
     * Zůstane zákazník po odpovědi `$answer` bez slíbené odpovědi, takže dostane šablonu „ozve se vám sám“
     * (#1072)? Výchozí `false`: odpověď většiny otázek zákazníkovi nic neslibuje.
     *
     * @param  array<string, mixed>  $answer  uložená odpověď
     */
    public function leavesCustomerWaiting(array $answer): bool;

    /**
     * Znění otázky pro navazující tah (#1073): obsah, jehož odpověď zprávou v rozhovoru není,
     * ho říká tady, ne v {@see spokenQuestion()}. Výchozí je {@see plainQuestion()}. Bere ho i výpis čekajících karet
     * pro odpověď větou, když obsah {@see plainQuestion()} nemá ({@see ProposalTypes::sentenceQuestionOf()}, #1809).
     *
     * @param  array<string, mixed>  $payload  ověřený obsah
     */
    public function relayedQuestion(array $payload): ?string;

    /**
     * Znění otázky pro člověka a pro kontrolu odpovědi (#1235): řemeslník ho vidí v oznámení, kontrola z něj pozná,
     * k jaké věci otázka je. Bez pokynů pro Báru a bez strojových zápisů (časy ISO 8601, názvy možností). Výchozí je
     * {@see spokenQuestion()}; obsah, který nese pokyn jen v {@see relayedQuestion()}, ho přebije.
     *
     * @param  array<string, mixed>  $payload  ověřený obsah
     */
    public function plainQuestion(array $payload): ?string;

    /**
     * Co s otázkou, když se vrátí přiřazení místnosti, ze které vznikla (#692). Výchozí: zavře se.
     *
     * @param  array<string, mixed>  $payload  ověřený obsah
     */
    public function onRoomReturn(array $payload): RoomReturn;
}
