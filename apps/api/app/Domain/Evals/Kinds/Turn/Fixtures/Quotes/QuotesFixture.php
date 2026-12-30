<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Quotes;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\PricedLines;
use App\Domain\Evals\Kinds\Turn\Fixtures\SeedTime;
use App\Domain\Evals\Kinds\Turn\Fixtures\Signing\SeedSigner;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Units\Unit;
use Closure;
use RuntimeException;

/**
 * `fixtures.quotes`: nabídky, které řemeslník z `fixtures.member` k zakázce z `fixtures.jobs` (`job` je její pořadí)
 * sestavil a s podpisem odeslal ({@see SendQuote}); čekají na zákazníka a zakázka je „nabídnuto“. `at` je chvíle odeslání
 * ({@see SeedTime}), řádky popisuje {@see PricedLines}. Firma běhu není plátce DPH. Zpráva s nabídkou zákazníkovi z toho
 * neodejde, patří do `fixtures.history`. ID nabídek zapíše do seedu světa.
 *
 * ```yaml
 * quotes:
 *   - {job: 0, at: '-2 days 10:00', lines: [{name: Výměna umyvadla, price: 850000}]}
 * ```
 */
final readonly class QuotesFixture implements Fixture
{
    public function __construct(private Actions $actions, private SeedSigner $signer) {}

    public function name(): string
    {
        return 'quotes';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $quotes = array_map(function (mixed $value): array {
            $quote = Shape::map($value, 'fixtures.quotes', ['job', 'at', 'lines']);

            return [
                'job' => Shape::int($quote['job'] ?? null, 'fixtures.quotes.job', 0, 0) ?? 0,
                'at' => SeedTime::parse($quote['at'] ?? null, 'fixtures.quotes.at'),
                'lines' => PricedLines::parse($quote['lines'] ?? null, 'fixtures.quotes.lines'),
            ];
        }, Shape::list($config, 'fixtures.quotes', allowEmpty: false));

        return function (TurnWorld $world) use ($quotes): void {
            $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.quotes` potřebují řemeslníka z `fixtures.member`.');
            foreach ($quotes as $quote) {
                $jobId = $world->seeds->id('jobs', $quote['job']) ?? throw new RuntimeException("`fixtures.quotes` odkazují na zakázku {$quote['job']}, kterou `fixtures.jobs` nezaložily.");
                $world->seeds->add($this->name(), SeedTime::during($quote['at'], fn (): string => $this->send($world, $member, $jobId, $quote['lines'])));
            }
        };
    }

    /** @param  non-empty-list<array{name: string, quantity: string, unit: Unit, price: int}>  $lines */
    private function send(TurnWorld $world, string $member, string $jobId, array $lines): string
    {
        $actor = Actor::tradesman($world->companyId, $member);
        $today = $world->read(fn (): string => (string) Company::current()->today());
        $content = new QuoteContent(array_map(
            fn (array $line): QuoteLine => new QuoteLine($line['name'], $line['quantity'], $line['unit'], $line['price'], 'non_payer', null, 'said'),
            $lines,
        ), 'net', $today);
        $created = self::ok($this->actions->run($actor, new CreateQuote($jobId, $content)));
        $id = $created->data['quote_id'] ?? null;
        $version = $created->data['version'] ?? null;
        if (! is_string($id) || ! is_int($version)) {
            throw new RuntimeException('CreateQuote nevrátil ID a verzi nabídky.');
        }
        $send = SendQuote::direct($id, $version);
        $this->signer->during($member, fn (Closure $sign): Result => self::ok($this->actions->run($actor, $send, signature: $sign($send->signedMessage($actor)))));

        return $id;
    }

    private static function ok(Result $result): Result
    {
        return $result->ok() ? $result : throw new RuntimeException("Nabídku z `fixtures.quotes` nešlo odeslat: {$result->reason}");
    }
}
