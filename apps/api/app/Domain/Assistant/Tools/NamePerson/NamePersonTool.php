<?php

namespace App\Domain\Assistant\Tools\NamePerson;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Names\NameForms;
use App\Support\Tenancy\CompanyContext;

/**
 * Zápisový nástroj `name_person` (#458): řemeslník větou člověka pojmenuje, přejmenuje, nebo opraví,
 * jak se o něm mluví („Horáková se vdala, je z ní Dvořáková“, „Malému říkej Pepa“). Tvary dodává
 * model přímo ve volání stejně jako na pozadí ({@see NameForms}), takže druhé volání modelu není
 * potřeba; kód je jen uloží. Stejně uloží oslovení zákazníka (`vocative`, #56), které řemeslník řekl nebo potvrdil. Zapíše jen člověka určeného jistě: `person_id`, celé dosavadní jméno,
 * nebo telefon či e-mail přesnou shodou. Část jména by přepsala jiného člověka („Novák“ najde
 * i Marii Novákovou), proto vrátí kandidáty i pro jednoho člověka a zápis nechá na volání s jeho
 * `person_id`. Kontakty parťák za uživatele zapíše rovnou (`FreeForUser`); jen v rozhovoru
 * s řemeslníkem, zákazník data lidí nezmění (`CustomerNever`).
 *
 * `name` je nepovinné (živé ověření 5. 12. 2026 na Haiku): zákazník z výlohy nemá jméno ani kontakt, takže ho určí jen
 * `person_id` z hledání nebo ze záznamu zakázky; povinné `name` vedlo Báru k tomu, že jméno bez telefonu nezapsala.
 */
final readonly class NamePersonTool implements TurnTool
{
    public const string NAME = 'name_person';

    /** Kolik lidí, které jméno neurčuje jistě, model dostane na výběr. */
    private const int CANDIDATES = 5;

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string VOCATIVE = 'Jen když řemeslník řekl nebo potvrdil, jak zákazníka oslovit ve zprávách: celé oslovení v 5. pádě přesně podle něj (pane Nováku, paní Horáková, Jano). '
        .'Kód ho dá do pozdravu zpráv ze šablon („Dobrý den, pane Nováku.“). Sám ho ze jména neskládej: když ho řemeslník neřekl, pole vynech a zůstane, jak je (s novým jménem se staré oslovení zruší). Prázdný text oslovení zruší.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string VOCATIVE_DROPPED = ' S novým jménem se zrušilo potvrzené oslovení zákazníka, pozdrav zpráv je zase jen „Dobrý den“. Řekni to řemeslníkovi; platí-li staré oslovení dál nebo řekne nové, pošli ho ve vocative.';

    /** Co dál, přímo u kandidátů: tady se model rozhoduje, jestli zapíše, nebo se zeptá. */
    private const string AFTER_CANDIDATES = 'Nic se neuložilo. Sedí-li řemeslníkova věta na jediného kandidáta, i jen příjmením, hned pošli name_person znovu s jeho person_id a novým celým jménem. Řekl to řemeslník sám, potvrzení nepotřebuješ, neptej se ho. '
        .'Když je kandidátů víc nebo věta nesedí (jiné křestní jméno, jiný rod), zeptej se řemeslníka, koho myslí.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Zapíše jméno člověka, které řekl řemeslník: pojmenuje člověka bez jména, přejmenuje ho, nebo opraví krátké jméno či tvar. '
        .'Volej hned, jak řemeslník o někom řekne, jak se jmenuje („ta Vinohradská, to je paní Horáková“), i u zákazníka bez jména a kontaktu: neptej se a telefon ani nic dalšího nechtěj. '
        .'Koho: person_id (ID nebo adresa people/… z hledání, ze záznamu zakázky nebo z kandidátů), jinak name s jeho dosavadním celým jménem, telefonem či e-mailem. '
        .'display_name je nové celé jméno v 1. pádě, jak ho řekl řemeslník; co řekl jen zákazník, nepřidávej. Krátké jméno, iniciálu a pády vyplň sám a řemeslníkovi je neukazuj. '
        .'Vrátí-li výsledek kandidáty: sedí-li na řemeslníkova slova jeden, pošli jeho person_id, jinak se zeptej, koho myslí. V odpovědi jednou větou řekni, koho a na co jsi změnil.';

    /** Volání bez člověka: ani `person_id`, ani `name`. TODO(#746): změna textu pro model bez evalu. */
    public const string NO_TARGET = 'Nic se neuložilo: chybí, koho myslíš. Pošli person_id (adresa people/… z hledání nebo ze záznamu zakázky), nebo jeho dosavadní jméno, telefon či e-mail v name.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'person_id' => ['type' => 'string', 'description' => 'ID nebo adresa people/… člověka z hledání, ze záznamu zakázky nebo z kandidátů, i z dřívějšího tahu. S ním name vynech.'],
                'name' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Jen bez person_id: jeho dosavadní celé jméno v 1. pádě (nebo tolik z něj, kolik řekl), telefon či e-mail. Nové jméno sem nepatří, to je display_name.'],
                'display_name' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Nové celé jméno, jen když ho řemeslník dává nebo mění. Řekne-li jen nové příjmení, křestní jméno nech (Petr Malý, nově Velký → Petr Velký). Krátké jméno, iniciála a pády pak musí být z tohoto nového jména, ne ze starého. Když opravuje jen tvar nebo krátké jméno, vynech ho.'],
                ...NameForms::schemaProperties(),
                'vocative' => ['type' => 'string', 'maxLength' => NameForms::MAX_SALUTATION_LENGTH, 'description' => self::VOCATIVE],
            ],
            'required' => array_keys(NameForms::schemaProperties()),
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return NamePerson::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $actions = app(Actions::class);
        $earlier = $actions->completed($run->actor(), NamePerson::class, $run->idempotencyKey);
        if ($earlier !== null) {
            // Obnovené volání: člověk se už jmenuje nově, hledání podle starého jména by ho nenašlo
            // a model by dostal lživé „nikoho takového“. Původní výsledek, jako podržení termínu.
            return self::outcome($earlier);
        }
        $target = array_filter([$call->input['person_id'] ?? null, $call->input['name'] ?? null], fn (mixed $value): bool => is_string($value) && trim($value) !== '');
        if ($target === []) {
            return ToolOutcome::error(self::NO_TARGET);
        }
        [$person, $candidates] = CompanyContext::run($run->turn->companyId, fn (): array => PersonTargets::certain($call, self::CANDIDATES));
        if ($person === null) {
            return PersonTargets::unresolved(self::NAME, $candidates, self::AFTER_CANDIDATES, $call, SearchRecordsTool::NAME);
        }
        [$displayName, $vocative] = array_map(fn (string $key): ?string => is_string($call->input[$key] ?? null) ? $call->input[$key] : null, ['display_name', 'vocative']);

        return self::outcome($actions->run($run->actor(), new NamePerson($person->id, $displayName, array_intersect_key($call->input, NameForms::schemaProperties()), $vocative), $run->idempotencyKey));
    }

    /** Text je z dat výsledku akce, takže je po obnově stejný. */
    private static function outcome(Result $result): ToolOutcome
    {
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, "Neuloženo: {$result->reason}");
        }
        $before = $result->data['before'] ?? null;
        $after = $result->data['after'] ?? null;

        // Nové jméno potvrzené oslovení zrušilo: Bára to musí vědět, výsledek to jinak říká jen chybějící závorkou.
        $dropped = ($result->data['vocative_dropped'] ?? false) === true ? self::VOCATIVE_DROPPED : '';

        return ToolOutcome::fromAction($result, 'Uloženo: '.(is_string($before) ? $before : '').' → '.(is_string($after) ? $after : '').'. Sedí krátké jméno a tvary na nové jméno? Když ne, hned je oprav dalším voláním s novým jménem v name, neptej se.'.$dropped);
    }
}
