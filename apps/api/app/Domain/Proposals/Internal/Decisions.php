<?php

namespace App\Domain\Proposals\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Allowances\CardAllowances;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Events\ProposalAnswered;
use App\Domain\Proposals\Events\ProposalWithdrawn;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\RoomTimeline;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Rozhodnutí o návrhu, společné akcím modulu. Rozhodnutí je podmíněný zápis
 * `UPDATE … WHERE status IN (pending, cancel_offered)` (ADR 0038): ze souběžných odpovědí
 * vyhraje první a druhá dostane odmítnutí `already_decided` („už vyřízeno“), ne „zastaralé“.
 */
final class Decisions
{
    /**
     * Odpověď z karty. S volbou „příště se neptat“ ({@see Answer::ALLOW}, #488) se v téže transakci zapíše i povolení jako
     * dohoda; volba je sama potvrzením. Nejde-li povolení dát, nezapíše se nic, ani odpověď.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     *
     * @throws Rejection
     */
    public static function answer(ActionContext $context, string $proposalId, array $answer, ?string $signedHash, ?string $signature): array
    {
        self::actor($context, ActorKind::Tradesman, 'answer_by_tradesman', 'Na návrh odpovídá jen řemeslník.');

        $allow = array_key_exists(Answer::ALLOW, $answer) ? PayloadFields::object($answer, Answer::ALLOW, 'invalid_answer') : null;

        return self::decideAnswer($context, $proposalId, array_diff_key($answer, [Answer::ALLOW => true]), $signedHash, $signature, allow: $allow);
    }

    /**
     * Bára za uživatele zavře návrh podle jeho odpovědi v rozhovoru (#616): stejné rozhodnutí jako
     * odpověď řemeslníka, ze souběhu vyhrává první. Smí jen parťák, který jedná za uživatele. `$entryId` je záznam
     * rozhovoru, ve kterém to řekl ({@see Answer::ENTRY}).
     *
     * @return array<string, mixed>
     *
     * @throws Rejection
     */
    public static function answerInConversation(ActionContext $context, string $proposalId, string $said, ?string $message = null, ?string $entryId = null): array
    {
        return self::forUser($context, $proposalId, ['text' => $said], [Answer::MESSAGE => $message, Answer::ENTRY => $entryId]);
    }

    /**
     * Bára za uživatele odpoví na návrh tak, jak by odpověděl na kartě (`$answer` ve tvaru odpovědi z karty, #1604):
     * stejné rozhodnutí, stejný druh návrhu i stejné vyřízení jako ťuknutí. Smí jen parťák, který jedná za uživatele;
     * `$message` jsou jeho zprávy z tahu a `$said` jeho slova, podle kterých Bára vybrala možnost, `$entryId`
     * záznam rozhovoru, ve kterém je řekl ({@see Answer::ENTRY}); všechno se uloží vedle odpovědi.
     * S `$awaitedInTurn` se vedle odpovědi uloží, že na výsledek karty čeká tah, který ji zapsal
     * ({@see CardConversation::AWAITED}, #1821); rozhoduje o tom volající, bez něj se znak nezapíše.
     * Zavření předání v rozhovoru (#616) ho nemá.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     *
     * @throws Rejection
     */
    public static function answerForUser(ActionContext $context, string $proposalId, array $answer, ?string $message = null, ?string $said = null, bool $awaitedInTurn = false, ?string $entryId = null): array
    {
        return self::forUser($context, $proposalId, $answer, [Answer::SAID => $said, Answer::MESSAGE => $message, Answer::ENTRY => $entryId, CardConversation::AWAITED => $awaitedInTurn ?: null]);
    }

    /**
     * Kartu vyřídí dohoda o samostatnosti (#1613 část C; zakladatel 8. 12. 2026: „Kartu schválí dohoda“): stejné
     * rozhodnutí a vyřízení jako {@see self::answerForUser()}, bez jeho zpráv a slov, se znakem {@see Answer::BY_AGREEMENT}
     * vedle odpovědi, ať odpověď dohody není jeho výrok. Jestli dohoda platí a jestli je podepsaná, takže nahradí podpis
     * karty (`$replacesSignature`, #1617), hlídá volající akce.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     *
     * @throws Rejection
     */
    public static function answerByAgreement(ActionContext $context, string $proposalId, array $answer, bool $awaitedInTurn = false, bool $replacesSignature = false): array
    {
        return self::forUser($context, $proposalId, $answer, [Answer::BY_AGREEMENT => true, CardConversation::AWAITED => $awaitedInTurn ?: null], $replacesSignature);
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array<string, string|true|null>  $beside  co se uloží vedle odpovědi; `null` se vynechá
     * @return array<string, mixed>
     *
     * @throws Rejection
     */
    private static function forUser(ActionContext $context, string $proposalId, array $answer, array $beside, bool $replacesSignature = false): array
    {
        if (! $context->actor->assistsUser()) {
            throw new Rejection('answer_by_tradesman', 'Takhle odpovídá jen parťák za uživatele.');
        }

        return self::decideAnswer($context, $proposalId, $answer, null, null, array_filter($beside, fn (mixed $value) => $value !== null), $replacesSignature);
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array<string, mixed>  $beside  co se uloží vedle odpovědi; přes druh návrhu nejde, klient to poslat nemůže
     * @param  array<string, mixed>|null  $allow  volba „příště se neptat“, jak přišla
     * @return array<string, mixed>
     *
     * @throws Rejection
     */
    private static function decideAnswer(ActionContext $context, string $proposalId, array $answer, ?string $signedHash, ?string $signature, array $beside = [], bool $signatureReplaced = false, ?array $allow = null): array
    {
        $proposal = self::load($context, $proposalId);
        if ($proposal->status === ProposalStatus::Withdrawn) {
            $successor = $proposal->latestSuccessorId();
            if ($successor !== null) {
                throw self::alreadyDecided($proposal->status, $successor);
            }
        }
        $accepted = app(ProposalTypes::class)->get($proposal->type)->answer($proposal, $answer);
        if ($accepted->incomplete !== null && ! Answer::byAgreement($beside) && in_array($proposal->status, ProposalStatus::open(), true)) {
            throw $accepted->incomplete;
        }

        if ($proposal->requires_signature && $accepted->binding && $signature === null && ! $signatureReplaced) {
            throw new Rejection('signature_required', Actions::CONFIRM_IN_PHONE);
        }
        if ($signedHash !== null && ! hash_equals($proposal->payload_hash, $signedHash)) {
            throw new Rejection('payload_changed', 'Potvrzení nesedí s tím, co je teď v návrhu. Zkontroluj návrh a potvrď ho znovu.');
        }

        if ($signature !== null && $context->signedBy === null) {
            throw new LogicException("Podepsaný souhlas s návrhem {$proposal->id} nemá zařízení, které podpis ověřilo.");
        }

        // Rozhodnutou kartu odmítne až podmíněný zápis (`already_decided`), ne chybějící povolení.
        $allowance = $allow !== null && in_array($proposal->status, ProposalStatus::open(), true) ? app(CardAllowances::class)->chosen($context, $proposal, $accepted->value, $allow) : null;
        if ($allowance !== null) {
            $beside[Answer::ALLOW] = $allowance['allowed'];
        }

        $now = self::clock();
        self::decide($proposal, ProposalStatus::open(), ProposalStatus::Answered, $now, [
            'answer' => json_encode((object) [...$accepted->value, ...$beside], JSON_THROW_ON_ERROR),
            'answered_by' => $context->actor->id,
            'answered_at' => $now,
            'signature' => $signature,
            // Zařízení se po odhlášení maže i s klíčem; souhlas si proto nese jeho ID a otisk klíče sám (#516).
            'answered_by_device_id' => $context->signedBy?->deviceId,
            'answered_by_key_fingerprint' => $context->signedBy?->keyFingerprint,
        ]);
        $context->record(ProposalAnswered::class, $proposal->id, ['answered_by' => $context->actor->id]);
        ($allowance['rule'] ?? null)?->handle($context);

        return ['proposal_id' => $proposal->id, 'status' => ProposalStatus::Answered->value];
    }

    /**
     * Stáhne návrh, který stojí ve stavu `$from` (nebo v některém z nich); stažení smí jen `$by`.
     *
     * @param  ProposalStatus|list<ProposalStatus>  $from
     * @return array<string, mixed>
     *
     * @throws Rejection
     */
    public static function withdraw(ActionContext $context, string $proposalId, ProposalStatus|array $from, ActorKind $by): array
    {
        self::actor($context, $by, 'withdraw_not_allowed', 'Tento návrh teď takhle stáhnout nejde.');
        $proposal = self::load($context, $proposalId);
        self::withdrawn($context, $proposal, is_array($from) ? $from : [$from]);

        return ['proposal_id' => $proposal->id, 'status' => ProposalStatus::Withdrawn->value];
    }

    /**
     * Stáhne otevřený návrh člověka, kterého výmaz právě maže (#296): bez kontroly aktéra a viditelnosti, protože výmaz
     * běží za řemeslníka i za systém a stahuje i karty v rozhovoru kolegy. Stejný podmíněný zápis a událost jako
     * {@see self::withdraw()}; důvod stažení nenese.
     *
     * @throws Rejection návrh mezitím někdo rozhodl
     */
    public static function withdrawErased(ActionContext $context, Proposal $proposal): void
    {
        self::withdrawn($context, $proposal, ProposalStatus::open());
    }

    /**
     * @param  list<ProposalStatus>  $from
     *
     * @throws Rejection
     */
    private static function withdrawn(ActionContext $context, Proposal $proposal, array $from): void
    {
        $now = self::clock();
        self::decide($proposal, $from, ProposalStatus::Withdrawn, $now, ['withdrawn_at' => $now]);
        $context->record(ProposalWithdrawn::class, $proposal->id);
    }

    /** @throws Rejection */
    private static function actor(ActionContext $context, ActorKind $kind, string $code, string $message): void
    {
        if ($context->actor->kind !== $kind || ($kind === ActorKind::Tradesman && $context->actor->id === null)) {
            throw new Rejection($code, $message);
        }
    }

    /**
     * Okamžik rozhodnutí na hodinách databáze, stejných jako `created_at` zpráv místnosti (#756 A5): s ním
     * se porovnává, co zákazník napsal po souhlasu ({@see RoomTimeline::inboundSince()}).
     */
    private static function clock(): CarbonImmutable
    {
        return app(RoomTimeline::class)->clock();
    }

    /**
     * Podmíněný zápis rozhodnutí: projde, jen když návrh pořád stojí v některém ze stavů `$from`.
     * Rozhodnutý návrh je `already_decided`; otevřený v jiném stavu `withdraw_not_allowed`.
     *
     * @param  list<ProposalStatus>  $from
     * @param  array<string, mixed>  $changes
     *
     * @throws Rejection
     */
    private static function decide(Proposal $proposal, array $from, ProposalStatus $status, CarbonImmutable $at, array $changes): void
    {
        $decided = Proposal::query()
            ->whereKey($proposal->id)
            ->whereIn('status', $from)
            ->update([
                ...$changes,
                'status' => $status,
                // Rozhodnutý návrh už žádný navazující krok nemá.
                'follow_up_at' => null,
                'version' => DB::raw('version + 1'),
                'updated_at' => $at,
            ]);

        if ($decided !== 1) {
            $current = Proposal::query()->findOrFail($proposal->id)->status;

            throw in_array($current, ProposalStatus::open(), true)
                ? new Rejection('withdraw_not_allowed', 'Tento návrh teď takhle stáhnout nejde.', ['status' => $current->value])
                : self::alreadyDecided($current, $current === ProposalStatus::Withdrawn ? $proposal->latestSuccessorId() : null);
        }
    }

    private static function alreadyDecided(ProposalStatus $status, ?string $successor): Rejection
    {
        return new Rejection('already_decided', 'Už vyřízeno.', [
            'status' => $status->value,
            ...($successor === null ? [] : ['successor_id' => $successor]),
        ]);
    }

    /**
     * Návrh, o kterém aktér rozhoduje. Návrh soukromého subjektu (rozhovor jiného uživatele, #219)
     * řemeslník nevidí: 404 jako cizí návrh, nic neprozradí.
     *
     * @throws ModelNotFoundException
     */
    private static function load(ActionContext $context, string $proposalId): Proposal
    {
        $proposal = AggregateLookup::find(Proposal::class, $proposalId);

        if ($context->actor->actsForUser() && ! app(ProposalSubjects::class)->visibleTo($proposal->subject_type, $proposal->subject_id, $context->actor->id)) {
            throw (new ModelNotFoundException)->setModel(Proposal::class, [$proposalId]);
        }

        return $proposal;
    }
}
