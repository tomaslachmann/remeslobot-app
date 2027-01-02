<?php

namespace App\Domain\Proposals\Commands\QuoteDiscounts;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\DiscountQuote\DiscountQuoteCommand;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Approval\PendingApprovals;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Karta „Poslat nabídku?“ (`send_quote`, #1531) nad verzí se slevou v rozhovoru řemeslníka, který slevu dal: ťuknutím
 * ({@see DiscountQuoteCommand}), nebo větou (nástroj `discount_quote`). Zakládá ji Bára za něj, kostra vstupu jako
 * v nástroji `send_quote`. Na nabídku čeká nejvýš jedna karta k odeslání: čekající kartu téže nabídky v tom rozhovoru
 * napřed stáhne (stejné pravidlo jako nástroje, {@see PendingApprovals::ofCommand()}, `QuoteCards::REPLACING`). Karta pod
 * klíčem `$key`, která už vznikla, se nezakládá znovu.
 */
final readonly class DiscountSendCard
{
    /** Proč se sleva nezapsala, když kartu k odeslání nejde založit; na konci důvod odmítnutí. */
    private const string UNSENDABLE = 'Sleva se do nabídky nezapsala, nabídku by nešlo poslat. %s';

    /** Proč se sleva nezapsala, když starší čekající odeslání téže nabídky mezitím vyřídil řemeslník (celá věta). */
    private const string SETTLED = 'Sleva se do nabídky nezapsala, odeslání nabídky se mezitím vyřídilo.';

    public function __construct(private Actions $actions, private QuoteSentMessage $message) {}

    /**
     * Karta k odeslání nabídky `$edited[0]` ve verzi agregátu `$edited[1]` v rozhovoru řemeslníka, za kterého `$bara` jedná.
     * `$answers` je otázka, na kterou sleva odpověděla: podle ní je odesílatelem odpovědi zákazníkovi tahle karta
     * (`RelayedAnswers::sentByCard()`). Bez ní ji nová karta převezme od té, kterou nahradila: řemeslník jen změnil slevu a
     * zákazník na odpověď čeká dál. `$turnId`, `$toolCallId` a `$agentVersion` má jen karta z tahu.
     *
     * @param  array{0: string, 1: int}  $edited
     *
     * @throws Rejection když kartu založit nejde (verzi by odeslání odmítlo, starší karta už nejde stáhnout)
     */
    public function raise(Actor $bara, string $key, array $edited, ?string $answers, ?string $turnId = null, ?string $toolCallId = null, ?string $agentVersion = null): Result
    {
        $raised = $this->actions->completed($bara, RaiseProposal::class, $key);
        if ($raised !== null) {
            return $raised;
        }
        [$quoteId, $version] = $edited;
        $subject = new SubjectRef(ConversationSubject::NAME, $bara->id ?? throw new LogicException('Kartu k odeslání zakládá Bára za řemeslníka.'));
        [$input, $waiting] = CompanyContext::run($bara->companyId ?? throw new LogicException('Kartu k odeslání zakládá Bára ve firmě.'), fn (): array => [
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
            $answers ??= $old->follows_id;
        }
        $raised = $proposals->raise($bara, new RaiseProposal(ApprovalType::NAME, $subject->type, $subject->id, ['command' => ['type' => SendQuoteCommand::NAME, 'input' => $input]], $key, turnId: $turnId, toolCallId: $toolCallId, agentVersion: $agentVersion, followsId: $answers, about: About::card()));
        // Za větou důvod odmítnutí.
        if (! $raised->ok()) {
            throw new Rejection($raised->rejectionCode('rejected'), sprintf(self::UNSENDABLE, (string) $raised->reason));
        }

        return $raised;
    }
}
