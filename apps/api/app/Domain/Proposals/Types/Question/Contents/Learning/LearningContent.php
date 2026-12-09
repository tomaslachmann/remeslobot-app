<?php

namespace App\Domain\Proposals\Types\Question\Contents\Learning;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\AnsweredBySentence;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Domain\Rules\RuleOrigin;

/**
 * Nabídka z pozorování (#1214, návrh #1207 §2.4): „Příště zákazníkům řeknu, že maluješ jen po svých podlahách. Mám si
 * to pamatovat pro příště?“ Jedna karta pro všechno, co se Bára učí s potvrzením. Nese větu, co se změní (`change`,
 * slova Báry), dohodu (`rule_kind`, `sentence`, u nahrazení `replaces`: ID a věta nahrazované dohody, ať karta řekne,
 * kterou dohodu volba ukončí), nabídnuté rozsahy s popiskem (`scopes`, každý typ nejvýš jednou) a důkaz (`evidence`,
 * adresy záznamů).
 *
 * Možnosti jsou typy rozsahů a „Ne“ (`discard`). Po volbě rozsahu karta provede odložený příkaz potvrzení dohody
 * ({@see AgreeRuleCommand}, původ `proposal`, odkaz na kartu); dohodu tak zapíše řemeslník, který vybral. „Ne“ ani
 * odpověď vlastními slovy nic nezapíše a odpověď zůstane v záznamu návrhu (§2.6). Do rozhovoru jde popisek volby,
 * ne její kód. Řemeslník smí odpovědět i větou v rozhovoru a Bára ji zapíše jako ťuknutí ({@see AnsweredBySentence}, #1809).
 */
final readonly class LearningContent extends QuestionContentModule implements AnsweredBySentence
{
    public const string NAME = 'learning';

    public const string DISCARD = 'discard';

    /** Znění otázky za větou, co se změní (S1 krok 4). */
    public const string QUESTION = 'Mám si to pamatovat pro příště?';

    /** Volba „Ne“, jak ji řemeslník řekl. */
    public const string DISCARD_WORDS = 'Ne';

    /** Co volba ukončí, jako na kartě z věty řemeslníka ({@see AgreeRuleCommand::text()}). */
    public const string REPLACES = 'Nahradí dohodu „%s“';

    public function name(): string
    {
        return self::NAME;
    }

    protected function shape(): array
    {
        return PayloadSchema::object([
            'kind' => PayloadSchema::names($this->name()),
            'change' => PayloadSchema::TEXT,
            'rule_kind' => PayloadSchema::TEXT,
            'sentence' => PayloadSchema::TEXT,
            'scopes' => [...PayloadSchema::listOf(self::scopeShape()), 'minItems' => 1],
            'evidence' => [...PayloadSchema::listOf(PayloadSchema::TEXT), 'minItems' => 1],
        ], ['replaces' => self::replacesShape()]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        foreach (['change', 'rule_kind', 'sentence'] as $field) {
            PayloadFields::text($payload, $field, $code);
        }
        if (array_key_exists('replaces', $payload)) {
            $replaces = PayloadFields::object($payload, 'replaces', $code);
            PayloadSchema::only($replaces, self::replacesShape(), $code);
            PayloadFields::text($replaces, 'rule_id', $code);
            PayloadFields::text($replaces, 'sentence', $code);
        }
        PayloadFields::texts($payload, 'evidence', $code);
        $scopes = $payload['scopes'] ?? null;
        if (! is_array($scopes) || ! array_is_list($scopes) || $scopes === []) {
            throw new Rejection($code, 'Pole scopes musí být neprázdný seznam.');
        }
        foreach ($scopes as $scope) {
            $scope = PayloadFields::object(['scope' => $scope], 'scope', $code);
            PayloadSchema::only($scope, self::scopeShape(), $code);
            PayloadFields::text($scope, 'label', $code);
            if (array_key_exists('scope_id', $scope)) {
                PayloadFields::text($scope, 'scope_id', $code);
            }
        }
        PayloadFields::texts(['scope_type' => array_column($scopes, 'scope_type')], 'scope_type', $code);
    }

    public function options(array $payload): array
    {
        return [...self::scopeTypes($payload), self::DISCARD];
    }

    /** Po volbě rozsahu dohoda na něm s původem `proposal`; „Ne“ ani vlastní slova kód neprovede. */
    public function command(array $payload, array $answer): ?CommandCall
    {
        $scope = self::chosenScope($payload, $answer);
        if ($scope === null) {
            return null;
        }

        return new CommandCall(AgreeRuleCommand::NAME, [
            'kind' => $payload['rule_kind'] ?? null,
            'scope_type' => $scope['scope_type'],
            'sentence' => $payload['sentence'] ?? null,
            ...array_intersect_key($scope, ['scope_id' => true]),
            ...(is_array($payload['replaces'] ?? null) ? ['supersedes' => $payload['replaces']['rule_id'] ?? null] : []),
            'origin' => RuleOrigin::Proposal->value,
        ]);
    }

    /** Věta, co se změní, u nahrazení i kterou dohodu volba ukončí, a otázka; řemeslník ji uslyší i v rozhovoru a v pushi. */
    public function spokenQuestion(array $payload): string
    {
        $replaces = is_array($payload['replaces'] ?? null) ? $payload['replaces']['sentence'] ?? null : null;

        return implode(' ', array_filter([
            is_string($payload['change'] ?? null) ? $payload['change'] : null,
            is_string($replaces) ? sprintf(self::REPLACES, $replaces) : null,
            self::QUESTION,
        ]));
    }

    /** Popisek zvoleného rozsahu, u „Ne“ „Ne“; vlastní slova zůstanou jeho. */
    public function spokenAnswer(array $payload, array $answer): ?string
    {
        if (($answer['option'] ?? null) === self::DISCARD) {
            return self::DISCARD_WORDS;
        }
        $label = self::chosenScope($payload, $answer)['label'] ?? null;

        return is_string($label) ? $label : parent::spokenAnswer($payload, $answer);
    }

    /**
     * Nabídnutý rozsah, který řemeslník vybral; „Ne“ ani vlastní slova žádný nevyberou.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $answer
     * @return array<mixed>|null
     */
    private static function chosenScope(array $payload, array $answer): ?array
    {
        $option = $answer['option'] ?? null;
        $scopes = is_array($payload['scopes'] ?? null) ? $payload['scopes'] : [];
        $scope = array_find($scopes, fn (mixed $scope) => is_array($scope) && ($scope['scope_type'] ?? null) === $option);

        return is_array($scope) ? $scope : null;
    }

    /**
     * Nabídnutý rozsah: typ, u člověka nebo zakázky ID a popisek pro kartu.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function scopeShape(): array
    {
        return PayloadSchema::object(['scope_type' => PayloadSchema::TEXT, 'label' => PayloadSchema::TEXT], ['scope_id' => PayloadSchema::TEXT]);
    }

    /**
     * Nahrazovaná dohoda: ID verze pro příkaz a její věta, kterou karta řekne.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function replacesShape(): array
    {
        return PayloadSchema::object(['rule_id' => PayloadSchema::TEXT, 'sentence' => PayloadSchema::TEXT]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private static function scopeTypes(array $payload): array
    {
        $scopes = is_array($payload['scopes'] ?? null) ? $payload['scopes'] : [];

        return array_values(array_filter(array_map(fn (mixed $scope) => is_array($scope) && is_string($scope['scope_type'] ?? null) ? $scope['scope_type'] : null, $scopes)));
    }
}
