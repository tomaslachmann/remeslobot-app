<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceNextReminder\InvoiceNextReminderOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Reminder\DocumentReminders;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Commands\SettleInvoiceReminder\InvoiceReminderDrafts;
use App\Domain\Proposals\CustomerPaymentQuestions;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ReturnedInvoiceQuestions;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Domain\Rules\Authorization\Consent;
use App\Support\Tenancy\CompanyContext;

/**
 * Připomínka platby, o kterou si řekl řemeslník odpovědí „Nezaplatil, připomeň“ (#1522) nebo v rozhovoru
 * (`remind_invoice`, #53): zprávu složí kód stejnou nabídkou a šablonou jako tah Hlídače ({@see TemplateDraft::compose()}),
 * modelu tu nezbývá co rozhodnout. První, nebo další připomínka, pozná se podle toho, jestli k faktuře už nějaká je.
 *
 * Zprávu, kterou by po schválení zastavilo nastavení zákazníka (zákaz kontaktu, „nikdy nezahajuj“, „mluvím jen já“),
 * odmítne hned stejným pravidlem jako zařazení ({@see CustomerStop::queued()}), i se zakázkou faktury, ať karta neslibuje, co
 * neodejde.
 * Pojistky iniciativy modelu (stejná šablona jednou za den, tvrdý strop útraty, denní strop karet; {@see TemplateGuards})
 * tu neplatí: o připomínku si řekl řemeslník. Druhou připomínku téže faktury, která už čeká na
 * odeslání, odmítne nabídka sama.
 */
final readonly class RequestedInvoiceReminder implements InvoiceReminderDrafts
{
    /** Proč karta nevznikla, za ní důvod. Čte ho Bára v rozhovoru řemeslníka. TODO(#746): text pro model bez evalu. */
    public const string REFUSED = 'Připomínka platby se nepřipravila. %s';

    /** Kód odmítnutí, když připomínku drží čekající otázka na platbu; její ID a jestli se ptá na tuhle fakturu nesou data. */
    public const string QUESTION_WAITS = 'payment_question_waits';

    /** Data odmítnutí {@see self::QUESTION_WAITS}: ID čekající otázky. */
    public const string QUESTION = 'question_id';

    /** Data odmítnutí {@see self::QUESTION_WAITS}: ptá se otázka právě na připomínanou fakturu? */
    public const string ON_INVOICE = 'on_invoice';

    public const string NO_CUSTOMER = 'Zákazník, kterému by šla, tu už není.';

    public function __construct(private TemplateDraft $drafts, private InvoiceReminderOffer $first, private InvoiceNextReminderOffer $next, private MessageOrigins $origins, private MessageTemplates $templates, private CustomerPaymentQuestions $questions, private ReturnedInvoiceQuestions $returned) {}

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
     * @return array{question: string, text: string, template: string, ids: array<string, string>, claims: list<TemplateClaim>, job_id: string|null}
     *
     * @throws Rejection
     */
    public function draft(string $companyId, string $roomId, string $documentId): array
    {
        return CompanyContext::run($companyId, function () use ($companyId, $roomId, $documentId): array {
            // Připomínka čekající na odeslání patří k další: její důvod řekne, že čeká, a nejmenuje šablonu z myšlení.
            $offer = $this->first->reminded($documentId, DocumentReminders::leftOrWaiting()) ? $this->next : $this->first;
            $focus = $this->drafts->focus($companyId, CueSubject::ROOM, $roomId);
            if ($focus === null || $focus['room_id'] === null) {
                throw self::refused(self::NO_CUSTOMER);
            }
            $document = Document::query()->find($documentId);
            $origin = $this->origins->of(InitiatedBy::Assistant);
            // Připomínku chce řemeslník a schválí ji kartou: úkon nese jeho souhlas, takže ji tu drží zákaz, ne „zeptej se“.
            $about = $document?->job_id === null ? null : Job::ref($document->job_id);
            $act = app(MessageActs::class)->queued($focus['room_id'], $origin, false, false, $offer->name(), null, null, $about, Consent::Member);
            $stop = CustomerStop::queued($focus['room_id'], $origin, heldAsAssistant: false, allowedWhenSilent: false, template: $offer->name(), topic: null, replyToId: null, about: $about, act: $act);
            if ($stop !== null) {
                throw self::refused($stop->text);
            }
            $ids = ['invoice' => $documentId];
            $draft = $this->drafts->compose($companyId, $offer, $ids, $focus);
            if (is_string($draft)) {
                // Důvod nabídky mluví o záznamu jeho ID; řemeslník zná fakturu podle čísla.
                throw self::refused(str_replace($documentId, ($document === null ? null : IssuedPayment::numberOf($document)) ?? '', $draft));
            }
            // Obě připomínky drží jen čekající otázka na platbu ({@see InvoiceReminderOffer::held()}).
            $held = $this->drafts->held($offer, $focus);
            if ($held !== null) {
                throw new Rejection(self::QUESTION_WAITS, sprintf(self::REFUSED, $held), $this->waitingQuestion($focus['room_id'], $documentId));
            }

            return ['question' => $this->drafts->question($companyId), 'text' => $draft['text'], 'template' => $offer->name(), 'ids' => $ids, 'claims' => $draft['claims'], 'job_id' => $document?->job_id];
        });
    }

    public function waiting(string $companyId, string $documentId): ?Proposal
    {
        return CompanyContext::run($companyId, fn (): ?Proposal => $this->drafts->currentCard($companyId, [$this->first->name(), $this->next->name()], 'invoice', strtolower($documentId)) ?? $this->returned->waitingReminder($documentId));
    }

    /**
     * Otázka na platbu, která v místnosti `$roomId` čeká: napřed ta, která se ptá na fakturu `$documentId`, jinak nejstarší.
     * Prázdné, když ji řemeslník mezitím vyřídil. Čte ve firmě volajícího.
     *
     * @return array<string, mixed>
     */
    private function waitingQuestion(string $roomId, string $documentId): array
    {
        $waiting = $this->questions->waitingIn($roomId)->orderBy('created_at')->orderBy('id')->pluck('id')->all();
        $onInvoice = $this->questions->waitingOn($documentId)->whereIn('id', $waiting)->value('id');

        return $waiting === [] ? [] : [self::QUESTION => $onInvoice ?? $waiting[0], self::ON_INVOICE => $onInvoice !== null];
    }

    private static function refused(string $reason): Rejection
    {
        return new Rejection('reminder_not_prepared', sprintf(self::REFUSED, $reason));
    }
}
