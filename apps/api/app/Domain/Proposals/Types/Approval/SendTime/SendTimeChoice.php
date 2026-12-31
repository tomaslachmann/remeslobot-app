<?php

namespace App\Domain\Proposals\Types\Approval\SendTime;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\InformsCustomer;
use App\Domain\Proposals\Commands\SendsApprovedMessage;
use App\Domain\Proposals\Commands\StepwiseCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Approval\ApprovalWords;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\SendTimeOffer;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Domain\Rooms\Outbound\SendTime;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Memo\ScopedMemo;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Volba „hned“ / „odklad“ u schválení ({@see ApprovalType}), po kterém odejde zpráva zákazníkovi (#2550). Schválení se podle
 * příkazu nevětví: jaká zpráva odejde a do kdy má smysl, řekne příkaz ({@see InformsCustomer}), kdy odejde, řekne
 * {@see SendTime}. Úkon karty na volbu nečeká, čeká jen zpráva. Příkaz uloženého návrhu dostane od schválení (`null`,
 * když obsah dnešní tvar nepřečte). Čte ve firmě z kontextu.
 */
final class SendTimeChoice
{
    /** Souhlas neřekl, kdy zprávu poslat, a na výběr je. Zakladatel 30. 12. 2026. */
    public const string MISSING = 'Kdy mám zprávu poslat? Zatím nic neodešlo.';

    /** Čas z tlačítka mezitím přestal platit. Zakladatel 30. 12. 2026. */
    public const string CHANGED = 'Čas odeslání se mezitím změnil. Nic neodešlo. Vyber prosím znovu.';

    /**
     * Kdy by zpráva po souhlasu odešla; `null` u karty, po které zákazníkovi žádná nejde, nebo jejíž záznam (koncept, termín)
     * mezitím zmizel: čte se při každém výpisu, který kvůli jedné kartě nesmí spadnout, a schválení ji odmítne samo.
     *
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     */
    public static function of(Proposal $proposal, ?array $stored): ?SendTimeOffer
    {
        [$command, $call] = $stored ?? [null, null];

        return $command instanceof InformsCustomer && $call !== null
            ? ScopedMemo::remember(self::class.":{$proposal->id}", fn (): ?SendTimeOffer => self::offer($command, $call->input, $proposal))
            : null;
    }

    /**
     * Souhlasy karty v pořadí tlačítek: v noci je první odklad, jinak hned.
     *
     * @param  array<string, mixed>  $approve  souhlas bez času
     * @return list<array<string, mixed>>
     */
    public static function approvals(array $approve, ?SendTimeOffer $offer): array
    {
        if ($offer === null) {
            return [$approve];
        }
        $now = [...$approve, SendTimeOffer::ANSWER => SendTimeOffer::NOW];
        $at = $offer->later();
        if ($at === null) {
            return [$now];
        }
        $later = [...$approve, SendTimeOffer::ANSWER => $at->toIso8601ZuluString()];

        return $offer->night ? [$later, $now] : [$now, $later];
    }

    /**
     * Pole {@see SendTimeOffer::ANSWER} z odpovědi tak, jak přišlo, ať podpis zařízení sedí na uloženou odpověď; bez pole
     * nic. Odklad projde, jen když zpráva opravdu odejde v čase z tlačítka. Rozhodnutou kartu odmítne až zápis rozhodnutí.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, string>
     *
     * @throws Rejection `invalid_answer`, `send_time_changed`
     */
    public static function answer(array $answer, bool $approved, Proposal $proposal, ?SendTimeOffer $offer): array
    {
        if (! array_key_exists(SendTimeOffer::ANSWER, $answer)) {
            return [];
        }
        $at = PayloadFields::text($answer, SendTimeOffer::ANSWER, 'invalid_answer');
        $promised = $at === SendTimeOffer::NOW ? null : IsoTimeRange::instant($at);
        if (! $approved || $offer === null || ($promised === null && $at !== SendTimeOffer::NOW)) {
            throw new Rejection('invalid_answer', 'Takovou odpověď návrh nenabízí.');
        }
        if ($promised !== null && ! $offer->keeps($promised) && in_array($proposal->status, ProposalStatus::open(), true)) {
            throw new Rejection('send_time_changed', self::CHANGED);
        }

        return [SendTimeOffer::ANSWER => $at];
    }

    /**
     * Proč souhlas `$answer` nesmí dát člen: karta má na výběr a on neřekl, kdy zprávu poslat. Jinak `null`.
     *
     * @param  array<string, mixed>  $answer  přijatá odpověď
     */
    public static function missing(array $answer, bool $approved, ?SendTimeOffer $offer): ?Rejection
    {
        return $approved && $offer?->later() !== null && ! array_key_exists(SendTimeOffer::ANSWER, $answer) ? new Rejection('send_time_missing', self::MISSING) : null;
    }

    /**
     * Do kdy zpráva zákazníkovi ze souhlasu ještě čeká, ať ji odložil řemeslník, nebo ji drží doba zpráv: věta
     * {@see ApprovalWords::WAITING} platí u každé karty, jejíž zpráva čeká. Zprávu najde příkaz ({@see SendsApprovedMessage}),
     * u řetězu ({@see StepwiseCommand}) je to zpráva návrhu z kroku „zpráva řemeslníka“. Jiný příkaz o ní řekne sám ve větě
     * o výsledku. `null`, když karta není schválená nebo zpráva nečeká.
     *
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     */
    public static function waitingUntil(Proposal $proposal, ?array $stored): ?CarbonImmutable
    {
        if ($proposal->outcome !== SettlementOutcome::Approved || $stored === null) {
            return null;
        }
        if ($stored[0] instanceof SendsApprovedMessage) {
            return $stored[0]->waitingUntil($stored[1]->input, $proposal);
        }

        return $stored[0] instanceof StepwiseCommand ? app(ApprovedMessages::class)->heldUntil($proposal->id) : null;
    }

    /** @param  array<string, mixed>  $input */
    private static function offer(InformsCustomer $command, array $input, Proposal $proposal): ?SendTimeOffer
    {
        try {
            $windows = array_unique($command->messageWindows($input));
            $limits = $windows === [] ? [] : self::limits($command, $input, $proposal);
        } catch (ModelNotFoundException) {
            return null;
        }
        if ($windows === []) {
            return null;
        }
        // Doba zpráv sahá na svátky, scoped službu, a schválení žije celý běh workeru.
        $sendTime = app(SendTime::class);
        $company = ScopedMemo::remember(self::class.':company', fn (): Company => Company::current());
        $now = ScopedMemo::remember(self::class.':now', fn (): CarbonImmutable => app(RoomTimeline::class)->clock());
        $opens = array_map(fn (string $window): ?CarbonImmutable => ScopedMemo::remember(self::class.":opens:{$window}", fn (): ?CarbonImmutable => $sendTime->windowOpensAt($company, $window, $now)), $windows);
        $opensAt = in_array(null, $opens, true) ? null : max($opens);
        $night = $sendTime->night($company, $now);
        $waits = $opensAt !== null && $opensAt > $now;
        $tooLate = $waits && array_any($limits, fn (CarbonImmutable $until): bool => SendTime::tooLate($opensAt, $until));

        return new SendTimeOffer($now, $opensAt, $tooLate, $night, $waits ? SpokenTime::soon($opensAt, $now, $company->timezone, $night) : null);
    }

    /**
     * Okamžiky, do kterých zpráva musí odejít.
     *
     * @param  array<string, mixed>  $input
     * @return list<CarbonImmutable>
     */
    private static function limits(InformsCustomer $command, array $input, Proposal $proposal): array
    {
        $until = $command instanceof SendsApprovedMessage ? $command->validUntil($input, $proposal) : null;
        try {
            return [...$command->mustKnowBy($input), ...($until === null ? [] : [$until])];
        } catch (Rejection) {
            return []; // Bez lhůty (firma nemá pracovní dobu) odmítne kartu úkon sám.
        }
    }
}
