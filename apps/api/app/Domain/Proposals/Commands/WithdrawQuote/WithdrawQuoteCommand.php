<?php

namespace App\Domain\Proposals\Commands\WithdrawQuote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\Quotes\QuoteCardTarget;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;

/**
 * Karta „Stáhnout nabídku?“ (#1541, story #47 UC-8): po souhlasu řemeslníka {@see WithdrawQuote} odeslanou nabídku stáhne,
 * zákazník ji v portálu už nepřijme a stránka řekne, že neplatí. Vstup je nabídka a verze agregátu (`quote_id`,
 * `expected_version`): nová verze mezi kartou a souhlasem souhlas zneplatní (konflikt verze); přijetí, odmítnutí nebo
 * stažení mezi kartou a souhlasem řekne vlastní důvod (stav se ověřuje před verzí).
 * Text karty (částka odeslané verze a zákazník) skládá kód ({@see ComposesText}). Karta, kterou by akce odmítla (přijatá
 * nabídka, koncept, odmítnutá, už stažená), nevznikne.
 *
 * Bez podpisu: akce je na potvrzení a bez oblasti (`WithoutArea`, #1839), dohoda ji nepovolí, kartu schvaluje řemeslník.
 * Zákazníkovi nic samo neodchází (hranice #1541): zprávu o stažení pošle Bára jen na jeho pokyn běžnou cestou zprávy.
 * Má-li subjekt návrhu zákazníka (místnost, zakázka), nabídka musí být jeho zakázky.
 *
 * Stažení je podnět pro myšlení přes událost `quote.withdrawn` (#1533); stav zakázky stažení nemění (#1534, `QuoteJobStatus`).
 */
final readonly class WithdrawQuoteCommand implements ComposesText, LabelsKind, ReportsOutcome
{
    public const string NAME = 'withdraw_quote';

    public const array FIELDS = ['quote_id', 'expected_version'];

    /** Text karty: částka odeslané verze (když o ní jde říct pravdu) a zákazník. */
    private const string TEXT = 'Stáhnout nabídku%s (%s)? Zákazník ji pak už nepřijme a žádnou zprávu o tom ode mě nedostane.';

    /** Věta souhlasu. */
    private const string OUTCOME = 'Nabídka%s (%s) je stažená, zákazník ji už nepřijme.';

    private const string AMOUNT = ' na %s';

    private const string CODE = 'invalid_payload';

    public function __construct(private Actions $actions, private QuoteCardTarget $target) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'stažení nabídky';
    }

    /** „Stáhnout nabídku na 7 000 Kč (Jan Novák, +420 777 123 456)? …“ z poslední odeslané verze. */
    public function text(array $input): ?string
    {
        $quote = QuoteCardTarget::quote($input['quote_id'] ?? null);

        return $quote === null ? null : sprintf(self::TEXT, self::amount($quote), QuoteCardTarget::customer($quote));
    }

    public function outcomeNote(Result $result): ?string
    {
        $quote = QuoteCardTarget::quote($result->data['quote_id'] ?? null);

        return $quote === null ? null : sprintf(self::OUTCOME, self::amount($quote), QuoteCardTarget::customer($quote));
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, self::FIELDS, [], self::CODE);
        // Stav před verzí jako v akci: přijatá nabídka řekne svůj důvod, i když přijetí verzi posunulo.
        $this->target->assertTarget($input, $subject, WithdrawQuote::assertWithdrawable(...));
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
        /** @var array{quote_id: string, expected_version: int} $input ověřený vstup */
        $input = $command->input;

        return $this->actions->run($actor, new WithdrawQuote($input['quote_id'], $input['expected_version']), $command->idempotencyKey);
    }

    /** Částka poslední odeslané verze s větou o dani, nebo nic, když o dani nejde říct pravdu. */
    private static function amount(Quote $quote): string
    {
        $payable = SentQuotes::latest($quote->id)?->spokenPayable();

        return $payable === null ? '' : sprintf(self::AMOUNT, $payable);
    }
}
