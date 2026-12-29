<?php

namespace App\Domain\Rules\Internal;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\SigningDevice;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\ComposesSentence;
use App\Domain\Rules\Kinds\RequiresSignedConsent;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RuleVersion;
use App\Domain\Rules\Scopes\ScopeTypes;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Ověřený vstup nové verze dohody: druh a rozsah z registrů, parametry podle druhu, rozsah, na
 * kterém druh smí platit, původ a kanonická věta. Druh, který větu skládá sám ({@see ComposesSentence}), ji
 * složí z ověřených parametrů a věta volajícího se nečte. Nese i otisk klíče, kterým řemeslník dohodu podepsal (#1617).
 */
final readonly class RuleDraft
{
    /**
     * @param  array<string, mixed>  $params
     */
    private function __construct(
        public RuleKind $kind,
        public string $scopeType,
        public string $scopeId,
        public array $params,
        public string $sentence,
        public RuleOrigin $origin,
        public ?string $originRef,
        public ?string $signedKeyFingerprint,
        public bool $prevails,
    ) {}

    /**
     * `$signedBy` je zařízení, jehož podpis `Actions::run` ověřil; bez něj je dohoda nepodepsaná.
     *
     * @throws Rejection
     * @throws ModelNotFoundException člověk nebo zakázka rozsahu z jiné firmy (404)
     */
    public static function from(AgreeRule $command, string $companyId, ?SigningDevice $signedBy = null): self
    {
        $kind = app(RuleKinds::class)->get($command->kind);
        $scope = app(ScopeTypes::class)->get($command->scopeType);
        if (! in_array($scope->name(), $kind->scopeTypes(), true)) {
            throw new Rejection('scope_not_allowed', 'Tenhle druh dohody na takovém rozsahu platit nemůže.');
        }
        $origin = RuleOrigin::tryFrom($command->origin) ?? throw new Rejection('invalid_rule_origin', 'Neznámý původ dohody.');
        if ($origin === RuleOrigin::PersonMerge) {
            throw new Rejection('invalid_rule_origin', 'Tenhle původ vzniká jen sloučením lidí.');
        }
        if ($command->originRef !== null && ! Str::isUuid($command->originRef)) {
            throw new Rejection('invalid_rule_origin', 'Původ dohody musí odkazovat na záznam.');
        }
        $params = $kind->params($command->params);
        $sentence = $kind instanceof ComposesSentence ? $kind->sentence($params) : trim($command->canonicalSentence);
        if ($sentence === '') {
            throw new Rejection('canonical_sentence_required', 'Dohoda potřebuje větu, kterou potvrdíš.');
        }

        return new self(
            $kind,
            $scope->name(),
            $scope->scopeId($command->scopeId, $companyId),
            $params,
            $sentence,
            $origin,
            $command->originRef === null ? null : strtolower($command->originRef),
            $signedBy?->keyFingerprint,
            $command->prevails,
        );
    }

    /**
     * Musí dohodu druhu `$kind` s ověřenými parametry `$params` podepsat zařízení ({@see RequiresSignedConsent})?
     *
     * @param  array<string, mixed>  $params
     */
    public static function needsSignature(RuleKind $kind, array $params): bool
    {
        return $kind instanceof RequiresSignedConsent && $kind->requiresSignature($params);
    }

    /** @throws Rejection `signature_required` dohoda, která podpis chce, ho nemá */
    public function requireSignature(): void
    {
        if ($this->signedKeyFingerprint === null && self::needsSignature($this->kind, $this->params)) {
            throw new Rejection('signature_required', 'Tuhle dohodu musíš potvrdit Face ID nebo kódem telefonu.');
        }
    }

    /**
     * Táž dohoda na jiném rozsahu téhož typu (sloučení lidí, #1111): druh, parametry i kanonická věta
     * zůstanou i s podpisem, mění se jen ID rozsahu a původ. Přednost ve střetu ne: platí nad dohodami staršími než ona a
     * nová verze by omládla i nad zákaz řečený mezitím, Bára se proto při střetu zeptá znovu.
     */
    public static function movedTo(RuleVersion $version, string $scopeId, RuleOrigin $origin, string $originRef): self
    {
        return self::again($version, $scopeId, $origin, $originRef, prevails: false);
    }

    /**
     * Táž dohoda řečená znovu a s předností ve střetu (#2470): řemeslník u nové dohody, která se s ní kříží, řekl „jednej
     * sama“. Zůstane i s podpisem, původ je karta, na které to řekl.
     */
    public static function prevailingAgain(RuleVersion $version, RuleOrigin $origin, ?string $originRef): self
    {
        return self::again($version, $version->scope_id, $origin, $originRef, prevails: true);
    }

    /** Tenhle návrh s předností ve střetu. */
    public function prevailing(): self
    {
        return new self($this->kind, $this->scopeType, $this->scopeId, $this->params, $this->sentence, $this->origin, $this->originRef, $this->signedKeyFingerprint, prevails: true);
    }

    private static function again(RuleVersion $version, string $scopeId, RuleOrigin $origin, ?string $originRef, bool $prevails): self
    {
        /** @var array<string, mixed> $params */
        $params = json_decode($version->params, true, flags: JSON_THROW_ON_ERROR);

        return new self(
            app(RuleKinds::class)->get($version->kind),
            $version->scope_type,
            $scopeId,
            $params,
            $version->canonical_sentence,
            $origin,
            $originRef,
            $version->signed_key_fingerprint,
            $prevails,
        );
    }
}
