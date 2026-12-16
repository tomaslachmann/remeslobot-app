<?php

namespace App\Domain\Assistant\Tools\RecordPayment\Watcher;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\CallActor;
use App\Domain\Assistant\Modes\Watcher\Answers\AnsweringMember;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardInResult\ShowsCardInResult;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\FollowsTradesmanAnswer;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\RecordPayment\PaymentTarget;
use App\Domain\Assistant\Tools\RecordPayment\PendingPayments;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;

/**
 * Zápis platby z odpovědi řemeslníka na otázku myšlení (#1520, story #1516 UC-1 krok 4a): „Zaplatil?“ → „jo, celé“.
 * Varianta {@see RecordPaymentTool} pro Hlídače se stejným ověřením dokladu a částky ({@see PaymentTarget}) a stejnou
 * kartou {@see RecordPaymentCommand}; žádná nová akce (rozhodnutí orchestrátora v #1516). Zakladatel 11. 12. 2026:
 * „ty asi nechapes ze watcher je "vedomi" bary co pracuje kdyz ona spi - je to porad bara“.
 *
 * Značka {@see FollowsTradesmanAnswer}: volání řekne kartu (`card_id`) a zakázku (`job_id`); odpověď člena pro tenhle
 * tah ověří kód režimu ({@see AnsweringMember}) a teprve pak volání jedná za něj ({@see CallActor}). Bez ověřené
 * odpovědi jedná jako Hlídač a třída rizika {@see RecordManualPayment} (zákazník nikdy) ho odmítne. Platba se nikdy
 * nezapíše sama: akce je bez oblasti (zakladatel 8. 12. 2026: „Vždy kartou (Doporučeno)“), takže z volání je vždy
 * karta a zapíše ji až souhlas řemeslníka, za něj. Okamžik a klíč platby jsou z jeho odpovědi na kartu, takže totéž
 * volání z téže odpovědi kartu nezdvojí; čeká-li k dokladu karta platby odkudkoli, druhá nevznikne
 * ({@see PendingPayments::onAnswer()}).
 *
 * Známý okraj: doklad bez zakázky (jen na zákazníka, #1904) tudy nejde, ověření odpovědi ({@see AnsweringMember}) stojí
 * na zakázce; takovou platbu řemeslník zapíše větou v rozhovoru (`record_payment`).
 */
final readonly class RecordPaymentOnAnswerTool implements FollowsTradesmanAnswer, ShowsCardInResult
{
    public const string NAME = 'record_payment_on_answer';

    /** Provedení bez karty nenastane (akce je bez oblasti); kdyby ano, nic se nezapíše. */
    public const string CARD_ONLY = PaymentTarget::NOT_RECORDED.'platba jde jen přes souhlas řemeslníka.';

    /** TODO(#1525): eval, že „ne“ ani odpověď na jinou otázku kartu nezaloží; změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Zavolej, když ti řemeslník na tvou otázku z přemýšlení (je v settled_cards) odpověděl, že zákazník zaplatil, celé nebo část. '
        .'Holé „ne“, „ještě ne“ ani odpověď na jinou otázku k tomu nestačí. Do card_id dej id té otázky a do job_id zakázku dokladu. '
        .'Vystavený doklad k úhradě a kolik na něm zbývá najde nástroj sám. Když řemeslník částku neřekl („zaplatil“, „celé“), pošli amount null, to je celý zbytek dokladu; jinak částku jen z jeho odpovědi, nic nedopočítávej. '
        .'Platba se nezapíše hned, řemeslník ji potvrdí sám: neoznamuj mu ji a na platbu se ho znovu neptej. Když platbu zapsat nejde, výsledek řekne proč.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"card_id":{"type":"string","description":"id tvé otázky ze settled_cards, na kterou řemeslník odpověděl."},'
        .'"job_id":{"type":"string","description":"ID zakázky, ke které doklad patří."},'
        .'"document_number":{"type":["string","null"],"maxLength":20,"description":"Číslo dokladu, když je u zakázky víc dokladů k úhradě; jinak null."},'
        .'"amount":{"type":["integer","null"],"minimum":1,"description":"Zaplacená částka v haléřích (1 000 Kč = 100000), jak ji řekl řemeslník. null = zaplatil celý zbytek dokladu."}'
        .'},"required":["card_id","job_id","document_number","amount"]}';

    public function __construct(private RecordPaymentCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, self::SCHEMA);
    }

    public function riskType(): string
    {
        return RecordManualPayment::class;
    }

    /** Karta z `card_id` a zakázka z `job_id` v témž tvaru, v jakém z ní {@see PaymentTarget} vezme doklad. */
    public function answerRef(ToolCall $call): ?array
    {
        $card = $call->input['card_id'] ?? null;

        return is_string($card) ? ['cardId' => $card, 'jobId' => JobPerson::jobId($call) ?? ''] : null;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobDocumentChoice::customer($call, $turn);
    }

    /** Jen Hlídač: v rozhovoru platbu zapisuje {@see RecordPaymentTool}. */
    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    /** Karta platby z ověřeného vstupu a odpovědi na kartu; druhou kartu k témuž dokladu nezaloží. */
    public function defer(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        return CompanyContext::run($run->turn->companyId, function () use ($call, $run): Deferral|ToolOutcome {
            // Sem volání dojde jen s odpovědí, kterou brána ověřila za člena ({@see AnsweringMember}), takže karta je.
            $answer = Proposal::query()->findOrFail($this->answerRef($call)['cardId'] ?? '');
            $payment = PaymentTarget::said($call, $run, fn (): array => [
                'told_at' => ($answer->answered_at ?? now())->utc()->toAtomString(),
                'message_id' => $answer->id,
            ]);
            if ($payment instanceof ToolOutcome) {
                return $payment;
            }

            return PendingPayments::onAnswer($payment)
                ?? new Deferral(app(TurnSubjects::class)->proposalSubjectOf($run->turn), (string) $this->command->text($payment), new CommandCall(RecordPaymentCommand::NAME, $payment));
        });
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return ToolOutcome::error(self::CARD_ONLY);
    }
}
