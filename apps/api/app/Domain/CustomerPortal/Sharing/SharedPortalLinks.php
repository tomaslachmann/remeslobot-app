<?php

namespace App\Domain\CustomerPortal\Sharing;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\CustomerPortal\CustomerPortalServiceProvider;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\CustomerPortal\PortalLinks;
use App\Support\Database\Transaction;
use Illuminate\Container\Attributes\Tag;
use LogicException;

/**
 * Odkaz do portálu, který řemeslník pošle zákazníkovi sám (#2047; zakladatel 15. 12. 2026: „Tlačítko Sdílet v mobilu
 * (Doporučeno)“), když ho Bára poslat nemůže. Vydává ho týž mechanismus a pro téhož příjemce jako zpráva s odkazem
 * ({@see PortalMessages}, {@see PortalLinks::issueLinked()}): odkaz zakázky záznamu, u dokladu bez zakázky odkaz na
 * jeho člověka, s platností odkazu do portálu ({@see PortalLinks}). Nic silnějšího, než co zákazníkovi odchází zprávou.
 * Který druh záznamu ID patří, řeknou moduly {@see SharedRecord}; podle druhu se tu nevětví.
 */
final readonly class SharedPortalLinks
{
    public const string EXPIRED = 'portal_link_expired';

    /** Platný odkaz na člověka adresu nesložil (otisk z klíče, který už neplatí); TODO(#119): výměna klíčů odkazů. */
    public const string UNAVAILABLE = 'portal_link_unavailable';

    /** @param  iterable<SharedRecord>  $records  druhy záznamů ({@see CustomerPortalServiceProvider::SHARED_RECORDS}) */
    public function __construct(private PortalLinks $links, #[Tag(CustomerPortalServiceProvider::SHARED_RECORDS)] private iterable $records) {}

    /**
     * Vydá odkaz do portálu k záznamu `$recordId` firmy aktéra `$actor` pod klíčem `$idempotencyKey` a vrátí jeho adresu,
     * nebo `null`, když záznam ve firmě není nebo ho stránka portálu neukazuje. Opakování pod týmž klíčem vrátí týž
     * odkaz. Zákazníkovi nic neposílá, místnost ani kontakt nepotřebuje. Běží ve firmě aktéra.
     *
     * @throws Rejection vydání odmítla akce, nebo vydaný odkaz adresu nesložil ({@see self::dead()})
     */
    public function issue(Actor $actor, string $recordId, string $idempotencyKey): ?string
    {
        $companyId = $actor->companyId ?? throw new LogicException('Odkaz do portálu vydává uživatel firmy.');
        foreach ($this->records as $record) {
            $recipient = $record->recipient($recordId);
            if ($recipient !== null) {
                // Uložený bod: mrtvý odkaz se vrátí i se záznamem příkazu, nezůstane po něm nic.
                return Transaction::run(function () use ($actor, $companyId, $recipient, $idempotencyKey): string {
                    $linkId = $this->links->issueLinked($actor, $recipient->jobId, $recipient->personId, $idempotencyKey);

                    return $this->links->url($companyId, $linkId) ?? throw self::dead($recipient);
                });
            }
        }

        return null;
    }

    /**
     * Proč vydaný odkaz adresu nesložil: odkaz zakázky neplatí, protože zakázka dávno skončila; odkaz na člověka bez
     * zakázky neprošel, jen ho nesloží žádný platný klíč (vrácený platný odkaz z doby před výměnou klíče).
     */
    private static function dead(PortalMessageRecipient $recipient): Rejection
    {
        return $recipient->jobId !== null
            ? new Rejection(self::EXPIRED, 'Odkaz do portálu by zákazníkovi už nic neukázal: zakázka skončila před víc než '.PortalLinks::VALID_DAYS_AFTER_JOB_END.' dny.')
            : new Rejection(self::UNAVAILABLE, 'Odkaz do portálu teď vydat nejde.');
    }
}
