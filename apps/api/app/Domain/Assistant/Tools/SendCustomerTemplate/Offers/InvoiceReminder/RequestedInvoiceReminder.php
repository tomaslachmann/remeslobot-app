<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceNextReminder\InvoiceNextReminderOffer;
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
use App\Support\Tenancy\CompanyContext;

/**
 * Připomínka platby, o kterou si řekl řemeslník odpovědí „Nezaplatil, připomeň“ (#1522): zprávu složí kód stejnou
 * nabídkou a šablonou jako tah Hlídače ({@see TemplateDraft::ready()}), modelu tu nezbývá co rozhodnout. První, nebo
 * další připomínka, pozná se podle toho, jestli k faktuře už nějaká odešla.
 *
 * Zprávu, kterou by po schválení zastavilo nastavení zákazníka (zákaz kontaktu, „nikdy nezahajuj“, „mluvím jen já“),
 * odmítne hned stejným pravidlem jako zařazení ({@see CustomerStop::queued()}), ať karta neslibuje, co neodejde. Dohodu
 * „nikdy nezahajuj“ na zakázce faktury zařazení nezná (TODO(#137)), proto se tu na ni ptá zvlášť jako pojistka tahu nad
 * zakázkou ({@see TemplateGuards::initiating()}).
 * Pojistky iniciativy modelu (stejná šablona jednou za den, tvrdý strop útraty, denní strop karet; {@see TemplateGuards})
 * tu neplatí: o připomínku si řekl řemeslník a její text ještě schválí. Druhou připomínku téže faktury, která už čeká na
 * odeslání, odmítne nabídka sama.
 */
final readonly class RequestedInvoiceReminder implements InvoiceReminderDrafts
{
    /** Proč karta nevznikla, za ní důvod. Čte ho Bára v rozhovoru řemeslníka. TODO(#746): text pro model bez evalu. */
    public const string REFUSED = 'Připomínka platby se nepřipravila. %s';

    public const string NO_CUSTOMER = 'Zákazník, kterému by šla, tu už není.';

    public function __construct(private TemplateDraft $drafts, private InvoiceReminderOffer $first, private InvoiceNextReminderOffer $next, private MessageOrigins $origins) {}

    public function draft(string $companyId, string $roomId, string $documentId): array
    {
        return CompanyContext::run($companyId, function () use ($companyId, $roomId, $documentId): array {
            $offer = $this->first->reminded($documentId, OutboundStatus::left()) ? $this->next : $this->first;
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
            return is_string($draft) ? throw self::refused(str_replace($documentId, ($document === null ? null : IssuedPayment::numberOf($document)) ?? '', $draft)) : ['question' => $this->drafts->question($companyId), 'text' => $draft['text'], 'template' => $offer->name(), 'ids' => $ids];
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
