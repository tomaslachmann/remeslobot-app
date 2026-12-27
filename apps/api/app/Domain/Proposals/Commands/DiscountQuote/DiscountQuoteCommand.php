<?php

namespace App\Domain\Proposals\Commands\DiscountQuote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\InternalCommand;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\QuoteDiscounts\DiscountSendCard;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\DiscountLines;
use App\Domain\Quotes\Discount\Discounts;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteNotSaved;
use App\Domain\Quotes\SentQuotes;
use App\Support\Database\Transaction;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Sleva do nabídky jako nová verze (#1537, story #47 UC-5; zakladatel 25. 11. 2026: „Nová verze a karta (Doporučeno)“):
 * řemeslník na kartě předání slevy ťukne na volbu se slevou ({@see HandoffContent::command()}) a Bára z odeslané verze,
 * ze které volby byly (`quote_revision_id`), zapíše novou verzi s řádkem slevy z celé nabídky ({@see DiscountLines};
 * zakladatel 27. 12. 2026, #2444) a navrhne mu kartu „Poslat nabídku?“ s podpisem
 * ({@see DiscountSendCard}) v jeho rozhovoru. Zákazníkovi nic neodchází: verze je koncept a odeslání je až ta karta.
 * Slevu se zákazník dozví nabídkou z té karty a žádnou druhou zprávou: navazující tah po ťuknutí nevznikne
 * (`RelayedAnswers::sentByCard()`, #1819). Že ji nese nabídka, a ne zvláštní zpráva, zvolil agent v PR #2361 a čeká to na
 * schválení zakladatele; jeho rozhodnutí 24. 12. 2026 bylo jen opravit dvojí odesílání u kořene.
 *
 * Verze vznikne, jen když platí, co řemeslník viděl: verze z volby je pořád poslední odeslaná, nad ní není koncept (ten
 * by nová verze přepsala) a nová verze vyjde přesně na částku z volby. Zápis verze a karta k odeslání jsou jeden celek:
 * když kartu založit nejde (třeba uplynula platnost), zápis se vrátí, příkaz odmítne s důvodem a zákazník
 * slib slevy nedostane (neprovedená karta se nepředává, `CustomerFollowUp::relaysNow()`). Ťuknutí je čin
 * řemeslníka, proto za něj (úprava nabídky je pro uživatele volná, `EditQuote`); kartu zakládá Bára za něj.
 *
 * Výjimka z jedné akce na příkaz ({@see InternalCommand}): po zápisu verze založí ještě kartu, obojí pod klíčem z příkazu.
 * Přehrání po zápisu verze kontroly přeskočí (verze z volby už poslední není) a kartu jen doplní.
 */
final readonly class DiscountQuoteCommand implements InternalCommand, LabelsKind
{
    public const string NAME = 'discount_quote';

    public const array FIELDS = ['quote_id', 'quote_revision_id', 'payable'];

    private const string CODE = 'invalid_payload';

    /** Zákazník mezitím dostal jinou verzi (nebo nabídka zmizela). */
    public const string STALE = 'quote_discount_stale';

    /** Nad odeslanou verzí je rozpracovaná úprava. */
    public const string DRAFT = 'quote_discount_draft';

    /** Nová verze by nevyšla na částku z volby. */
    public const string MISMATCH = 'quote_discount_mismatch';

    public function __construct(private Actions $actions, private DiscountSendCard $card) {}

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
        PayloadFields::only($input, self::FIELDS, Discounts::fields(), self::CODE);
        PayloadFields::id($input, 'quote_id', self::CODE);
        PayloadFields::id($input, 'quote_revision_id', self::CODE);
        if (Discounts::of($input) === null || ! is_int($input['payable'])) {
            throw QuoteNotSaved::because(self::CODE, 'Sleva a částka po ní jsou celá čísla a sleva je právě jedna.');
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
            // Odmítnutí karty vrátí transakci i se zápisem verze a se stažením starší karty.
            return Transaction::run(function () use ($actor, $command): Result {
                $edited = $this->actions->completed($actor, EditQuote::class, $command->idempotencyKey) ?? $this->edit($actor, $command);
                if ($edited->ok()) {
                    $bara = Actor::assistantFor($command->companyId, $command->approvedBy);
                    $this->card->raise($bara, "{$command->idempotencyKey}:send_card", self::edited($edited), $command->proposalId);
                }

                return $edited;
            });
        } catch (Rejection $rejection) {
            return Result::rejected($rejection);
        }
    }

    /**
     * Zápis verze se slevou za řemeslníka, když platí, co viděl ({@see self::prepared()}).
     *
     * @throws Rejection
     */
    private function edit(Actor $actor, ApprovedCommand $command): Result
    {
        $this->validate($command->input, $command->subject);
        /** @var array{quote_id: string, quote_revision_id: string, discount_bp?: int, discount_amount?: int, payable: int} $input */
        $input = $command->input;
        [$quote, $content] = CompanyContext::run($command->companyId, fn (): array => self::prepared($input));

        return $this->actions->run($actor, new EditQuote($quote->id, $quote->version, $content), $command->idempotencyKey);
    }

    /**
     * Nabídka a verze agregátu z výsledku zápisu.
     *
     * @return array{0: string, 1: int}
     */
    private static function edited(Result $edited): array
    {
        $quote = $edited->data['quote_id'] ?? null;
        $version = $edited->data['version'] ?? null;

        return is_string($quote) && is_int($version) ? [$quote, $version] : throw new LogicException('Výsledek úpravy nabídky nenese nabídku a verzi.');
    }

    /**
     * Nabídka a obsah nové verze se slevou, když platí, co řemeslník viděl. Čte ve firmě z kontextu.
     *
     * @param  array{quote_id: string, quote_revision_id: string, discount_bp?: int, discount_amount?: int, payable: int}  $input
     * @return array{0: Quote, 1: QuoteContent}
     *
     * @throws Rejection
     */
    private static function prepared(array $input): array
    {
        $quote = Quote::query()->find($input['quote_id']);
        $sent = $quote === null ? null : SentQuotes::latest($quote->id);
        if ($quote === null || $sent === null || $sent->id !== strtolower($input['quote_revision_id'])) {
            throw new Rejection(self::STALE, 'Zákazník mezitím dostal jinou verzi nabídky, sleva se do ní nezapsala.');
        }
        if ($quote->latestRevision()->id !== $sent->id) {
            throw new Rejection(self::DRAFT, 'Nabídka má rozpracovanou úpravu, sleva se do ní nezapsala.');
        }
        $discount = Discounts::of($input) ?? throw new LogicException('Slevu ověřil validate().');
        // Volba je sleva z ceny, kterou zákazník má: stojí za slevami, které verze už nese.
        $content = $sent->content()->withDiscount(new AppliedDiscount($discount, new WholeQuote));
        if ($content->totals()->payable !== $input['payable']) {
            throw new Rejection(self::MISMATCH, 'Nabídka se slevou by nevyšla na zvolenou částku, sleva se do ní nezapsala.');
        }

        return [$quote, $content];
    }
}
