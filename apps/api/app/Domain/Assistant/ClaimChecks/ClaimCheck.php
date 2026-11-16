<?php

namespace App\Domain\Assistant\ClaimChecks;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKind;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKinds;
use App\Domain\Assistant\Modes\TurnModes;
use App\Support\Tenancy\CompanyContext;
use UnexpectedValueException;

/**
 * Kontrolní volání modelu (návrh §2.2): volný text ověřit kódem nejde, proto model posoudí, jestli
 * v něm Bára neříká něco, co nemá oporu. Co hledá a o co se smí opřít, říká druh kontroly
 * ({@see CheckKind}, #846); první je odpověď zákazníkovi. Volání, strict výstup
 * `{unsupported_claims, found}` a jeho čtení jsou pro všechny druhy stejné.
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
     * Podklad kontroly: co se v tomhle tahu doopravdy stalo u řemeslníka (#745, zakladatel: „Opora z tahu“).
     * Dodává ho kód z kroků tahu, model ho neposílá a není to druh tvrzení; slova zákazníka v něm nejsou.
     */
    public const string REACHED_TRADESMAN = 'reached_tradesman';

    /**
     * Podklad kontroly: za koho parťák mluví (zastupovaný člen, #1061), jeho jméno s oslovením ve všech pádech.
     * Dodává ho kód, jen když jméno zná; řemeslník je v odpovědi zákazníkovi tenhle člověk.
     */
    public const string SPEAKS_FOR = 'speaks_for';

    public function __construct(private Model $model, private CheckKinds $kinds, private TurnModes $modes) {}

    /**
     * Co v textu nemá oporu; prázdné = text smí dál.
     *
     * @param  string  $kind  jméno druhu kontroly z registru ({@see CheckKinds})
     * @param  array<string, mixed>  $subject  co kontrola posuzuje, ve tvaru, o kterém mluví instrukce druhu
     * @return list<string>
     *
     * @throws ModelFailed když volání selže
     * @throws UnexpectedValueException když model neodpověděl podle schématu (useknutá, odmítnutá odpověď)
     */
    public function findings(string $companyId, string $kind, array $subject): array
    {
        $prompt = $this->prompt($this->kinds->get($kind), $subject);
        $answer = CompanyContext::actingFor($companyId, fn (): Reply => $this->model->reply($prompt));

        if ($answer->stopReason !== StopReason::EndTurn) {
            throw new UnexpectedValueException("Kontrola tvrzení neodpověděla podle schématu (stop_reason {$answer->stopReason->value}).");
        }

        return self::parsed($answer->outputObject());
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    private function prompt(CheckKind $kind, array $subject): Prompt
    {
        return new Prompt(
            system: '',
            messages: [Message::user($kind->heading()."\n".json_encode($subject, StrictSchema::JSON_FLAGS))],
            purpose: $kind->name(),
            outputSchema: new OutputSchema('claim_check', json_encode(StrictSchema::object([
                'unsupported_claims' => ['type' => 'boolean'],
                'found' => ['type' => 'array', 'items' => ['type' => 'string']],
            ]), StrictSchema::JSON_FLAGS)),
            // Levná třída nastavení (návrh §2.2): kontrola jen hledá tvrzení bez opory, přemýšlení nepotřebuje;
            // v evalech platí přepsání (`evals:run --thinking --effort`), jinak by model, který `off` neumí, padal tady.
            effort: $this->modes->effortOverride() ?? Effort::Low,
            thinking: $this->modes->thinkingOverride() ?? Thinking::Off,
            parallelToolCalls: false,
            stablePrefix: [PrefixSegment::short($kind->instructions())],
        );
    }

    /**
     * Rozporná odpověď modelu text nepustí: stačí příznak, nebo nález.
     *
     * @param  array<string, mixed>  $answer
     * @return list<string>
     */
    private static function parsed(array $answer): array
    {
        $found = array_values(array_filter(is_array($answer['found'] ?? null) ? $answer['found'] : [], is_string(...)));

        return $found === [] && ($answer['unsupported_claims'] ?? true) !== false ? ['nález bez upřesnění'] : $found;
    }
}
