<?php

namespace App\Domain\Proposals\Commands\Quotes;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Quote;
use Closure;
use Illuminate\Support\Str;

/**
 * Nabídka, nad kterou stojí karta nabídky (odeslání `send_quote` #1531, stažení `withdraw_quote` #1541): vstup nese
 * `quote_id` a verzi agregátu `expected_version`. Sdílí hledání nabídky, zákazníka v textu karty a společnou kontrolu
 * cíle (nabídka existuje, verze sedí, patří zákazníkovi subjektu karty).
 */
final readonly class QuoteCardTarget
{
    /** Nabídka mezitím zmizela (smazaný koncept). */
    public const string GONE = 'Nabídka neexistuje.';

    private const string CODE = 'invalid_payload';

    public function __construct(private ProposalSubjects $subjects) {}

    /** Nabídka z ID `$id` ve firmě z kontextu, nebo `null`. */
    public static function quote(mixed $id): ?Quote
    {
        return is_string($id) && Str::isUuid($id) ? Quote::query()->find($id) : null;
    }

    /** Zákazník zakázky nabídky, jak ho ukazují karty nabídky: jméno a kontakt. */
    public static function customer(Quote $quote): string
    {
        return Person::query()->with('identifiers')->findOrFail(JobCustomer::of($quote->job_id))->cardLabel();
    }

    /**
     * Nabídka ze vstupu karty `$input` na subjektu `$subject`: existuje, má verzi ze vstupu a má-li subjekt zákazníka
     * (místnost, zakázka), je jeho zakázky. `$state` ověří stav nabídky ještě před verzí: konečný stav (přijatá…)
     * řekne vlastní důvod, i když verzi posunul.
     *
     * @param  array<string, mixed>  $input
     * @param  (Closure(Quote): void)|null  $state
     *
     * @param-immediately-invoked-callable $state
     *
     * @throws Rejection
     */
    public function assertTarget(array $input, SubjectRef $subject, ?Closure $state = null): Quote
    {
        $id = (string) PayloadFields::id($input, 'quote_id', self::CODE);
        $version = PayloadFields::count($input, 'expected_version', self::CODE);

        $quote = Quote::query()->find($id) ?? throw new Rejection(self::CODE, self::GONE);
        if ($state !== null) {
            $state($quote);
        }
        if ($quote->version !== $version) {
            throw new Rejection('stale_version', 'Nabídka se mezitím změnila.');
        }
        $customer = $this->subjects->get($subject->type)->customerId($subject->id);
        if ($customer !== null && strtolower($customer) !== strtolower(JobCustomer::of($quote->job_id))) {
            throw new Rejection(self::CODE, 'Nabídka nepatří zákazníkovi, u kterého karta vzniká.');
        }

        return $quote;
    }
}
