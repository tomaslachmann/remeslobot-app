<?php

namespace App\Domain\Proposals\Commands\DiscountQuote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\InternalCommand;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Discount\DiscountedTotals;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;

/**
 * Sleva do nabídky jako nová verze (#1537, story #47 UC-5; zakladatel 25. 11. 2026: „Nová verze a karta (Doporučeno)“):
 * řemeslník na kartě předání slevy ťukne na volbu se slevou ({@see HandoffContent::command()}) a Bára z odeslané verze,
 * ze které volby byly (`quote_revision_id`), zapíše novou verzi se slevou ({@see DiscountedTotals::content()}) a navrhne
 * mu kartu „Poslat nabídku?“ s podpisem (`send_quote`, #1531) v jeho rozhovoru. Zákazníkovi nic neodchází: verze je
 * koncept a odeslání je až ta karta.
 *
 * Verze vznikne, jen když platí, co řemeslník viděl: verze z volby je pořád poslední odeslaná, nad ní není koncept (ten
 * by nová verze přepsala) a nová verze vyjde přesně na částku z volby. Jinak příkaz odmítne a nabídka se nemění. Ťuknutí
 * je čin řemeslníka, proto za něj (úprava nabídky je pro uživatele volná, `EditQuote`); kartu zakládá Bára za něj.
 *
 * Výjimka z jedné akce na příkaz ({@see InternalCommand}): po zápisu verze založí ještě kartu, obojí pod klíčem z příkazu,
 * takže opakované vyřízení nic nezdvojí. Karta, kterou by odeslání odmítlo, nevznikne (zapíše se do logu); verze zůstane.
 */
final readonly class DiscountQuoteCommand implements InternalCommand, LabelsKind
{
    public const string NAME = 'discount_quote';

    public const array FIELDS = ['quote_id', 'quote_revision_id', 'discount_bp', 'payable'];

    private const string CODE = 'invalid_payload';

    /** Odeslaná verze z volby už neplatí, nebo nad ní je koncept. */
    public const string STALE = 'quote_discount_stale';

    /** Nová verze by nevyšla na částku z volby. */
    public const string MISMATCH = 'quote_discount_mismatch';

    public function __construct(private Actions $actions, private SendQuoteCommand $send, private QuoteSentMessage $message) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'sleva do nabídky';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, self::FIELDS, [], self::CODE);
        PayloadFields::id($input, 'quote_id', self::CODE);
        PayloadFields::id($input, 'quote_revision_id', self::CODE);
        if (! is_int($input['discount_bp']) || ! is_int($input['payable'])) {
            throw new Rejection(self::CODE, 'Sleva a částka po ní jsou celá čísla.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        try {
            $this->validate($command->input, $command->subject);
            /** @var array{quote_id: string, quote_revision_id: string, discount_bp: int, payable: int} $input */
            $input = $command->input;
            [$quote, $content] = CompanyContext::run($command->companyId, fn (): array => self::prepared($input));
        } catch (Rejection $rejection) {
            return Result::rejected($rejection);
        }
        $edited = $this->actions->run($actor, new EditQuote($quote->id, $quote->version, $content), $command->idempotencyKey);
        $version = $edited->data['version'] ?? null;
        if ($edited->ok() && is_int($version)) {
            $this->raiseSendCard($command, $quote->id, $version);
        }

        return $edited;
    }

    /**
     * Nabídka a obsah nové verze se slevou, když platí, co řemeslník viděl. Čte ve firmě z kontextu.
     *
     * @param  array{quote_id: string, quote_revision_id: string, discount_bp: int, payable: int}  $input
     * @return array{0: Quote, 1: QuoteContent}
     *
     * @throws Rejection
     */
    private static function prepared(array $input): array
    {
        $quote = Quote::query()->find($input['quote_id']);
        $sent = $quote === null ? null : SentQuotes::latest($quote->id);
        if ($quote === null || $sent === null || $sent->id !== strtolower($input['quote_revision_id']) || $quote->latestRevision()->id !== $sent->id) {
            throw new Rejection(self::STALE, 'Nabídka se od karty se slevou změnila, sleva se do ní nezapsala.');
        }
        $content = DiscountedTotals::content($sent, $input['discount_bp']);
        $payable = $content->totals()->payable;
        if ($payable !== $input['payable'] || $payable !== DiscountedTotals::of($sent, $input['discount_bp'])->payable) {
            throw new Rejection(self::MISMATCH, 'Nová verze by nevyšla na částku z karty se slevou, sleva se do nabídky nezapsala.');
        }

        return [$quote, $content];
    }

    /** Karta „Poslat nabídku?“ nad verzí `$version` v rozhovoru řemeslníka, který slevu zvolil; kostra jako v nástroji `send_quote`. */
    private function raiseSendCard(ApprovedCommand $command, string $quoteId, int $version): void
    {
        $subject = new SubjectRef(ConversationSubject::NAME, $command->approvedBy);
        $key = "{$command->idempotencyKey}:send_card";
        try {
            $input = CompanyContext::run($command->companyId, function () use ($quoteId, $version, $subject): array {
                $input = ['quote_id' => $quoteId, 'expected_version' => $version, ...$this->message->input(Quote::query()->findOrFail($quoteId))];
                $this->send->validate($input, $subject);

                return $input;
            });
            // Návrhy se berou až tady: jejich typy potřebují registr příkazů, ve kterém je i tenhle.
            $raised = app(Proposals::class)->raise(Actor::assistantFor($command->companyId, $command->approvedBy), new RaiseProposal(ApprovalType::NAME, $subject->type, $subject->id, ['command' => ['type' => SendQuoteCommand::NAME, 'input' => $input]], $key));
            $reason = $raised->ok() ? null : $raised->rejectionCode('rejected');
        } catch (Rejection $rejection) {
            $reason = $rejection->reasonCode;
        } catch (IdempotencyKeyConflict) {
            // Opakované vyřízení s jiným náhledem (změnil se kontakt): karta pod klíčem už je, nebo byla odmítnuta.
            $reason = null;
        }
        if ($reason !== null) {
            Log::warning('Karta k odeslání nabídky se slevou nevznikla.', ['quote_id' => $quoteId, 'key' => $key, 'reason' => $reason]);
        }
    }
}
