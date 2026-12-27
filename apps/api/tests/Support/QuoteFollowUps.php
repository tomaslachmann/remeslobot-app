<?php

namespace Tests\Support;

use App\Domain\Actions\Actions;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpTemplate;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\Sent\JobTitle\ApprovedJobTitle;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Documents\InvoiceMessages;

/**
 * Urgence nabídky bez reakce (#56): firma s výchozími dohodami, odeslaná nabídka zakázky se zprávou s odkazem, tah Hlídače,
 * který ji připomene, karta a její schválení. Model je fake, fronta odchozích zpráv skutečná.
 */
final class QuoteFollowUps
{
    /** Text připomenutí nabídky z `Quotes::content()`. */
    public const string TEXT = 'Připomínám nabídku na 7 000 Kč, která platí do 5. prosince. Když k ní máte otázky, napište mi. Najdete ji tady a můžete ji tam rovnou přijmout: [odkaz do portálu]';

    /**
     * Pondělí 23. 11. 2026 10:00: Jan Novák napsal SMS a má zakázku; firma má výchozí dohody.
     *
     * @return array{company: Company, agreed: array<string, string>, novak: string, room: string, job: string}
     */
    public static function scene(): array
    {
        Outbound::registerTestModules();
        InvoiceMessages::realOutbound();
        // Výchozí dohody dřív než scéna: verze, která v tutéž chvíli vznikla i skončila, neprojde.
        Outbound::at('2026-11-23 09:55');
        $company = Companies::create('Hájek podlahy');
        $agreed = self::defaults($company);
        Outbound::at('2026-11-23 10:00');
        Companies::addMember($company, Companies::user());
        $novak = People::create($company, 'Jan Novák', '+420777123456');
        $room = (string) Rooms::sms($company, '+420777123456', 'Dobrý den, pošlete mi nabídku na podlahu.')->roomId;

        return ['company' => $company, 'agreed' => $agreed, 'novak' => $novak, 'room' => $room, 'job' => Jobs::create($company, $novak, 'Podlaha v obýváku')];
    }

    /** Zákazník v portálu odeslanou nabídku přijme, s `$decline` odmítne. */
    public static function answer(Company $company, string $job, string $person, string $quote, bool $decline = false): void
    {
        $links = app(PortalLinks::class);
        $token = $links->issue(Rules::tradesman($company), $job, $person);
        $customer = CompanyContext::run($company->id, fn () => $links->actor($links->open($token) ?? throw new LogicException('Odkaz neplatí.')));
        $revision = Quotes::revision($company, $quote)->id;
        expect(app(Actions::class)->run($customer, $decline ? new DeclineQuote($quote, $revision, null, 2) : new AcceptQuote($quote, $revision, 2))->ok())->toBeTrue();
    }

    /**
     * Zpráva s odkazem do portálu o poslední odeslané verzi nabídky (`quote_sent`), jak ji posílá souhlas s kartou;
     * s `$title` i s názvem zakázky, který řemeslník na kartě schválil.
     */
    public static function portalMessage(Company $company, string $job, string $person, string $quote, ?string $title = null): void
    {
        $revision = Quotes::revision($company, $quote)->id;
        $card = new ApprovedCommand($company->id, 'clen', 'navrh', 'otisk', new SubjectRef('job', $job), ['quote_id' => $quote, 'preview' => ['job_title' => $title]], ['decision' => 'approve'], 'klic');
        $claim = fn (): array => [QuoteMessageClaim::of(null, $company->timezone, jobTitle: ApprovedJobTitle::approved($card))];
        app(PortalMessages::class)->send(Outbound::tradesman($company), new PortalMessageRecipient($job, $person, $quote), QuoteSentTemplate::NAME, QuoteSentMessage::key($revision), 'sms', $claim);
    }

    /** Odeslaná nabídka zakázky `$job`; s `$message` i zpráva s odkazem do portálu. */
    public static function quote(Company $company, string $job, string $person, bool $message = true): string
    {
        $quote = (string) CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id'];
        expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
        if ($message) {
            self::portalMessage($company, $job, $person, $quote);
        }

        return $quote;
    }

    /** Řemeslník pošle verzi 2 (25 m², 8 750 Kč; `$quantity` jinak) i se zprávou s odkazem. */
    public static function secondRevision(Company $company, string $job, string $person, string $quote, string $quantity = '25.000'): void
    {
        self::unsentRevision($company, $quote, $quantity);
        expect(Quotes::run($company, SendQuote::direct($quote, 3))->ok())->toBeTrue();
        self::portalMessage($company, $job, $person, $quote);
    }

    /** Řemeslník odeslanou nabídku upraví na verzi 2 (25 m², 8 750 Kč; `$quantity` jinak), ale nepošle ji. */
    public static function unsentRevision(Company $company, string $quote, string $quantity = '25.000'): void
    {
        $content = new QuoteContent([new QuoteLine('Pokládka vinylu', $quantity, Unit::SquareMetre, 35000, 'non_payer', null, 'said')], 'net', '2026-11-05', '2026-12-05');
        expect(CompanyActions::run($company, new EditQuote($quote, 2, $content))->ok())->toBeTrue();
    }

    /** Tah Hlídače nad zakázkou, ve kterém model pošle připomenutí nabídky `$quote`, pak chce udělat `$next` (bez něj mlčí); vrátí model. */
    public static function thought(Company $company, string $job, string $quote, ?Reply $next = null, CueKind $kind = CueKind::Event): FakeModel
    {
        CompanyActions::run($company, new RecordCue('job', $job, $kind, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
        $call = Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => QuoteFollowUpTemplate::NAME, 'claims' => [['kind' => 'quote', 'id' => $quote]]], id: 'call_follow_up');
        $model = FakeModel::swap([$call, ...($next === null ? [] : [$next]), ReplyTurns::silent()]);
        app(AssistantTurns::class)->run($company->id, 'job', $job, AssistantMode::Watcher);

        return $model;
    }

    /**
     * Výchozí dohody nové firmy jako při registraci; vrátí ID verzí podle oblasti.
     *
     * @return array<string, string>
     */
    public static function defaults(Company $company): array
    {
        $ids = [];
        foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
            $ids[(string) ($agreement->params['area'] ?? $agreement->kind)] = Rules::id(CompanyActions::run($company, $agreement, actor: Rules::tradesman($company)));
        }

        return $ids;
    }

    /** Dohody `$changes` (oblast => úroveň) pro celou firmu; výchozí `$agreed` nahradí. @param array<string, string> $agreed @param array<string, string> $changes */
    public static function agree(Company $company, array $agreed, array $changes): void
    {
        foreach ($changes as $area => $level) {
            Rules::id(Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => $level, 'area' => $area], supersedes: $agreed[$area] ?? null));
        }
    }

    /** @return list<array{string, mixed}> druh a text karet firmy */
    public static function cards(Company $company): array
    {
        return array_map(fn ($card) => [$card->type, $card->payload['text'] ?? null], Outbound::proposals($company));
    }

    /** @return list<RoomMessage> připomenutí nabídky v místnosti */
    public static function sent(Company $company, string $room): array
    {
        return array_values(array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message): bool => $message->template === QuoteFollowUpTemplate::NAME));
    }

    /** Zpráva s odkazem o nabídce, ze které má připomenutí odkaz převzít (poslední). */
    public static function sentLink(Company $company): ?string
    {
        $sent = array_values(array_filter(InvoiceMessages::sent($company), fn (RoomMessage $message): bool => $message->template === QuoteSentTemplate::NAME));

        return $sent === [] ? null : end($sent)->link_ref;
    }

    /** Jediná karta ke schválení ve firmě. */
    public static function card(Company $company): Proposal
    {
        [$card] = array_values(array_filter(Outbound::proposals($company), fn (Proposal $proposal): bool => $proposal->type === 'approval'));

        return $card;
    }

    /** Řemeslník kartu s připomenutím schválí, s `$morning` volbou „Ráno v …“. */
    public static function approve(Company $company, bool $morning = false): Proposal
    {
        $card = self::card($company);
        Proposals::answer($company, Proposals::tradesman($company), $card->id, ['decision' => 'approve', ...($morning ? ['morning' => true] : [])]);
        Turns::drainEvents();

        return Proposals::load($company, $card->id);
    }
}
