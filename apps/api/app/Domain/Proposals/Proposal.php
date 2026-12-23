<?php

namespace App\Domain\Proposals;

use App\Domain\Proposals\Actions\RequestSignature;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Návrh (CONTEXT: Návrh): odložený příkaz parťáka, který čeká na rozhodnutí řemeslníka
 * (ADR 0041). Kořen agregátu; mění se jen akcemi modulu přes {@see Proposals}.
 *
 * @property string $id
 * @property string $company_id
 * @property string $type
 * @property string $subject_type
 * @property string $subject_id
 * @property array<string, mixed> $payload
 * @property string $payload_hash
 * @property ProposalStatus $status
 * @property bool $requires_signature
 * @property array<string, mixed>|null $answer
 * @property string|null $answered_by
 * @property CarbonImmutable|null $answered_at
 * @property string|null $signature
 * @property string|null $answered_by_device_id
 * @property string|null $answered_by_key_fingerprint
 * @property array{requested_by: string, requested_at: string, said: string|null, payload_hash: string}|null $signature_request
 * @property string|null $follow_up
 * @property CarbonImmutable|null $follow_up_at
 * @property int $follow_up_failures
 * @property CarbonImmutable|null $reminded_at
 * @property CarbonImmutable|null $cancel_offered_at
 * @property CarbonImmutable|null $withdrawn_at
 * @property SettlementOutcome|null $outcome
 * @property CarbonImmutable|null $settled_at
 * @property string|null $supersedes_id
 * @property array{reason: string, for?: string, facts: array<string, mixed>}|null $withdrawal proč a za koho byla stažená (karta bez místa v rozhovoru stažená systémem za nikoho) ({@see Withdrawals\WithdrawalReasons})
 * @property string|null $group_key
 * @property string $idempotency_key
 * @property string|null $turn_id
 * @property string|null $tool_call_id
 * @property string|null $agent_version
 * @property string|null $rule_version_id verze dohody, podle které krok z myšlení vznikl (#1219)
 * @property string|null $rule_subject_type subjekt složky, ve které Bára tu dohodu viděla ({@see self::citedIn()})
 * @property string|null $rule_subject_id
 * @property CarbonImmutable|null $erased_at obsah vyprázdnil výmaz člověka ({@see PersonErasure\ProposalsErasureStep}); takový návrh se už neprovádí
 * @property int $version
 */
final class Proposal extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'proposals';

    protected $guarded = [];

    /** Co řemeslník odpovědí řekl ({@see Answer::wordsOf()}). */
    public function answerWords(): ?string
    {
        return Answer::wordsOf($this->answer ?? []);
    }

    /** Jeho zprávy z tahu v rozhovoru ({@see Answer::messageOf()}). */
    public function answerMessage(): ?string
    {
        return Answer::messageOf($this->answer ?? []);
    }

    /**
     * Platná žádost o podpis ({@see RequestSignature}, #1810): kdo o podpis žádá, kdy a jeho slova. Jen dokud karta čeká,
     * podpis chce a má obsah, ke kterému žádost vznikla; po změně karty žádost zaniká. `null` = žádná nebo neplatná.
     *
     * @return array{requested_by: string, requested_at: string, said: string|null}|null
     */
    public function signatureRequest(): ?array
    {
        $request = $this->signature_request;
        if ($request === null || ! $this->requires_signature || ! in_array($this->status, ProposalStatus::open(), true) || $request['payload_hash'] !== $this->payload_hash) {
            return null;
        }

        return ['requested_by' => $request['requested_by'], 'requested_at' => $request['requested_at'], 'said' => $request['said']];
    }

    /** Složka, proti které se odkaz na dohodu ověřil (#1219, review #2090 S1); karta bez odkazu žádnou nemá. */
    public function citedIn(): ?SubjectRef
    {
        return $this->rule_subject_type === null || $this->rule_subject_id === null ? null : new SubjectRef($this->rule_subject_type, $this->rule_subject_id);
    }

    /** Přímý předchůdce, kterého návrh nahradil; `null`, když nikoho nenahradil. */
    public function predecessor(): ?self
    {
        return $this->supersedes_id === null ? null : self::query()->find($this->supersedes_id);
    }

    /** Přímý nástupce (stopa v deníku). */
    public function successorId(): ?string
    {
        return self::successorOf($this->id);
    }

    /**
     * Poslední otázka řetězu nahrazení (Q1→Q2→Q3 dá Q3), na kterou má smysl odkázat řemeslníka;
     * `null`, když návrh nikdo nenahradil. Nástupce je vždy novější než předchůdce, řetěz je konečný.
     */
    public function latestSuccessorId(): ?string
    {
        $latest = null;
        for ($next = $this->successorId(); $next !== null; $next = self::successorOf($next)) {
            $latest = $next;
        }

        return $latest;
    }

    private static function successorOf(string $id): ?string
    {
        return self::query()->where('supersedes_id', $id)->first(['id'])?->id;
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'answer' => 'array',
            'signature_request' => 'array',
            'withdrawal' => 'array',
            'status' => ProposalStatus::class,
            'outcome' => SettlementOutcome::class,
            'requires_signature' => 'boolean',
            'answered_at' => 'immutable_datetime',
            'follow_up_at' => 'immutable_datetime',
            'reminded_at' => 'immutable_datetime',
            'cancel_offered_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
            'erased_at' => 'immutable_datetime',
            'follow_up_failures' => 'integer',
            'version' => 'integer',
        ];
    }

    /**
     * Obsah vyprázdnil výmaz člověka (#296). Taková karta už nic nespouští: exekutor ji neprovede, zákazníkovi po ní
     * nikdo nepíše, odpověď se nepředává a v rozhovoru řemeslníka po ní nevznikne tah
     * (výjimka {@see self::erasedByOwnCommand()}). Jedna definice pro všechny,
     * kdo na vyřízení nebo odpověď karty navazují.
     */
    public function erased(): bool
    {
        return $this->erased_at !== null;
    }

    /**
     * Vyprázdnila se karta příkazem, který sama spustila (schválený výmaz, #1568)? Pozná se podle pořadí: exekutor ji
     * vyřídil jako schválenou až po vyprázdnění. Schválenou kartu, kterou vyprázdnil cizí výmaz před provedením, vyřídí
     * jako neprovedenou, a dřív provedená má vyřízení před vyprázdněním.
     */
    public function erasedByOwnCommand(): bool
    {
        return $this->erased_at !== null && $this->outcome === SettlementOutcome::Approved && $this->settled_at !== null && $this->settled_at >= $this->erased_at;
    }
}
