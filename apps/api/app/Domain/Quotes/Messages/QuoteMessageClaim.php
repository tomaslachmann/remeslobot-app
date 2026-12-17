<?php

namespace App\Domain\Quotes\Messages;

use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Totals\TaxNote;
use App\Domain\Documents\Totals\VatNote;
use App\Domain\Quotes\Messages\Sent\JobTitle\ApprovedJobTitle;
use App\Domain\Quotes\Messages\Sent\JobTitle\JobTitleText;
use App\Domain\Quotes\Messages\Sent\JobTitle\ProposedJobTitle;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Domain\Rooms\RoomMessage;
use App\Support\Json\JsonObjects;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Tvrzení šablony zprávy s odkazem na nabídku (#1530, CONTEXT: Tvrzení): poslední den platnosti odeslané verze, kterou
 * zákazník v portálu uvidí, okamžik, kdy platnost skončí (půlnoc po posledním dni v pásmu firmy), a částka k úhradě
 * s větou o dani ({@see VatNote}, #1994). Skládá ho kód ze snímku verze, nikdy z textu modelu. Název zakázky nese jen
 * jako text schválený řemeslníkem ({@see ApprovedJobTitle}, #2004), nebo jako název v náhledu karty, která nic
 * neodesílá ({@see ProposedJobTitle}); jsou to jediné texty v tvrzení šablony.
 */
final readonly class QuoteMessageClaim implements TemplateClaim
{
    /** Druh tvrzení se schváleným názvem zakázky v řádku zprávy (`room_messages.claims`, {@see self::recorded()}). */
    public const string APPROVED_JOB_TITLE = 'approved_job_title';

    /**
     * @param  CarbonImmutable|null  $validUntil  poslední den platnosti (půlnoc UTC); `null` = verze platnost nemá
     * @param  CarbonImmutable|null  $expiresAt  konec posledního dne platnosti v pásmu firmy; `null` = platí stále
     * @param  int|null  $payable  částka k úhradě v haléřích (CZK); `null` = verze pravdivou větu o částce nemá, zpráva ji pak neříká
     * @param  VatNote|null  $tax  věta o dani k částce; `null` právě když chybí částka
     * @param  ApprovedJobTitle|ProposedJobTitle|null  $jobTitle  název zakázky schválený řemeslníkem, nebo v náhledu karty; `null` = zpráva název neříká
     */
    private function __construct(public ?CarbonImmutable $validUntil, public ?CarbonImmutable $expiresAt, public ?int $payable, public ?VatNote $tax, public ApprovedJobTitle|ProposedJobTitle|null $jobTitle) {}

    /**
     * Poslední den platnosti `$until` verze nabídky v pásmu firmy `$timezone` s částkou `$payable` a větou o dani `$tax`
     * (obojí, nebo ani jedno) a názvem zakázky `$jobTitle` schváleným řemeslníkem nebo z náhledu karty.
     */
    public static function of(?LocalDate $until, Timezone $timezone, ?int $payable = null, ?VatNote $tax = null, ApprovedJobTitle|ProposedJobTitle|null $jobTitle = null): self
    {
        $amount = $payable !== null && $tax !== null;

        return new self(
            $until === null ? null : CarbonImmutable::parse((string) $until, 'UTC'),
            $until === null ? null : $timezone->days($until, $until)->end,
            $amount ? $payable : null,
            $amount ? $tax : null,
            $jobTitle,
        );
    }

    /**
     * Tvrzení z verze `$revision`: platnost, částka v korunách a věta o dani ze snímku verze (částka jen s pravdivou větou
     * o dani) a název zakázky `$jobTitle` schválený řemeslníkem nebo z náhledu karty.
     */
    public static function ofRevision(QuoteRevision $revision, Timezone $timezone, ApprovedJobTitle|ProposedJobTitle|null $jobTitle = null): self
    {
        $payable = $revision->totals['payable'] ?? null;

        return self::of($revision->validUntil(), $timezone, is_int($payable) ? $payable : null, TaxNote::kind($revision->totals), $jobTitle);
    }

    /**
     * Tvrzení připomenutí verze `$revision` (#56): jako {@see self::ofRevision()}, s názvem zakázky, který schválený
     * odešel ve zprávě o nabídce `$sent` (z té se bere i odkaz, {@see ApprovedJobTitle::recorded()}); bez zprávy
     * nebo bez schváleného názvu ho připomenutí neříká.
     */
    public static function followingUp(QuoteRevision $revision, Timezone $timezone, ?RoomMessage $sent): self
    {
        return self::ofRevision($revision, $timezone, $sent === null ? null : ApprovedJobTitle::recorded($sent));
    }

    /**
     * Nabídka, jak ji říká zpráva zákazníkovi: `„nabídku k zakázce „Koupelna“ na 7 000 Kč s DPH“`;
     * název zakázky jen z tvrzení, v uvozovkách, ať se nemusí skloňovat, částka jen s pravdivou větou o dani. Jedno
     * znění pro zprávu o nabídce i připomenutí.
     */
    public function spokenQuote(): string
    {
        $job = $this->jobTitle === null ? '' : " k zakázce „{$this->jobTitle->text}“";
        // Totéž pravidlo jako `SpokenAmount::payable()` (#2059); tvrzení nese částku a větu o dani už rozložené.
        $amount = $this->payable === null || $this->tax === null ? '' : ' na '.SpokenAmount::of($this->payable).$this->tax->value;

        return 'nabídku'.$job.$amount;
    }

    /** Poslední den platnosti, jak ho říká zpráva (`„5. prosince“`); `null`, když verze platnost nemá. */
    public function spokenUntil(): ?string
    {
        return $this->validUntil === null ? null : SpokenTime::date(LocalDate::fromString($this->validUntil->format('Y-m-d')));
    }

    /**
     * Tvrzení v řádku zprávy (`MessageTemplate::recorded()`): jen název zakázky schválený řemeslníkem
     * ({@see ApprovedJobTitle}), ať ho z uložené zprávy přečte i předmět e-mailu (#2007, rozhodnutí orchestrátora
     * podle #2004: v předmětu jen schválený název); název z náhledu karty ani žádný jiný text se neukládá.
     *
     * @return list<array<string, mixed>>
     */
    public function recorded(): array
    {
        return $this->jobTitle instanceof ApprovedJobTitle ? [['kind' => self::APPROVED_JOB_TITLE, 'text' => $this->jobTitle->text]] : [];
    }

    /**
     * Název zakázky schválený řemeslníkem, který nese uložená zpráva `$message` ({@see self::recorded()}), zkrácený
     * jako v těle zprávy ({@see JobTitleText}); `null`, když zpráva schválený název nenese. Jediné pravidlo pro tělo
     * i předmět: neschválený název (třeba poptávka založená z textu zákazníka, #738) se nepoužije.
     */
    public static function approvedJobTitle(RoomMessage $message): ?string
    {
        $claim = array_find(JsonObjects::listed($message->claims), fn (array $claim): bool => ($claim['kind'] ?? null) === self::APPROVED_JOB_TITLE);
        $text = $claim['text'] ?? null;

        return is_string($text) ? JobTitleText::shortened($text) : null;
    }
}
