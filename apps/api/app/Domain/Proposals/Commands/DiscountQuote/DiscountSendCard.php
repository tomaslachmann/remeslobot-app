<?php

namespace App\Domain\Proposals\Commands\DiscountQuote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Approval\PendingApprovals;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;

/**
 * Karta „Poslat nabídku?“ (`send_quote`, #1531) nad verzí se slevou ({@see DiscountQuoteCommand}) v rozhovoru řemeslníka,
 * který slevu zvolil; zakládá ji Bára za něj, kostra vstupu jako v nástroji `send_quote`. Na nabídku čeká nejvýš jedna
 * karta k odeslání: čekající kartu téže nabídky v tom rozhovoru napřed stáhne (stejné pravidlo jako nástroje,
 * {@see PendingApprovals::ofCommand()}, `QuoteCards::REPLACING`). Karta pod klíčem příkazu, která už vznikla, se
 * nezakládá znovu.
 */
final readonly class DiscountSendCard
{
    /** Proč se sleva nezapsala, když kartu k odeslání nejde založit; na konci důvod odmítnutí. */
    private const string UNSENDABLE = 'Sleva se do nabídky nezapsala, nabídku by nešlo poslat. %s';

    /** Proč se sleva nezapsala, když starší čekající odeslání téže nabídky mezitím vyřídil řemeslník (celá věta). */
    private const string SETTLED = 'Sleva se do nabídky nezapsala, odeslání nabídky se mezitím vyřídilo.';

    public function __construct(private Actions $actions, private QuoteSentMessage $message) {}

    /**
     * Karta k odeslání nabídky `$edited[0]` ve verzi agregátu `$edited[1]` ze schváleného příkazu `$command`.
     *
     * @param  array{0: string, 1: int}  $edited
     *
     * @throws Rejection když kartu založit nejde (verzi by odeslání odmítlo, starší karta už nejde stáhnout)
     */
    public function raise(ApprovedCommand $command, array $edited): void
    {
        [$quoteId, $version] = $edited;
        $bara = Actor::assistantFor($command->companyId, $command->approvedBy);
        $key = "{$command->idempotencyKey}:send_card";
        if ($this->actions->completed($bara, RaiseProposal::class, $key) !== null) {
            return;
        }
        $subject = new SubjectRef(ConversationSubject::NAME, $command->approvedBy);
        [$input, $waiting] = CompanyContext::run($command->companyId, fn (): array => [
            ['quote_id' => $quoteId, 'expected_version' => $version, ...$this->message->input(Quote::query()->findOrFail($quoteId))],
            PendingApprovals::ofCommand($subject, SendQuoteCommand::NAME, ['quote_id' => [$quoteId]]),
        ]);
        // Návrhy se berou až tady: jejich typy potřebují registr příkazů, ve kterém je i příkaz slevy. Kartu, kterou by
        // odeslání odmítlo, založení odmítne stejným ověřením příkazu `send_quote` (platnost, stav nabídky, kanál).
        $proposals = app(Proposals::class);
        foreach ($waiting as $old) {
            $withdrawn = $proposals->withdraw($bara, $old->id, "{$key}:replaces:{$old->id}");
            if (! $withdrawn->ok()) {
                throw new Rejection($withdrawn->rejectionCode('rejected'), self::SETTLED);
            }
        }
        self::assertOk($proposals->raise($bara, new RaiseProposal(ApprovalType::NAME, $subject->type, $subject->id, ['command' => ['type' => SendQuoteCommand::NAME, 'input' => $input]], $key, followsId: $command->proposalId)));
    }

    /** @throws Rejection když kartu k odeslání nejde založit; za větou důvod odmítnutí */
    private static function assertOk(Result $result): void
    {
        if (! $result->ok()) {
            throw new Rejection($result->rejectionCode('rejected'), sprintf(self::UNSENDABLE, (string) $result->reason));
        }
    }
}
