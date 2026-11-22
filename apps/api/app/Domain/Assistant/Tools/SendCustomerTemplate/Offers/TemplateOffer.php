<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers;

use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Modes\Watcher\TemplateOffersServiceProvider;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Registry\Named;

/**
 * Šablona zprávy, kterou smí poslat myšlení ({@see SendCustomerTemplateTool}, #227): modul pod
 * {@see TemplateOffersServiceProvider::TEMPLATE_OFFERS} v podsložce `Offers/<Šablona>`. Jméno je jméno modulu šablony
 * v registru `MessageTemplates`, které model posílá jako `template_id`. Model dá jen ID záznamů k tvrzením
 * ({@see claimKinds()}); tvrzení šablony z nich složí a proti skutečnosti ověří modul ({@see claims()}), takže do
 * šablony nejde nic, co by tvrdil jen model. Šablona, která tu modul nemá, z myšlení neodejde.
 *
 * Zařazení (neutrální, nebo oblast slibující šablony) tady není: nese ho modul šablony ({@see MessageTemplate::area()}).
 *
 * @phpstan-import-type Focus from DossierSubject
 */
interface TemplateOffer extends Named
{
    /** Kdy šablonu poslat, jednou větou pro model; text šablony model nevidí. */
    public function description(): string;

    /**
     * Druhy tvrzení, ke kterým model dává ID záznamu (`appointment`); jiná nedostane a žádné nesmí chybět.
     *
     * @return list<string>
     */
    public function claimKinds(): array;

    /**
     * Tvrzení šablony ze záznamů `$ids` (ID podle druhu z {@see claimKinds()}) ověřená proti skutečnosti, nebo
     * proč neplatí (text pro model). Záznam musí patřit subjektu tahu z ohniska složky `$focus`. Čte ve firmě
     * z `CompanyContext::run()` volajícího.
     *
     * @param  array<string, string>  $ids
     * @param  Focus  $focus
     * @return list<TemplateClaim>|string
     */
    public function claims(array $ids, array $focus): array|string;

    /**
     * Klíč zprávy pod klíčem odvozeným z klíče volání `$key` se záznamy `$ids`. Zpráva, kterou může přeověření před
     * odesláním zastavit podle záznamu (termín, který mezitím přestal platit), ho v klíči nese; jinak je to `$key`.
     * Klíč smí nést i stav záznamu (verzi čekajícího termínu, #231) a pak čte databázi ve firmě z `CompanyContext::run()`
     * volajícího. Totéž volání nad nezměněným záznamem dá týž klíč (idempotence, obnova tahu); nad změněným dá jiný
     * a druhou zprávu zastaví nástroj (jedna zpráva na zamyšlení) a `TemplateGuards` (stejná šablona témuž zákazníkovi
     * jednou za den).
     *
     * @param  array<string, string>  $ids
     */
    public function messageKey(array $ids, string $key): string;
}
