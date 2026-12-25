<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceNextReminder\InvoiceNextReminderOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Commands\SettleInvoiceReminder\InvoiceReminderDrafts;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Tenancy\CompanyContext;

/**
 * Připomínka platby, o kterou si řekl řemeslník odpovědí „Nezaplatil, připomeň“ (#1522) nebo v rozhovoru
 * (`remind_invoice`, #53): zprávu složí kód stejnou nabídkou a šablonou jako tah Hlídače ({@see TemplateDraft::ready()}),
 * modelu tu nezbývá co rozhodnout. První, nebo další připomínka, pozná se podle toho, jestli k faktuře už nějaká je.
 *
 * Zprávu, kterou by po schválení zastavilo nastavení zákazníka (zákaz kontaktu, „nikdy nezahajuj“, „mluvím jen já“),
 * odmítne hned stejným pravidlem jako zařazení ({@see CustomerStop::queued()}), ať karta neslibuje, co neodejde. Dohodu
 * „nikdy nezahajuj“ na zakázce faktury zařazení nezná (TODO(#137)), proto se tu na ni ptá zvlášť jako pojistka tahu nad
 * zakázkou ({@see TemplateGuards::initiating()}).
 * Pojistky iniciativy modelu (stejná šablona jednou za den, tvrdý strop útraty, denní strop karet; {@see TemplateGuards})
 * tu neplatí: o připomínku si řekl řemeslník. Druhou připomínku téže faktury, která už čeká na
 * odeslání, odmítne nabídka sama.
 */
final readonly class RequestedInvoiceReminder implements InvoiceReminderDrafts
{
    /** Proč karta nevznikla, za ní důvod. Čte ho Bára v rozhovoru řemeslníka. TODO(#746): text pro model bez evalu. */
    public const string REFUSED = 'Připomínka platby se nepřipravila. %s';

    public const string NO_CUSTOMER = 'Zákazník, kterému by šla, tu už není.';

    public function __construct(private TemplateDraft $drafts, private InvoiceReminderOffer $first, private InvoiceNextReminderOffer $next, private MessageOrigins $origins, private MessageTemplates $templates) {}

    /**
     * Oblasti samostatnosti, pod kterými připomínka na pokyn jde: první i další šablony. Kterou z nich faktura potřebuje,
     * se ví až z jejích připomínek, brána proto rozhodne podle přísnější.
     *
     * @return list<class-string<TemplateArea>>
     */
    public function areas(): array
    {
        return array_values(array_unique(array_filter(array_map(fn (TemplateOffer $offer) => $this->templates->get($offer->name())->area(), [$this->first, $this->next]))));
    }

    /** Klíč zprávy s připomínkou faktury `$documentId` odvozený z `$key`: první i další připomínka ho skládají stejně. */
    public function messageKey(string $documentId, string $key): string
    {
        return $this->first->messageKey(['invoice' => $documentId], $key);
    }

    /**
     * Navíc proti portu i tvrzení šablony, ať ji jde rovnou poslat (`remind_invoice` s dohodou, která to dovolí).
     *
     * @return array{question: string, text: string, template: string, ids: array<string, string>, claims: list<TemplateClaim>}
     *
     * @throws Rejection
     */
    public function draft(string $companyId, string $roomId, string $documentId): array
    {
        return CompanyContext::run($companyId, function () use ($companyId, $roomId, $documentId): array {
            // Připomínka čekající na odeslání patří k další: její důvod řekne, že čeká, a nejmenuje šablonu z myšlení.
            $offer = $this->first->reminded($documentId, [...OutboundStatus::left(), OutboundStatus::Queued]) ? $this->next : $this->first;
            $focus = $this->drafts->focus($companyId, CueSubject::ROOM, $roomId);
            if ($focus === null || $focus['room_id'] === null) {
                throw self::refused(self::NO_CUSTOMER);
            }
            $document = Document::query()->find($documentId);
            $origin = $this->origins->of(InitiatedBy::Assistant);
            $stop = CustomerStop::queued($focus['room_id'], $origin, heldAsAssistant: false, allowedWhenSilent: false, template: $offer->name(), topic: null, replyToId: null)
                ?? ($document?->job_id === null ? null : CustomerStop::agreement($focus['room_id'], $origin, CustomerStop::topicOf($offer->name()), $document->job_id));
            if ($stop !== null) {
                throw self::refused($stop->text);
            }
            $ids = ['invoice' => $documentId];
            $draft = $this->drafts->ready($companyId, $offer, $ids, $focus);

            // Důvod nabídky mluví o záznamu jeho ID; řemeslník zná fakturu podle čísla.
            return is_string($draft) ? throw self::refused(str_replace($documentId, ($document === null ? null : IssuedPayment::numberOf($document)) ?? '', $draft)) : ['question' => $this->drafts->question($companyId), 'text' => $draft['text'], 'template' => $offer->name(), 'ids' => $ids, 'claims' => $draft['claims']];
        });
    }

    public function current(Proposal $card): bool
    {
        /** @var array<string, mixed> $reply karta odpovědi zákazníkovi, tvar hlídá její založení */
        $reply = data_get($card->payload, 'command.input.reply', []);

        return in_array($reply['template'] ?? null, [$this->first->name(), $this->next->name()], true)
            && ! $this->drafts->outdated($card->company_id, $card->id, $reply);
    }

    private static function refused(string $reason): Rejection
    {
        return new Rejection('reminder_not_prepared', sprintf(self::REFUSED, $reason));
    }
}
