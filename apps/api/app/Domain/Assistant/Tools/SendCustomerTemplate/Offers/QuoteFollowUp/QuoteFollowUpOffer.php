<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\QuoteFollowUp;

use App\Domain\Assistant\Context\Dossier\OpenItems\Appointments\SubjectJobs;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AskedOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\LinkedOffer;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ReturnedQuoteQuestions;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpKey;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpTemplate;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\Sent\QuoteSentAttachment;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Připomenutí odeslané nabídky, na kterou zákazník nereagoval ({@see QuoteFollowUpTemplate}, #56). Model dá jen ID
 * nabídky ze složky (`open_quotes`); kód ověří, že je to nabídka zakázky subjektu tahu, která pořád čeká na zákazníka
 * a neprošla, a tvrzení složí z její poslední odeslané verze (nová verze = připomíná se ona). Dokud nad ní čeká novější
 * neodeslaná verze ({@see SentQuotes::withNewerVersion()}), nepřipomíná se nic: cena staré verze není opora. Odkaz i schválený název
 * zakázky jsou ty, které zákazník dostal se zprávou o nabídce ({@see QuoteSentMessage::sentMessage()}); bez odkazu
 * připomenutí neodejde. Klíč nese
 * verzi, ať zprávu čekající ve frontě stáhne přeověření, když nabídka mezitím přestane čekat (`quote_not_awaiting`).
 * Dokud se Bára řemeslníka ptá, jestli poslat zastavenou zprávu o téže nabídce, připomenutí počká
 * ({@see ReturnedQuoteQuestions}, #2522).
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class QuoteFollowUpOffer implements AskedOffer, LinkedOffer
{
    /** TODO(#746): texty pro model bez evalu. */
    public const string NOT_AWAITING = 'Nabídka %s není odeslaná nabídka tohoto zákazníka, která čeká na jeho odpověď (třeba ji mezitím přijal, odmítl nebo ji řemeslník stáhl); nic neodešlo.';

    public const string LAPSED = 'Nabídce %s skončila platnost, připomenout ji nejde; nic neodešlo. Jestli ji prodloužit, rozhodne řemeslník.';

    public const string UPDATING = 'Nabídku %s řemeslník upravuje a novou verzi ještě neposlal, starou připomenout nejde; nic neodešlo. Kdy novou poslat, rozhodne řemeslník; když na ni zákazník čeká dlouho, připomeň mu ji.';

    public const string NO_LINK = 'Zákazník k nabídce %s nedostal odkaz, nebo už neplatí, takže připomenutí poslat nejde; nic neodešlo. Napiš mu vlastními slovy (write_customer), nebo se zeptej řemeslníka.';

    /** Důvod pro řemeslníka u schválené karty, kterou předběhla původní nabídka; schválil zakladatel 27. 12. 2026 (#2522). */
    public const string OVERTAKEN = 'Neodešla, protože tahle nabídka zákazníkovi mezitím odešla nebo čeká na odeslání.';

    /** Kolik čekajících nabídek subjektu se při ověření prohlédne; stejný řád jako část složky. */
    private const int LIMIT = 50;

    public function __construct(private SubjectJobs $jobs, private QuoteSentMessage $sent, private ReturnedQuoteQuestions $returned) {}

    public function name(): string
    {
        return QuoteFollowUpTemplate::NAME;
    }

    public function description(): string
    {
        return 'připomenutí odeslané nabídky, na kterou zákazník nereagoval, s odkazem, kde ji přijme (tvrzení quote: quote_id čekající nabídky z open_quotes); částku a platnost doplní kód';
    }

    public function claimKinds(): array
    {
        return ['quote'];
    }

    public function claims(array $ids, array $focus): array|string
    {
        $id = $ids['quote'] ?? '';
        $revision = $this->awaiting($id, $focus);
        if ($revision === null) {
            return sprintf(self::NOT_AWAITING, $id);
        }
        $company = Company::current();
        if ($revision->lapsedOn($company->today())) {
            return sprintf(self::LAPSED, $id);
        }
        if (SentQuotes::withNewerVersion([$revision->quote_id]) !== []) {
            return sprintf(self::UPDATING, $id);
        }

        return [QuoteMessageClaim::followingUp($revision, $company->timezone, $this->sentMessage($id, $focus))];
    }

    public function link(array $ids, array $focus): MessageLinkRef|string
    {
        $id = $ids['quote'] ?? '';
        $room = $focus['room_id'];
        $link = $room === null ? null : $this->sent->sentLink(Str::lower($id), $room);

        return $link ?? sprintf(self::NO_LINK, $id);
    }

    /**
     * Zpráva o nabídce `$id`, jejíž odkaz zákazník místnosti z ohniska `$focus` dostal a pořád platí; z ní je i název.
     *
     * @param  Focus  $focus
     */
    private function sentMessage(string $id, array $focus): ?RoomMessage
    {
        $room = $focus['room_id'];

        return $room === null ? null : $this->sent->sentMessage(Str::lower($id), $room);
    }

    public function waitingQuestion(array $ids): ?Proposal
    {
        return $this->returned->waitingOn(Str::lower($ids['quote'] ?? ''));
    }

    /** „Posílám nabídku“: po ní karta nese starý odkaz ({@see self::link()}). Odpověď s cenou připomenutí nenahrazuje. */
    public function sentAbout(RoomMessage $message): ?string
    {
        $revision = QuoteSentAttachment::revisionOf($message);

        return $revision === null ? null : QuoteRevision::query()->find($revision, ['id', 'quote_id'])?->quote_id;
    }

    /** Původní nabídka, kterou řemeslník pustil až po vzniku karty. Nová verze ne: u té přestaly platit údaje na kartě. */
    public function supersededSince(array $ids, CarbonInterface $since): ?string
    {
        return $this->sent->releasedSince(Str::lower($ids['quote'] ?? ''), $since) ? self::OVERTAKEN : null;
    }

    public function jobId(array $ids): ?string
    {
        return Str::isUuid($ids['quote'] ?? '') ? Quote::query()->find($ids['quote'])?->job_id : null;
    }

    public function messageKey(array $ids, string $key): string
    {
        $revision = SentQuotes::latest(Str::lower($ids['quote'] ?? ''));

        return $revision === null ? $key : QuoteFollowUpKey::of($key, $revision->id);
    }

    /**
     * Poslední odeslaná verze nabídky `$id`, když čeká na zákazníka u zakázky subjektu z ohniska `$focus`; jinak `null`.
     *
     * @param  Focus  $focus
     */
    private function awaiting(string $id, array $focus): ?QuoteRevision
    {
        foreach (SentQuotes::awaiting($this->jobs->ids($focus), self::LIMIT) as $quote) {
            if ($quote['id'] === Str::lower($id)) {
                return $quote['revision'];
            }
        }

        return null;
    }
}
