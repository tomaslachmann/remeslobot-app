<?php

namespace App\Domain\Proposals\Types\Question\Contents\Learning;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Domain\Rules\RuleOrigin;

/**
 * Nabídka z pozorování (#1214, návrh #1207 §2.4): „Příště zákazníkům řeknu, že maluješ jen po svých podlahách. Mám si
 * to pamatovat pro příště?“ Jedna karta pro všechno, co se Bára učí s potvrzením. Nese větu, co se změní (`change`,
 * slova Báry), dohodu (`rule_kind`, `sentence`, u nahrazení `supersedes`), nabídnuté rozsahy s popiskem (`scopes`,
 * každý typ nejvýš jednou) a důkaz (`evidence`, adresy záznamů).
 *
 * Možnosti jsou typy rozsahů a „Ne“ (`discard`). Po volbě rozsahu karta provede odložený příkaz potvrzení dohody
 * ({@see AgreeRuleCommand}, původ `proposal`, odkaz na kartu); dohodu tak zapíše řemeslník, který vybral. „Ne“ ani
 * odpověď vlastními slovy nic nezapíše a odpověď zůstane v záznamu návrhu (§2.6).
 */
final readonly class LearningContent extends QuestionContentModule
{
    public const string NAME = 'learning';

    public const string DISCARD = 'discard';

    /** Znění otázky za větou, co se změní (S1 krok 4). */
    public const string QUESTION = 'Mám si to pamatovat pro příště?';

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
        ], ['supersedes' => PayloadSchema::TEXT]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        foreach (['change', 'rule_kind', 'sentence', ...(array_key_exists('supersedes', $payload) ? ['supersedes'] : [])] as $field) {
            PayloadFields::text($payload, $field, $code);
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
        $option = $answer['option'] ?? null;
        $scopes = is_array($payload['scopes'] ?? null) ? $payload['scopes'] : [];
        $scope = array_find($scopes, fn (mixed $scope) => is_array($scope) && ($scope['scope_type'] ?? null) === $option);
        if (! is_array($scope)) {
            return null;
        }

        return new CommandCall(AgreeRuleCommand::NAME, [
            'kind' => $payload['rule_kind'] ?? null,
            'scope_type' => $scope['scope_type'],
            'sentence' => $payload['sentence'] ?? null,
            ...array_intersect_key($scope, ['scope_id' => true]),
            ...array_intersect_key($payload, ['supersedes' => true]),
            'origin' => RuleOrigin::Proposal->value,
        ]);
    }

    /** Věta, co se změní, a otázka: řemeslník ji uslyší i v rozhovoru a odpovědět smí i větou. */
    public function spokenQuestion(array $payload): string
    {
        $change = $payload['change'] ?? null;

        return is_string($change) ? "{$change} ".self::QUESTION : self::QUESTION;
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
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private static function scopeTypes(array $payload): array
    {
        $scopes = is_array($payload['scopes'] ?? null) ? $payload['scopes'] : [];

        return array_values(array_filter(array_map(fn (mixed $scope) => is_array($scope) && is_string($scope['scope_type'] ?? null) ? $scope['scope_type'] : null, $scopes)));
    }
}
