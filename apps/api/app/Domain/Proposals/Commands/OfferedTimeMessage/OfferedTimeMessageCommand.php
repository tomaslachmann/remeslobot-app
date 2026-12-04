<?php

namespace App\Domain\Proposals\Commands\OfferedTimeMessage;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Time\IsoTimeRange;

/**
 * Zpráva zákazníkovi s nabídnutým časem (#1599, cesta „zeptej se ho“): druhý krok řetězu karty `offer_appointment`,
 * po podržení času. Je to vlastní krok řetězu jen proto, že `customer_reply` krokem být nemůže (nese schopnosti, které
 * řetěz nepřenáší, {@see ChainCommand::SUPPORTED}); sám nic neposílá. Zprávu ověří a odešle {@see CustomerReplyCommand}
 * jako zprávu na pokyn řemeslníka (původ `tradesman`, jako `draft_customer_message`): stejná odchozí hranice,
 * kanál, okno zpráv a klíč kroku, žádná druhá cesta odeslání.
 *
 * Čas ve zprávě je tvrzení `appointment` o termínu, který krok před ním podržel. Než zpráva odejde, port
 * ({@see OfferedTimeMessages}) najde termín zakázky čekající na zákazníka s tímto začátkem a složí text z jeho
 * tvrzení; jen když vyjde přesně text z karty, zpráva odejde, jinak krok vrátí `claims_changed` jako odpověď,
 * jejíž tvrzení přestala platit. Port se bere z kontejneru až tady: sahá na scoped služby.
 */
final readonly class OfferedTimeMessageCommand implements ChainableCommand
{
    public const string NAME = 'offered_time_message';

    private const string CODE = 'invalid_payload';

    public function __construct(private CustomerReplyCommand $reply) {}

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

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['job_id', 'starts_at', 'draft', 'text'], [], self::CODE);
        PayloadFields::id($input, 'job_id', self::CODE);
        PayloadFields::text($input, 'draft', self::CODE);
        PayloadFields::text($input, 'text', self::CODE);
        if (IsoTimeRange::instant($input['starts_at']) === null) {
            throw new Rejection(self::CODE, 'Začátek nabídnutého času potřebuje ISO 8601 s posunem.');
        }
        $this->reply->validate(self::reply($input), $subject);
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return $this->reply->actor($command);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{job_id: string, starts_at: string, draft: string, text: string} $input ověřený vstup */
        $input = $command->input;
        $startsAt = IsoTimeRange::instant($input['starts_at']);
        $refusal = $startsAt === null ? CustomerReplyCommand::CLAIMS_CHANGED
            : app(OfferedTimeMessages::class)->refusal($command->companyId, $command->subject->id, $input['job_id'], $startsAt, $input['draft'], $input['text']);
        if ($refusal !== null) {
            return new Result(Outcome::Rejected, null, ['code' => CustomerReplyCommand::CLAIMS_CHANGED], $refusal);
        }

        return $this->reply->execute($actor, new ApprovedCommand(
            $command->companyId,
            $command->approvedBy,
            $command->proposalId,
            $command->payloadHash,
            $command->subject,
            self::reply($input),
            $command->answer,
            $command->idempotencyKey,
            $command->signature,
        ));
    }

    /**
     * Vstup `customer_reply` se schváleným textem: zpráva na pokyn řemeslníka, která na nic neodpovídá.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function reply(array $input): array
    {
        return CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => $input['text'] ?? null], null)->input;
    }
}
