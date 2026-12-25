<?php

namespace App\Domain\Assistant\Tools\DiscountQuote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\DraftQuote\DraftQuoteTool;
use App\Domain\Assistant\Tools\DraftQuote\QuoteJob;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\QuoteDiscounts\DiscountSendCard;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Discount\DiscountedTotals;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Database\Transaction;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Sleva z celé nabídky řečená větou `discount_quote` (story #47, #1819; zakladatel 25. 12. 2026: „Připravit novou verzi
 * a nabídnout k odeslání (Doporučeno)“): „dej mu deset procent“ udělá totéž co ťuknutí na volbu slevy. Model pošle nabídku,
 * procento a slova řemeslníka; ceny položek sníží kód ({@see DiscountedTotals::content()}), zapíše novou verzi
 * ({@see EditQuote}) a založí kartu „Poslat nabídku?“ ({@see DiscountSendCard}). Čekající otázku zákazníka na slevu tím
 * vyřídí ({@see AskedDiscount}). Vše je jeden celek: když jedna část neprojde, nezapíše se nic a Bára dostane důvod.
 *
 * Sleva se počítá z verze, kterou zákazník má. Když nad ní je novější neodeslaná (rozepsaná úprava, dřívější sleva), kód
 * neví, ze které ji řemeslník myslel, a řekne modelu obě částky; ten pošle `from`. Nová verze neodeslanou nahradí.
 *
 * Zákazníkovi nic neodchází. Slevu v korunách ani na jednu položku nástroj neumí. Jen režim řemeslníka.
 */
final readonly class DiscountQuoteTool implements TurnTool
{
    public const string NAME = 'discount_quote';

    public const string FROM_SENT = 'sent';

    public const string FROM_UNSENT = 'unsent';

    /** TODO(#746): texty pro model v tomhle nástroji jsou bez evalu. */
    private const string DESCRIPTION = 'Zavolej, když ti řemeslník řekne, kolik procent slevy dát z celé nabídky („dej mu deset procent“), ať už sám od sebe, nebo jako odpověď zákazníkovi, který se na slevu ptal. '
        .'Připraví novou verzi nabídky se slevou a zeptá se ho, jestli ji poslat; send_quote pak nevolej. Zákazníkovi hned nic neodejde. '
        .'Když se zákazník na slevu ptal a čeká to mezi open_proposals, vyřídí se tím i to: close_handoff, answer_card ani write_customer kvůli slevě nevolej, zákazník se ji dozví z nabídky. '
        .'Když má zákazník víc nabídek a z rozhovoru není jasné, ze které sleva má být, zeptej se. Když řekl slevu v korunách, zeptej se, kolik to má být procent. '
        .'Když chce slevu jen na některou položku, zeptej se na její novou cenu a uprav nabídku přes draft_quote. Procenta ani částky sama nepočítej.';

    private const string QUOTE_DESCRIPTION = 'ID nabídky (nebo adresa quotes/…) z open_proposals, z rozhovoru nebo z výsledku hledání.';

    private const string PERCENT_DESCRIPTION = 'Kolik procent slevy řekl, jako číslo: deset procent → 10, sedm a půl procenta → 7.5.';

    private const string SAID_DESCRIPTION = 'Jeho slova o slevě, doslova z jeho zprávy, jak je napsal, nic nepřidávej.';

    private const string FROM_DESCRIPTION = 'null; vyplň, jen když ti nástroj řekl, že nabídka má i novější neodeslanou verzi: sent = sleva z verze, kterou zákazník má, unsent = sleva z té neodeslané.';

    public const string READY = 'Nová verze nabídky se slevou je připravená, zákazníkovi ještě neodešla. Když se zákazník na slevu ptal, je jeho otázka vyřízená a slevu se dozví z nabídky, až odejde.';

    private const string FAILED = 'Nabídku se slevou nejde připravit';

    public const string NOT_WRITTEN = 'Sleva se do nabídky nezapsala: ';

    public const string NO_QUOTE = self::NOT_WRITTEN.'nabídku s tímhle quote_id ve firmě nenajdu. Najdi ji mezi záznamy.';

    public const string NO_PERCENT = self::NOT_WRITTEN.'sleva je číslo od 0.01 do 100, nejvýš se dvěma desetinnými místy. Když nevíš, kolik procent řemeslník myslel, zeptej se ho.';

    public const string WHICH = self::NOT_WRITTEN.'zákazník má verzi za %s a novější neodeslaná verze je za %s. Pošli to znovu s from. '
        .'Když řemeslník jen mění slevu, kterou řekl předtím, je to sent; když chce slevu ještě k úpravám v neodeslané verzi, je to unsent. Když to z rozhovoru nepoznáš, zeptej se ho.';

    /** Co Bára doplní, než nabídka se slevou půjde poslat, podle kódu odmítnutí karty; sleva se pak počítá z doplněné verze. */
    public const array HINTS = [
        'quote_incomplete' => ' Zeptej se řemeslníka na sazbu DPH u položek s odhadem a doplň ji přes draft_quote (quote_id, všechny položky, u těchto vat_code). Pak zavolej znovu discount_quote s from: unsent.',
        'quote_validity_lapsed' => ' Zeptej se řemeslníka, na jak dlouho má nabídka platit, a zapiš to přes draft_quote (quote_id, všechny položky a valid_days). Pak zavolej znovu discount_quote s from: unsent.',
    ];

    public function __construct(private Actions $actions, private DiscountSendCard $card, private AskedDiscount $asked, private HisWordsInTurn $words) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'quote_id' => ['type' => 'string', 'description' => self::QUOTE_DESCRIPTION],
                'discount_percent' => ['type' => 'number', 'description' => self::PERCENT_DESCRIPTION],
                'said' => ['type' => 'string', 'minLength' => HisWordsInTurn::MIN_LENGTH, 'description' => self::SAID_DESCRIPTION],
                'from' => ['type' => ['string', 'null'], 'enum' => [self::FROM_SENT, self::FROM_UNSENT, null], 'description' => self::FROM_DESCRIPTION],
            ],
            'required' => ['quote_id', 'discount_percent', 'said', 'from'],
        ], StrictSchema::JSON_FLAGS));
    }

    /** Zapisuje verzi nabídky za řemeslníka; odešle ji až příkaz karty po jeho souhlasu. */
    public function riskType(): string
    {
        return EditQuote::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return QuoteJob::customerOf(QuoteJob::quoteIdOf($call), $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Obnovený tah: karta je poslední krok celku, takže když vznikla, je zapsané všechno.
        $done = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($done !== null) {
            return self::ready($done, $run);
        }
        $said = is_string($call->input['said'] ?? null) ? trim($call->input['said']) : '';
        $heard = $this->words->heard($run, $said);
        if ($heard === null) {
            return ToolOutcome::error(HisWordsInTurn::NOT_HIS_WORDS);
        }
        $prepared = CompanyContext::run($run->turn->companyId, fn (): array|ToolOutcome => self::prepare($call));
        if ($prepared instanceof ToolOutcome) {
            return $prepared;
        }
        [$quote, $content] = $prepared;
        try {
            return self::ready($this->write($call, $run, $quote, $content, $said, $heard), $run);
        } catch (Rejection $rejection) {
            return ToolOutcome::error($rejection->getMessage().(self::HINTS[$rejection->reasonCode] ?? ''));
        }
    }

    /**
     * Nabídka a obsah její nové verze se slevou, nebo rada modelu. Čte ve firmě tahu.
     *
     * @return array{0: Quote, 1: QuoteContent}|ToolOutcome
     */
    private static function prepare(ToolCall $call): array|ToolOutcome
    {
        $id = QuoteJob::quoteIdOf($call);
        $quote = $id === null ? null : Quote::query()->find($id);
        if ($quote === null) {
            return ToolOutcome::error(self::NO_QUOTE);
        }
        if ($quote->state === Quote::ACCEPTED) {
            return ToolOutcome::error(DraftQuoteTool::CLOSED);
        }
        // Setiny procenta z procent jsou týž převod jako haléře z korun: číslo, jak ho řekl, nejvýš se dvěma desetinnými místy.
        $discountBp = MoneyInput::minorUnits($call->input['discount_percent'] ?? null);
        if ($discountBp === null || $discountBp < 1 || $discountBp > 10000) {
            return ToolOutcome::error(self::NO_PERCENT);
        }
        $base = self::base($quote, $call->input['from'] ?? null);
        try {
            return $base instanceof ToolOutcome ? $base : [$quote, DiscountedTotals::content($base, $discountBp)];
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_WRITTEN.$rejection->getMessage());
        }
    }

    /** Verze, ze které se sleva počítá: jediná možná, nebo podle `$from`; bez něj otázka modelu s oběma částkami. */
    private static function base(Quote $quote, mixed $from): QuoteRevision|ToolOutcome
    {
        $latest = $quote->latestRevision();
        $sent = SentQuotes::latest($quote->id);
        if ($sent === null || $sent->id === $latest->id || $from === self::FROM_UNSENT) {
            return $latest;
        }

        return $from === self::FROM_SENT ? $sent : ToolOutcome::error(sprintf(self::WHICH, $sent->spokenPayable(), $latest->spokenPayable()));
    }

    /**
     * Zapíše verzi, vyřídí čekající otázku zákazníka na slevu a založí kartu k odeslání, nebo nic z toho.
     *
     * @param  array{messages: string, entry_id: string, at: CarbonImmutable}  $heard
     *
     * @throws Rejection
     */
    private function write(ToolCall $call, ToolRun $run, Quote $quote, QuoteContent $content, string $said, array $heard): Result
    {
        $question = $this->asked->waiting($run, $quote, $heard['at']);

        return Transaction::run(function () use ($call, $run, $quote, $content, $said, $heard, $question): Result {
            $edited = self::assertOk($this->actions->run($run->actor(), new EditQuote($quote->id, $quote->version, $content), "{$run->idempotencyKey}:quote"));
            if ($question !== null) {
                self::assertOk($this->actions->run($run->actor(), $this->asked->answer($question, $said, $heard), "{$run->idempotencyKey}:answer"));
            }
            $version = $edited->data['version'] ?? null;

            return $this->card->raise(
                $run->actor(), $run->idempotencyKey, [$quote->id, is_int($version) ? $version : throw new LogicException('Výsledek úpravy nabídky nenese verzi.')],
                $question?->id, $run->turn->id, $call->id, $run->turn->agentVersion,
            );
        });
    }

    /** @throws Rejection */
    private static function assertOk(Result $result): Result
    {
        // Nabídku mezi čtením a zápisem změnil někdo jiný: konflikt verze kód odmítnutí nemá.
        return $result->ok() ? $result : throw new Rejection('quote_discount_failed', self::NOT_WRITTEN.(string) $result->reason);
    }

    /** Připravená nabídka s otázkou, kterou řemeslník dostal (nese novou částku). */
    private static function ready(Result $raised, ToolRun $run): ToolOutcome
    {
        return CardInResult::raised(ProposeDecision::raised($raised, self::FAILED, self::READY), $run->turn->companyId);
    }
}
