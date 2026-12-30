<?php

namespace App\Domain\Proposals\Commands\OfferedTimeMessage;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\TradesmanMessage\TradesmanMessageStep;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Zpráva zákazníkovi s nabídnutým časem (#1599, cesta „zeptej se ho“): druhý krok řetězu karty `offer_appointment`,
 * po podržení času. Odešle ji společný základ kroku zprávy řemeslníka ({@see TradesmanMessageStep}) přes
 * {@see CustomerReplyCommand}.
 *
 * Čas ve zprávě je tvrzení `appointment` o termínu, který krok před ním podržel. Než zpráva odejde, port
 * ({@see OfferedTimeMessages}) najde termín zakázky čekající na zákazníka s tímto začátkem a složí text z jeho
 * tvrzení; jen když vyjde přesně text z karty, zpráva odejde, jinak krok vrátí `claims_changed` jako odpověď,
 * jejíž tvrzení přestala platit. Port se bere z kontejneru až tady: sahá na scoped služby.
 *
 * Za schválený text připojí kód větu, dokdy termín potvrdit (#231; zakladatel 23. 12. 2026: „Větu se lhůtou doplní systém
 * při odeslání (Doporučeno)“): lhůta vzniká až podržením, na kartě proto ještě není a karta ji jen ohlásí. Zpráva, která
 * v noci čeká na ráno, nese větu, jen když lhůta ráno ještě poběží.
 */
final readonly class OfferedTimeMessageCommand extends TradesmanMessageStep
{
    public const string NAME = 'offered_time_message';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Vstup kroku: jediné místo, kde se skládá.
     *
     * @return array<string, string>
     */
    public static function input(string $jobId, string $startsAt, string $draft, string $text): array
    {
        return ['job_id' => $jobId, 'starts_at' => $startsAt, 'draft' => $draft, 'text' => $text];
    }

    protected function fields(): array
    {
        return ['job_id', 'starts_at', 'draft'];
    }

    /** @throws Rejection */
    protected function validateFields(array $input, SubjectRef $subject): void
    {
        PayloadFields::id($input, 'job_id', self::CODE);
        PayloadFields::text($input, 'draft', self::CODE);
        if (IsoTimeRange::instant($input['starts_at']) === null) {
            throw new Rejection(self::CODE, 'Začátek nabídnutého času potřebuje ISO 8601 s posunem.');
        }
    }

    protected function jobId(array $input): string
    {
        /** @var array{job_id: string} $input ověřený vstup */
        return $input['job_id'];
    }

    /** Začátek nabídnutého času. */
    public function mustKnowBy(array $input): array
    {
        $startsAt = IsoTimeRange::instant($input['starts_at'] ?? null);

        return $startsAt === null ? [] : [$startsAt];
    }

    protected function outgoingText(ApprovedCommand $command): string
    {
        /** @var array{job_id: string, starts_at: string, draft: string, text: string} $input ověřený vstup */
        $input = $command->input;
        $startsAt = IsoTimeRange::instant($input['starts_at']);
        $deadline = $startsAt === null ? null
            : app(OfferedTimeMessages::class)->deadlineSentence($command->companyId, $input['job_id'], $startsAt, CustomerReplyCommand::followUpAt($command->companyId, $command->answer) ?? CarbonImmutable::now());

        return $deadline === null ? $input['text'] : "{$input['text']}\n{$deadline}";
    }

    protected function refusal(ApprovedCommand $command): ?string
    {
        /** @var array{job_id: string, starts_at: string, draft: string, text: string} $input ověřený vstup */
        $input = $command->input;
        $startsAt = IsoTimeRange::instant($input['starts_at']);

        return $startsAt === null ? CustomerReplyCommand::CLAIMS_CHANGED
            : app(OfferedTimeMessages::class)->refusal($command->companyId, $command->subject->id, $input['job_id'], $startsAt, $input['draft'], $input['text']);
    }
}
