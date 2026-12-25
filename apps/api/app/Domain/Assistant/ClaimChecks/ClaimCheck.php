<?php

namespace App\Domain\Assistant\ClaimChecks;

use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OffSchemaReply;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\StopReason;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKind;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKinds;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\CheckEvidence;
use App\Support\Tenancy\CompanyContext;

/**
 * Kontrolní volání modelu (návrh §2.2): volný text ověřit kódem nejde, proto model posoudí, jestli
 * v něm Bára neříká něco, co nemá oporu. Co hledá a o co se smí opřít, říká druh kontroly
 * ({@see CheckKind}, #846); první je odpověď zákazníkovi. Volání, strict výstup a jeho čtení jsou pro
 * všechny druhy stejné.
 *
 * Verdikt je po nálezech (#1208): každé posouzené místo (`checked`) má citaci, důvod a vlastní rozhodnutí,
 * schváleno je, když žádné místo není nález. Souhrnný příznak verdikt nemá: model si s ním odporoval (napsal, že nález
 * nevzniká, a přesto text zamítl). Jak nález psát, říká schéma, druhy to neopakují.
 *
 * Volání nemá nástroje, takže nic neprovede, a jde jen přes port modelu; do kroků tahu nepatří
 * (obnova tahu pokračuje z poslední odpovědi modelu), je v záznamech volání pod účelem svého druhu.
 *
 * Selhání volání je výjimka: nic neodejde a obslouží to opakování jobu.
 */
final readonly class ClaimCheck
{
    /**
     * Podklad kontroly: otázka, kterou tah řemeslníkovi doopravdy položil nebo na kterou odkázal. Dodává
     * ho kód, model ho neposílá a není to druh tvrzení (`ClaimKinds`), rozhodnutí manažera k #626.
     */
    public const string TRADESMAN_QUESTION = 'tradesman_question';

    /**
     * Podklad kontroly: co řemeslník řekl a tenhle tah to má předat (#731). Dodává ho kód, jen navazujícímu
     * tahu, model ho neposílá a není to druh tvrzení; o tenhle podklad se opírají tvrzení `relayed_terms` a `relayed_discount`.
     */
    public const string TRADESMAN_WORDS = 'tradesman_words';

    /**
     * Podklad kontroly: co řemeslník Báře sám napsal v rozhovoru, ze kterého zákazníkovi píše (`write_customer`, #1997,
     * nástroje termínů). Dodává ho kód z okna rozhovoru, které dostal tah (`TradesmanSaid`, #2064 D2);
     * model ho neposílá a není to druh tvrzení.
     */
    public const string TRADESMAN_SAID = 'tradesman_said';

    /**
     * Podklad kontroly: zákazník, kterému zpráva z rozhovoru s řemeslníkem jde (jméno a identifikátory). Vlastní podklad,
     * ne pole u slov řemeslníka: uvnitř nich ho kontrola nepoznala a hlásila „jiného zákazníka“ (živá zkouška live37).
     * Jméno dodává kód (`TradesmanSaid`), zákazníka ale vybral model ve volání, takže ho kontrola ověřuje proti slovům.
     */
    public const string RECIPIENT = 'recipient';

    /**
     * Kdo je kdo (živá zkouška #2168): podklad o člověku nese v `content.role`, jestli je to řemeslník, za kterého parťák
     * píše ({@see self::SPEAKS_FOR}), nebo zákazník, kterému zpráva jde ({@see self::RECIPIENT}). Bez toho kontrola na
     * Haiku četla „pan Novák“ ze `speaks_for` jako zákazníka a hlásila jiného příjemce (přehrání: 5 z 9 omylů, s rolí 3 z 27).
     * Hodnoty jsou data pro model slovy, kterými o těch lidech mluví pokyn kontroly.
     */
    public const string ROLE = 'role';

    public const string ROLE_TRADESMAN = 'řemeslník';

    public const string ROLE_CUSTOMER = 'zákazník';

    /**
     * Podklad kontroly: co se v tomhle tahu doopravdy stalo u řemeslníka (#745, zakladatel: „Opora z tahu“).
     * Dodává ho kód z kroků tahu, model ho neposílá a není to druh tvrzení; slova zákazníka v něm nejsou.
     */
    public const string REACHED_TRADESMAN = 'reached_tradesman';

    /**
     * Podklad kontroly: za koho parťák mluví (zastupovaný člen, #1061), jeho jméno s oslovením ve všech pádech.
     * Dodává ho kód, jen když jméno zná; řemeslník je v odpovědi zákazníkovi tenhle člověk.
     */
    public const string SPEAKS_FOR = 'speaks_for';

    /**
     * Podklad kontroly: Bára se v tomhle tahu podívala do volných časů řemeslníka (#1208, zakladatel 19. 11. 2026:
     * „Jen když se podívala do kalendáře (Recommended)“; „nejde“ podpírají i slova řemeslníka, zakladatel 19. 11. 2026:
     * „Ano, jeho slova stačí (Recommended)“). Dodává ho nástroj ({@see CheckEvidence}), ne model.
     */
    public const string CALENDAR_CHECKED = 'calendar_checked';

    /**
     * Podklad kontroly: které dny období, na které se Bára v tomhle tahu ptala kalendáře, jsou před nejdřívějším
     * začátkem, takže se v nich čas už nestihne ověřit a o volnu v nich výsledek nic neříká (#714). Do kalendáře
     * se v nich nepodívala, proto nejsou v `calendar_checked`. Dodává ho nástroj ({@see CheckEvidence}), ne model.
     */
    public const string TOO_LATE_TO_VERIFY = 'too_late_to_verify';

    /**
     * Podklad kontroly: co Bára v tomhle tahu sama uložila nástrojem pro zákazníka, třeba adresu místa práce (#1681).
     * Dodává ho nástroj ({@see CheckEvidence}) ze vstupu svých úspěšných volání, ne model; co uložil, říká jeho obsah.
     */
    public const string SAVED_IN_TURN = 'saved_in_turn';

    /** Jméno schématu verdiktu, stejné pro všechny druhy kontroly. */
    public const string SCHEMA = 'claim_check';

    /** Přípona pole s důvodem odpovědi na otázku volajícího ({@see self::asked()}). */
    public const string REASON_SUFFIX = '_reason';

    /** Popis pole s důvodem; `%s` je jméno otázky. TODO(#746): nový text pro model bez evalu. */
    public const string ANSWER_REASON = 'Krátce, z čeho v podkladech plyne odpověď na %s; napiš to dřív, než ji dáš.';

    /** Nález, který model nevypsal (výstup mimo schéma): text dál nesmí. */
    private const string UNSPECIFIED = 'nález bez upřesnění';

    public function __construct(private Model $model, private CheckKinds $kinds, private TurnModes $modes) {}

    /**
     * Co v textu nemá oporu; prázdné = text smí dál. {@see verdict()} bez otázek navíc.
     *
     * @param  array<string, mixed>  $subject
     * @param  bool  $money  text je o penězích ({@see verdict()})
     * @return list<string>
     *
     * @throws ModelFailed když volání selže
     * @throws OffSchemaReply když model neodpověděl podle schématu (useknutá, odmítnutá odpověď)
     */
    public function findings(string $companyId, string $kind, array $subject, bool $money = false): array
    {
        return $this->verdict($companyId, $kind, $subject, money: $money)->findings;
    }

    /**
     * Nálezy a k nim odpovědi na otázky `$questions` z téhož volání ({@see CheckVerdict}). Otázka je pole ano/ne ve schématu
     * odpovědi za posouzenými místy; bez otázek je volání stejné jako dřív. Co kontrola neřekla jako `true`, je `false`.
     *
     * Nález ověří nezávislé opakování téže kontroly nad týmž vstupem (#2381, zakladatel 24. 12. 2026: „je to v podstate
     * kontrola proti spatne kontrole“, „pro vse“). Rozhoduje jeho verdikt celý, nálezy i odpovědi. Text bez nálezu se podruhé
     * neověřuje a opakování je nejvýš jedno.
     *
     * U peněz (`$money`) rozpor text nepustí (zakladatel 25. 12. 2026: „U peněz rozpor = karta (Doporučeno)“): když opakování
     * nic nenajde, platí celý první verdikt. Kam text po nálezu jde (karta, další pokus, předání), říká cesta volajícího.
     *
     * @param  string  $kind  jméno druhu kontroly z registru ({@see CheckKinds})
     * @param  array<string, mixed>  $subject  co kontrola posuzuje, ve tvaru, o kterém mluví instrukce druhu
     * @param  array<string, string>  $questions  jméno pole a popis, kdy je odpověď `true`
     * @param  bool  $money  text je o penězích: nález platí, i když ho opakování nepotvrdí
     *
     * @throws ModelFailed když volání selže
     * @throws OffSchemaReply když model neodpověděl podle schématu (useknutá, odmítnutá odpověď)
     */
    public function verdict(string $companyId, string $kind, array $subject, array $questions = [], bool $money = false): CheckVerdict
    {
        $prompt = $this->prompt($this->kinds->get($kind), $subject, $questions);
        $verdict = $this->ask($companyId, $prompt, array_keys($questions));

        if ($verdict->findings === []) {
            return $verdict;
        }
        $repeat = $this->ask($companyId, $prompt, array_keys($questions));

        return $money && $repeat->findings === [] ? $verdict : $repeat;
    }

    /**
     * Jedno volání kontroly a přečtený verdikt.
     *
     * @param  list<string>  $questions  jména otázek volajícího
     */
    private function ask(string $companyId, Prompt $prompt, array $questions): CheckVerdict
    {
        $answer = CompanyContext::actingFor($companyId, fn (): Reply => $this->model->reply($prompt));

        if ($answer->stopReason !== StopReason::EndTurn) {
            throw new OffSchemaReply("Kontrola tvrzení neodpověděla podle schématu (stop_reason {$answer->stopReason->value}).");
        }

        $output = $answer->outputObject();

        $found = self::found($output);

        return new CheckVerdict(array_map(self::finding(...), $found), self::answers($output, $questions), array_values(array_filter(array_map(self::quote(...), $found), fn (string $quote) => $quote !== '')));
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, string>  $questions
     */
    private function prompt(CheckKind $kind, array $subject, array $questions): Prompt
    {
        return new Prompt(
            system: '',
            messages: [Message::user($kind->heading()."\n".json_encode($subject, StrictSchema::JSON_FLAGS))],
            purpose: $kind->name(),
            outputSchema: new OutputSchema(self::SCHEMA, json_encode(self::schema($questions), StrictSchema::JSON_FLAGS)),
            // Levná třída nastavení: kontrola jen hledá tvrzení bez opory, přemýšlení nepotřebuje.
            effort: $this->modes->sideCallEffort(),
            thinking: $this->modes->sideCallThinking(),
            parallelToolCalls: false,
            stablePrefix: [PrefixSegment::short($kind->instructions())],
        );
    }

    /**
     * Schéma verdiktu: posouzená místa, každé s citací, důvodem a rozhodnutím, jestli je to nález. Rozhodnutí
     * je až za důvodem: skutečný model do seznamu psal i místa, o kterých sám napsal, že nález nejsou. Za nimi otázky
     * volajícího, každá také s důvodem před odpovědí ({@see self::asked()}).
     *
     * @param  array<string, string>  $questions
     * @return array<string, mixed>
     */
    private static function schema(array $questions): array
    {
        return StrictSchema::object([
            'checked' => [
                'type' => 'array',
                'description' => 'Místa textu, která kontrola posoudila, každé jednou. Nález je jen místo s is_finding = true; když takové není, text smí dál.',
                'items' => StrictSchema::object([
                    'quote' => ['type' => 'string', 'description' => 'Věta nebo její část, doslova z posuzovaného textu.'],
                    'reason' => ['type' => 'string', 'description' => 'Krátce, proč oporu má, nebo proč ji nemá a co by ji dalo.'],
                    'is_finding' => ['type' => 'boolean', 'description' => 'true = oporu nemá a text kvůli tomu nesmí dál; false = z důvodu plyne, že oporu má nebo ji nepotřebuje.'],
                ]),
            ],
            ...self::asked($questions),
        ]);
    }

    /**
     * Pole otázek volajícího: před každou odpovědí ano/ne její důvod, stejně jako u posouzených míst. Odpověď bez důvodu
     * skutečný model nad týmž vstupem střídal (živá zkouška #2311: „Ano.“ na otázku Báry 9× z 25 ano), ač v důvodech
     * míst souhlas řemeslníka sám popsal. Důvod kód nečte.
     *
     * @param  array<string, string>  $questions
     * @return array<string, array<string, string>>
     */
    private static function asked(array $questions): array
    {
        $fields = [];
        foreach ($questions as $name => $description) {
            $fields[$name.self::REASON_SUFFIX] = ['type' => 'string', 'description' => sprintf(self::ANSWER_REASON, $name)];
            $fields[$name] = ['type' => 'boolean', 'description' => $description];
        }

        return $fields;
    }

    /**
     * Místa s nálezem: posouzená místa s `is_finding = true`. Odpověď bez seznamu posouzených míst text nepustí a místo
     * bez rozhodnutí nebo mimo tvar je nález (fail-closed).
     *
     * @param  array<string, mixed>  $answer
     * @return list<mixed>
     */
    private static function found(array $answer): array
    {
        $checked = $answer['checked'] ?? null;

        return is_array($checked) ? array_values(array_filter($checked, fn (mixed $place) => ! is_array($place) || ($place['is_finding'] ?? true) !== false)) : [null];
    }

    /**
     * Odpovědi na otázky volajícího; cokoli jiného než `true` je `false`.
     *
     * @param  array<string, mixed>  $output
     * @param  list<string>  $names
     * @return array<string, bool>
     */
    private static function answers(array $output, array $names): array
    {
        $answers = [];
        foreach ($names as $name) {
            $answers[$name] = ($output[$name] ?? false) === true;
        }

        return $answers;
    }

    /** Citace místa s nálezem, nebo prázdný řetězec, když ji kontrola nenapsala. */
    private static function quote(mixed $finding): string
    {
        return is_array($finding) && is_string($finding['quote'] ?? null) ? $finding['quote'] : '';
    }

    /** Nález jako věta pro model, který text napsal: citace a důvod. */
    private static function finding(mixed $finding): string
    {
        $quote = self::quote($finding);
        $reason = is_array($finding) && is_string($finding['reason'] ?? null) ? $finding['reason'] : '';

        $parts = array_filter([$quote === '' ? '' : "„{$quote}“", $reason], fn (string $part) => $part !== '');

        return $parts === [] ? self::UNSPECIFIED : implode(': ', $parts);
    }
}
