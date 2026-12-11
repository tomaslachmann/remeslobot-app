<?php

namespace App\Domain\Proposals\Commands\QuoteMessage;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\Morning\MorningSend;
use App\Domain\Rooms\Outbound\RefuseOutbound;
use App\Support\Tenancy\CompanyContext;

/**
 * Zpráva zákazníkovi s odkazem na odeslanou nabídku (#1530, story Nabídka #47): po souhlasu pošle zákazníkovi zakázky
 * šablonu {@see QuoteSentTemplate} s odkazem do portálu kanálem z karty, tutéž cestou jako faktura ({@see PortalMessages}:
 * odkaz vydá `PortalLinks::issueLinked()` pro zakázku nabídky a jejího zákazníka, token jen v adrese při odeslání,
 * ADR 0005 a dodatek ADR 0047). Vstup je `quote_id` a `channel` (`null` = zákazník nemá kudy psát).
 *
 * Je krokem řetězu ({@see ChainableCommand}, {@see ChainCommand}): karta „Poslat nabídku?“ (#1531) dá napřed
 * `send_quote` a pak tuto zprávu, takže odkaz odejde až na odeslanou verzi. Při vzniku karty proto nabídka smí být
 * ještě koncept; ověří se jen, že patří zákazníkovi, u kterého karta vzniká. Při provedení musí nabídka na zákazníka
 * čekat a platit, jinak `quote_not_sent` a nic neodejde (zpráva slibuje, že ji jde v portálu přijmout).
 *
 * Neodeslání (zákazník řekl „nepište mi“, nemá kontakt, kanál z karty teď nedoručí, chyba) je odmítnutí s důvodem:
 * návrh skončí `failed` a věta souhlasu řekne „Schváleno, ale nešlo to: …“. Odeslaná verze nabídky tím nezmizí
 * (dřívější krok řetězu platí). Každý souhlas je nová zpráva s novým odkazem; starý odkaz platí dál. Opakované
 * provedení téhož souhlasu zprávu ani odkaz podruhé nevydá (klíč z klíče provedení). Zpráva je následek úkonu karty,
 * v noci proto počká na ráno jako faktura ({@see MorningSend::holdsFollowUp()}).
 */
final readonly class QuoteMessageCommand implements ChainableCommand
{
    public const string NAME = 'send_quote_message';

    /** Kód odmítnutí, když nabídka při provedení na zákazníka nečeká (neodešla, je přijatá, odmítnutá nebo prošlá). */
    public const string QUOTE_NOT_SENT = 'quote_not_sent';

    /** Proč odkaz neodešel, podle kódu {@see PortalMessageOutcome}; jiný kód je {@see self::FAILED}. */
    private const array UNSENT = [
        PortalMessageOutcome::CUSTOMER_REFUSED => 'Odkaz na nabídku zákazníkovi neodešel: řekl, ať mu nepíšeme.',
        PortalMessageOutcome::NO_CONTACT => 'Odkaz na nabídku zákazníkovi neodešel: nemá kontakt, kudy mu ho poslat.',
        RefuseOutbound::UNREACHABLE_CHANNEL => 'Odkaz na nabídku zákazníkovi neodešel: kanálem z karty mu ho teď doručit nejde.',
    ];

    private const string FAILED = 'Odkaz na nabídku zákazníkovi neodešel, poslat ho nešlo.';

    private const string NOT_SENT = 'Nabídka na zákazníka nečeká (neodešla, už je vyřízená nebo prošla), odkaz na ni neposílám.';

    private const string CODE = 'invalid_payload';

    public function __construct(private ProposalSubjects $subjects, private Channels $channels, private PortalMessages $messages) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['quote_id', 'channel'], [], self::CODE);
        $id = (string) PayloadFields::id($input, 'quote_id', self::CODE);
        $channel = $input['channel'];
        if ($channel !== null && (! is_string($channel) || $this->channels->find($channel) === null)) {
            throw new Rejection(self::CODE, 'Neznámý kanál odeslání.');
        }
        $quote = Quote::query()->find($id) ?? throw new Rejection(self::CODE, 'Nabídka neexistuje.');
        $customer = $this->subjects->get($subject->type)->customerId($subject->id);
        if ($customer !== null && strtolower($customer) !== strtolower(JobCustomer::of($quote->job_id))) {
            throw new Rejection(self::CODE, 'Nabídka nepatří zákazníkovi, u kterého karta vzniká.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    /** Odkaz do portálu vydává a zprávu posílá řemeslník, který kartu schválil (jako u faktury). */
    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        [$recipient, $revision] = CompanyContext::run($command->companyId, function () use ($command): array {
            $quote = Quote::query()->find((string) ($command->input['quote_id'] ?? ''));
            $revision = $quote === null ? null : self::awaiting($quote);

            return $revision === null ? [null, null] : [new PortalMessageRecipient($quote->job_id, JobCustomer::of($quote->job_id), $quote->id), $revision];
        });
        if ($recipient === null || $revision === null) {
            return new Result(Outcome::Rejected, null, ['code' => self::QUOTE_NOT_SENT], self::NOT_SENT);
        }
        $channel = $command->input['channel'] ?? null;
        $outcome = $this->messages->send($actor, $recipient, QuoteSentTemplate::NAME, "{$command->idempotencyKey}:quote_message", is_string($channel) ? $channel : null, fn (): array => [QuoteMessageClaim::of($revision)], followUp: true);
        if ($outcome->channel !== null) {
            return new Result(Outcome::Ok, null, ['quote_id' => $recipient->recordId, 'channel' => $outcome->channel]);
        }

        return new Result(Outcome::Rejected, null, ['code' => $outcome->code], self::UNSENT[$outcome->code ?? ''] ?? self::FAILED);
    }

    /** Poslední odeslaná verze nabídky, která na zákazníka čeká a k dnešku firmy platí; jinak `null`. */
    private static function awaiting(Quote $quote): ?QuoteRevision
    {
        $revision = SentQuotes::latest($quote->id);

        return $revision !== null && QuoteRevision::customerState($quote->state, $revision->validUntil(), Company::current()->today()) === Quote::SENT ? $revision : null;
    }
}
