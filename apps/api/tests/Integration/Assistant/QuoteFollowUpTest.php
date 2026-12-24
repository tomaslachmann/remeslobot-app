<?php

use App\Domain\Actions\Actions;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\QuoteFollowUp\QuoteFollowUpOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpKey;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpSubject;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpTemplate;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\Sent\JobTitle\ApprovedJobTitle;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Quotes\Rechecks\StillAwaiting\QuoteStillAwaitingRecheck;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Domain\Rooms\Outbound\TemplateWordings\SetTemplateWording;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\Tone\ToneKind;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Illuminate\Support\Str;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Urgence nabídky bez reakce (#56, story Nabídka #47 UC-6): kdy připomenout, rozhoduje Bára v myšlení (ADR 0044);
 * když se rozhodne, pošle šablonu `quote_follow_up` (`send_customer_template`) s ID nabídky ze složky. Kód ověří, že
 * nabídka zakázky pořád čeká, složí částku a platnost z poslední odeslané verze a přidá tentýž odkaz do portálu, který
 * zákazník dostal se zprávou o nabídce. Model text nepíše, kontrolní volání neproběhne. Šev tahu Hlídače se slepým fake
 * modelem nad zakázkou, skutečná fronta odchozích zpráv s hodinami databáze. „Dnes“ je pondělí 23. 11. 2026 10:00;
 * Jan Novák napsal SMS, nabídka z `Quotes::content()` (20 m² po 350 Kč, neplátce, 7 000 Kč) platí do 5. 12. 2026.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | čekající nabídka, zpráva s odkazem odešla | připomenutí s částkou, platností a týmž odkazem, původ `assistant`, platí do konce 5. 12., klíč nese verzi; odejde; model jen v tahu; bez názvu zakázky i v předmětu |
 * | firma schválila vlastní znění | připomenutí v něm; člověk s vlastní dohodou o tónu dostane výchozí |
 * | zpráva s odkazem nesla schválený název zakázky | připomenutí ho nese v textu, v řádku zprávy i v předmětu e-mailu |
 * | připomenutí v noci, ráno beze změny | podržené na ráno, ráno odejde; oznámení „připravila…, pokud se do té doby nic nezmění“ |
 * | v noci, zákazník mezitím nabídku přijme | stažené (`quote_not_awaiting`); oznámení netvrdí, že odešlo |
 * | v noci, řemeslník mezitím pošle novou verzi | stažené (`quote_not_awaiting`) |
 * | v noci, zákazník mezitím napíše | stažené (`customer_wrote`) |
 * | odešla nová verze (25 m², 8 750 Kč) | připomenutí s částkou a klíčem verze 2 |
 * | nabídka stažená řemeslníkem | nic neodejde, model dostane `NOT_AWAITING` |
 * | nabídka jiného zákazníka | nic neodejde, `NOT_AWAITING` |
 * | po platnosti | nic neodejde, `LAPSED` |
 * | zpráva s odkazem k nabídce neodešla | nic neodejde, `NO_LINK` |
 * | šablona bez částky a platnosti | text bez nich; předmět e-mailu „Připomenutí nabídky“ |
 * | zpráva, jejíž klíč verzi nenese | přeověření ji nechá být |
 * | výchozí dohody jako po registraci / peníze „zeptej se“ / jen zprávy „sama“ | odejde a řemeslník dostane oznámení: co, komu (Jan Novák) a celý text |
 * | připomínání nabídek „sama“ | odejde, oznámení ne |
 * | připomínání nabídek „zeptej se“, nebo dohoda zrušená | karta s textem a odkazem; po schválení odejde hned, s odkazem |
 * | karta čeká, řemeslník pošle novou verzi | schválení nic nepošle |
 * | schválené na ráno, mezitím zákaz o nabídkách / o penězích | ráno neodejde |
 * | zákaz zahajovat o nabídkách / o penězích / o termínech | nic / nic / odejde |
 * | pád po zařazení připomenutí, před oznámením; obnovený tah | jedno připomenutí, jedno oznámení |
 */

uses(CleanDatabase::class);

const FOLLOW_UP_TEXT = 'Připomínám nabídku na 7 000 Kč, která platí do 5. prosince. Když k ní máte otázky, napište mi. Najdete ji tady a můžete ji tam rovnou přijmout: [odkaz do portálu]';

beforeEach(function () {
    Outbound::registerTestModules();
    InvoiceMessages::realOutbound();
    // Výchozí dohody dřív než scéna: verze, která v tutéž chvíli vznikla i skončila, neprojde.
    Outbound::at('2026-11-23 09:55');
    $this->company = Companies::create('Hájek podlahy');
    $this->agreed = followUpDefaults($this->company);
    Outbound::at('2026-11-23 10:00');
    Companies::addMember($this->company, Companies::user());
    $this->novak = People::create($this->company, 'Jan Novák', '+420777123456');
    $this->room = (string) Rooms::sms($this->company, '+420777123456', 'Dobrý den, pošlete mi nabídku na podlahu.')->roomId;
    $this->job = Jobs::create($this->company, $this->novak, 'Podlaha v obýváku');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/**
 * Zpráva s odkazem do portálu o poslední odeslané verzi nabídky (`quote_sent`), jak ji posílá souhlas s kartou;
 * s `$title` i s názvem zakázky, který řemeslník na kartě schválil.
 */
function followUpPortalMessage(Company $company, string $job, string $person, string $quote, ?string $title = null): void
{
    $revision = Quotes::revision($company, $quote)->id;
    $card = new ApprovedCommand($company->id, 'clen', 'navrh', 'otisk', new SubjectRef('job', $job), ['quote_id' => $quote, 'preview' => ['job_title' => $title]], ['decision' => 'approve'], 'klic');
    $claim = fn (): array => [QuoteMessageClaim::of(null, $company->timezone, jobTitle: ApprovedJobTitle::approved($card))];
    app(PortalMessages::class)->send(Outbound::tradesman($company), new PortalMessageRecipient($job, $person, $quote), QuoteSentTemplate::NAME, QuoteSentMessage::key($revision), 'sms', $claim);
}

/** Odeslaná nabídka zakázky `$job`; s `$message` i zpráva s odkazem do portálu. */
function followUpQuote(Company $company, string $job, string $person, bool $message = true): string
{
    $quote = (string) CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    if ($message) {
        followUpPortalMessage($company, $job, $person, $quote);
    }

    return $quote;
}

/** Řemeslník pošle verzi 2 (25 m², 8 750 Kč; `$quantity` jinak) i se zprávou s odkazem. */
function followUpSecondRevision(Company $company, string $job, string $person, string $quote, string $quantity = '25.000'): void
{
    $content = new QuoteContent([new QuoteLine('Pokládka vinylu', $quantity, Unit::SquareMetre, 35000, 'non_payer', null, 'said')], 'net', '2026-11-05', '2026-12-05');
    expect(CompanyActions::run($company, new EditQuote($quote, 2, $content))->ok())->toBeTrue()
        ->and(Quotes::run($company, SendQuote::direct($quote, 3))->ok())->toBeTrue();
    followUpPortalMessage($company, $job, $person, $quote);
}

/** Tah Hlídače nad zakázkou, ve kterém model pošle připomenutí nabídky `$quote` a pak mlčí; vrátí model. */
function followUpThought(Company $company, string $job, string $quote): FakeModel
{
    CompanyActions::run($company, new RecordCue('job', $job, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $call = Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => QuoteFollowUpTemplate::NAME, 'claims' => [['kind' => 'quote', 'id' => $quote]]], id: 'call_follow_up');
    $model = FakeModel::swap([$call, ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($company->id, 'job', $job, AssistantMode::Watcher);

    return $model;
}

/**
 * Výchozí dohody nové firmy jako při registraci; vrátí ID verzí podle oblasti.
 *
 * @return array<string, string>
 */
function followUpDefaults(Company $company): array
{
    $ids = [];
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        $ids[(string) ($agreement->params['area'] ?? $agreement->kind)] = Rules::id(CompanyActions::run($company, $agreement, actor: Rules::tradesman($company)));
    }

    return $ids;
}

/** Dohody `$changes` (oblast => úroveň) pro celou firmu; výchozí `$agreed` nahradí. @param array<string, string> $agreed @param array<string, string> $changes */
function followUpAgree(Company $company, array $agreed, array $changes): void
{
    foreach ($changes as $area => $level) {
        Rules::id(Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => $level, 'area' => $area], supersedes: $agreed[$area] ?? null));
    }
}

/**
 * Oznámení řemeslníkovi o připomenutí pro Jana Nováka s textem `$body`, znění `$wording` v rodě persony.
 *
 * @param  array{string, string}  $wording
 */
function followUpNotice(Company $company, array $wording, string $body): string
{
    return sprintf(app(CustomerPersonas::class)->of($company->id)->gender->pick(...$wording), 'připomenutí nabídky', 'Jan Novák', $body);
}

/** @return list<array{string, mixed}> druh a text karet firmy */
function followUpCards(Company $company): array
{
    return array_map(fn ($card) => [$card->type, $card->payload['text'] ?? null], Outbound::proposals($company));
}

/** @return list<RoomMessage> připomenutí nabídky v místnosti */
function followUps(Company $company, string $room): array
{
    return array_values(array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message): bool => $message->template === QuoteFollowUpTemplate::NAME));
}

/** Zpráva s odkazem o nabídce, ze které má připomenutí odkaz převzít (poslední). */
function followUpSentLink(Company $company): ?string
{
    $sent = array_values(array_filter(InvoiceMessages::sent($company), fn (RoomMessage $message): bool => $message->template === QuoteSentTemplate::NAME));

    return $sent === [] ? null : end($sent)->link_ref;
}

it('čekající nabídka: Bára připomene částku, platnost a týž odkaz; zpráva odejde bez kontrolního volání', function () {
    $quote = followUpQuote($this->company, $this->job, $this->novak);

    $model = followUpThought($this->company, $this->job, $quote);
    [$queued] = followUps($this->company, $this->room);
    Outbound::dispatch('2026-11-23 10:01');
    $sent = Outbound::message($this->company, $queued->id);

    expect([$queued->initiated_by, $queued->link_kind, $queued->link_ref, $queued->held_until])->toBe([InitiatedBy::Assistant, PortalMessageLink::NAME, followUpSentLink($this->company), null])
        ->and(QuoteFollowUpKey::revisionOf((string) $queued->idempotency_key))->toBe(Quotes::revision($this->company, $quote)->id)
        ->and(Outbound::zulu($queued->valid_until))->toBe('2026-12-05 23:00')
        ->and($sent->status)->toBe(OutboundStatus::Sent)
        ->and($sent->body)->toEndWith(FOLLOW_UP_TEXT)
        ->and([$queued->claims, (new QuoteFollowUpSubject)->of($queued)])->toBe([null, 'Připomenutí nabídky'])
        ->and(array_filter($model->prompts(), fn (Prompt $prompt): bool => $prompt->purpose !== Prompt::PURPOSE_TURN))->toBe([]);
});

it('firma schválila vlastní znění (tykání): připomenutí odejde v něm, s týmiž hodnotami z tvrzení a bez modelu (#56)', function () {
    $informal = 'Připomínám {quote}{validity}. Když k ní máš otázky, napiš mi. Najdeš ji tady a můžeš ji tam rovnou přijmout: {link}';
    expect(CompanyActions::run($this->company, new SetTemplateWording(QuoteFollowUpTemplate::NAME, $informal))->ok())->toBeTrue();
    $quote = followUpQuote($this->company, $this->job, $this->novak);

    $model = followUpThought($this->company, $this->job, $quote);
    [$queued] = followUps($this->company, $this->room);

    expect($queued->body)->toEndWith('Připomínám nabídku na 7 000 Kč, která platí do 5. prosince. Když k ní máš otázky, napiš mi. Najdeš ji tady a můžeš ji tam rovnou přijmout: [odkaz do portálu]')
        ->and(array_filter($model->prompts(), fn (Prompt $prompt): bool => $prompt->purpose !== Prompt::PURPOSE_TURN))->toBe([]);
});

it('firma tyká, ale člověk má vlastní dohodu o tónu: dostane výchozí znění; dohoda firmy nebo jiného člověka ho nemění (#56)', function (string $scope, bool $own, string $said) {
    $informal = 'Připomínám {quote}{validity}. Když k ní máš otázky, napiš mi. Najdeš ji tady a můžeš ji tam rovnou přijmout: {link}';
    expect(CompanyActions::run($this->company, new SetTemplateWording(QuoteFollowUpTemplate::NAME, $informal))->ok())->toBeTrue();
    $person = $own ? $this->novak : People::create($this->company, 'Petr Svoboda', '+420777654321');
    Rules::id(Rules::agree($this->company, ToneKind::NAME, $scope, $scope === 'person' ? $person : null, 'Vykám.'));
    $quote = followUpQuote($this->company, $this->job, $this->novak);

    followUpThought($this->company, $this->job, $quote);

    expect(followUps($this->company, $this->room)[0]->body)->toContain($said);
})->with([
    'jeho dohoda' => ['person', true, FOLLOW_UP_TEXT],
    'dohoda jiného člověka' => ['person', false, 'Když k ní máš otázky, napiš mi.'],
    'dohoda firmy' => ['company', false, 'Když k ní máš otázky, napiš mi.'],
]);

it('zpráva o nabídce nesla schválený název zakázky: připomenutí ho nese v textu i v předmětu e-mailu', function () {
    $quote = followUpQuote($this->company, $this->job, $this->novak, message: false);
    followUpPortalMessage($this->company, $this->job, $this->novak, $quote, 'Podlaha v obýváku');

    followUpThought($this->company, $this->job, $quote);
    [$queued] = followUps($this->company, $this->room);

    expect($queued->body)->toEndWith(str_replace('nabídku na', 'nabídku k zakázce „Podlaha v obýváku“ na', FOLLOW_UP_TEXT))
        ->and($queued->claims)->toBe([['kind' => QuoteMessageClaim::APPROVED_JOB_TITLE, 'text' => 'Podlaha v obýváku']])
        ->and((new QuoteFollowUpSubject)->of($queued))->toBe('Připomenutí nabídky – Podlaha v obýváku');
});

it('připomenutí v noci počká na ráno a ráno odejde', function () {
    $quote = followUpQuote($this->company, $this->job, $this->novak);
    Outbound::at('2026-11-23 21:30');

    followUpThought($this->company, $this->job, $quote);
    [$queued] = followUps($this->company, $this->room);
    Outbound::dispatch('2026-11-24 09:00');

    expect($queued->held_until)->not->toBeNull()
        ->and(followUpCards($this->company))->toBe([['notice', followUpNotice($this->company, TemplateNotice::TEMPLATE_HELD, $queued->body)]])
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Sent);
});

it('připomenutí čeká na ráno a nabídka mezitím přestane čekat: neodejde', function (Closure $meanwhile, string $reason) {
    $quote = followUpQuote($this->company, $this->job, $this->novak);
    Outbound::at('2026-11-23 21:30');

    followUpThought($this->company, $this->job, $quote);
    [$queued] = followUps($this->company, $this->room);
    Outbound::at('2026-11-23 21:45');
    $meanwhile($this, $quote);
    Outbound::dispatch('2026-11-24 09:00');

    // Oznámení vzniklo v noci a ranní stažení ho nemění: netvrdí, že zpráva odešla (review #2071 L1).
    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe($reason)
        ->and(followUpCards($this->company))->toBe([['notice', followUpNotice($this->company, TemplateNotice::TEMPLATE_HELD, $queued->body)]]);
})->with([
    'zákazník ji přijal' => [function (object $test, string $quote) {
        $links = app(PortalLinks::class);
        $token = $links->issue(Rules::tradesman($test->company), $test->job, $test->novak);
        $customer = CompanyContext::run($test->company->id, fn () => $links->actor($links->open($token) ?? throw new LogicException('Odkaz neplatí.')));
        expect(app(Actions::class)->run($customer, new AcceptQuote($quote, Quotes::revision($test->company, $quote)->id, 2))->ok())->toBeTrue();
    }, 'quote_not_awaiting'],
    'řemeslník poslal novou verzi' => [fn (object $test, string $quote) => followUpSecondRevision($test->company, $test->job, $test->novak, $quote), 'quote_not_awaiting'],
    'zákazník napsal' => [fn (object $test) => Rooms::sms($test->company, '+420777123456', 'Ještě si to rozmyslím.'), 'customer_wrote'],
]);

it('po nové verzi nabídky připomene verzi 2 s její částkou', function () {
    $quote = followUpQuote($this->company, $this->job, $this->novak);
    Outbound::at('2026-11-24 10:00');
    followUpSecondRevision($this->company, $this->job, $this->novak, $quote);

    followUpThought($this->company, $this->job, $quote);
    [$queued] = followUps($this->company, $this->room);

    expect($queued->body)->toBe(str_replace('7 000 Kč', '8 750 Kč', FOLLOW_UP_TEXT))
        ->and($queued->link_ref)->toBe(followUpSentLink($this->company))
        ->and(QuoteFollowUpKey::revisionOf((string) $queued->idempotency_key))->toBe(Quotes::revision($this->company, $quote)->id);
});

it('nabídku, která na zákazníka nečeká nebo není jeho, nepřipomene a model se dozví proč', function (Closure $quoteOf) {
    $quote = $quoteOf($this);
    BlindFake::knows($quote, 'nabídka mimo složku zakázky z přípravy testu');

    $model = followUpThought($this->company, $this->job, $quote);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(QuoteFollowUpOffer::NOT_AWAITING, $quote), true])
        ->and(followUps($this->company, $this->room))->toBe([]);
})->with([
    'stažená řemeslníkem' => [function (object $test) {
        $quote = followUpQuote($test->company, $test->job, $test->novak);
        expect(Quotes::run($test->company, new WithdrawQuote($quote, 2))->ok())->toBeTrue();

        return $quote;
    }],
    'jiného zákazníka' => [function (object $test) {
        $other = People::create($test->company, 'Eva Malá', '+420602111222');
        Rooms::sms($test->company, '+420602111222', 'Dobrý den.');

        return followUpQuote($test->company, Jobs::create($test->company, $other, 'Dlažba'), $other);
    }],
]);

it('po platnosti nabídku nepřipomene', function () {
    $quote = followUpQuote($this->company, $this->job, $this->novak);
    Outbound::at('2026-12-06 10:00');

    $model = followUpThought($this->company, $this->job, $quote);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(QuoteFollowUpOffer::LAPSED, $quote), true])
        ->and(followUps($this->company, $this->room))->toBe([]);
});

it('bez zprávy s odkazem k nabídce připomenutí neodejde', function () {
    $quote = followUpQuote($this->company, $this->job, $this->novak, message: false);

    $model = followUpThought($this->company, $this->job, $quote);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(QuoteFollowUpOffer::NO_LINK, $quote), true])
        ->and(followUps($this->company, $this->room))->toBe([]);
});

it('šablona bez částky a platnosti je neřekne; předmět e-mailu je věcný', function () {
    $persona = new AssistantPersona('Bára', AssistantGender::Female, TradesmanAddress::Informal);
    $text = fn (?string $until): string => (new QuoteFollowUpTemplate)->text(new TemplateClaims(QuoteMessageClaim::of($until === null ? null : LocalDate::fromString($until), $this->company->timezone)), $persona);

    expect($text(null))->toBe('Připomínám nabídku. Když k ní máte otázky, napište mi. Najdete ji tady a můžete ji tam rovnou přijmout: [odkaz do portálu]')
        ->and($text('2026-12-05'))->toStartWith('Připomínám nabídku, která platí do 5. prosince.')
        ->and((new QuoteFollowUpSubject)->of(new RoomMessage(['template' => QuoteFollowUpTemplate::NAME])))->toBe('Připomenutí nabídky');
});

it('přeověření nechá být zprávu, jejíž klíč verzi nabídky nenese', function () {
    expect((new QuoteStillAwaitingRecheck)->stillValid(new RoomMessage(['idempotency_key' => 'turn:abc:template'])))->toBeTrue();
});

/** Jediná karta ke schválení ve firmě. */
function followUpCard(Company $company): Proposal
{
    [$card] = array_values(array_filter(Outbound::proposals($company), fn (Proposal $proposal): bool => $proposal->type === 'approval'));

    return $card;
}

/** Řemeslník kartu s připomenutím schválí, s `$morning` volbou „Ráno v …“. */
function followUpApprove(Company $company, bool $morning = false): Proposal
{
    $card = followUpCard($company);
    Proposals::answer($company, Proposals::tradesman($company), $card->id, ['decision' => 'approve', ...($morning ? ['morning' => true] : [])]);
    Turns::drainEvents();

    return Proposals::load($company, $card->id);
}

it('bez povolení v dohodě o připomínání nabídek: karta s textem a odkazem, po schválení odejde hned a s odkazem', function (Closure $agreements) {
    $quote = followUpQuote($this->company, $this->job, $this->novak);
    $agreements($this->company, $this->agreed);

    followUpThought($this->company, $this->job, $quote);
    $before = followUps($this->company, $this->room);
    $reply = followUpCard($this->company)->payload['command']['input']['reply'];
    $settled = followUpApprove($this->company);
    [$queued] = followUps($this->company, $this->room);
    Outbound::dispatch('2026-11-23 10:05');

    expect($before)->toBe([])
        ->and($reply)->toEqual(['text' => FOLLOW_UP_TEXT, 'template' => QuoteFollowUpTemplate::NAME, 'ids' => ['quote' => $quote], 'link' => ['kind' => PortalMessageLink::NAME, 'ref' => followUpSentLink($this->company)]])
        ->and(array_column(followUpCards($this->company), 0))->toBe(['approval'])
        ->and($settled->outcome)->toBe(SettlementOutcome::Approved)
        ->and([$queued->initiated_by, $queued->link_kind, $queued->link_ref])->toBe([InitiatedBy::Tradesman, PortalMessageLink::NAME, followUpSentLink($this->company)])
        ->and(QuoteFollowUpKey::revisionOf((string) $queued->idempotency_key))->toBe(Quotes::revision($this->company, $quote)->id)
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Sent);
})->with([
    'nabídky „zeptej se“' => [fn (Company $company, array $agreed) => followUpAgree($company, $agreed, ['quote_follow_ups' => 'ask'])],
    'řemeslník dohodu zrušil' => [fn (Company $company, array $agreed) => expect(CompanyActions::run($company, new EndRule($agreed['quote_follow_ups']), actor: Rules::tradesman($company))->ok())->toBeTrue()],
]);

it('karta čeká a nabídka mezitím dostane novou verzi: schválení nic nepošle, ani když částka zůstala', function (string $quantity) {
    $quote = followUpQuote($this->company, $this->job, $this->novak);
    followUpAgree($this->company, $this->agreed, ['quote_follow_ups' => 'ask']);
    followUpThought($this->company, $this->job, $quote);
    Outbound::at('2026-11-23 10:10');
    followUpSecondRevision($this->company, $this->job, $this->novak, $quote, $quantity);

    expect(followUpApprove($this->company)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(followUps($this->company, $this->room))->toBe([]);
})->with(['jiná částka' => ['25.000'], 'stejná částka, jiný odkaz' => ['20.000']]);

// Zakladatel 17. 12. 2026: zákaz dohody zastaví i schválenou zprávu čekající ve frontě.
it('schválené „Ráno v …“ a řemeslník mezitím připomínání zakáže: ráno neodejde', function (string $topic) {
    $quote = followUpQuote($this->company, $this->job, $this->novak);
    followUpAgree($this->company, $this->agreed, ['quote_follow_ups' => 'ask']);
    followUpThought($this->company, $this->job, $quote);
    Outbound::at('2026-11-23 23:00');
    followUpApprove($this->company, morning: true);
    [$queued] = followUps($this->company, $this->room);
    Outbound::at('2026-11-23 23:10');
    Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => $topic]));
    Outbound::dispatch('2026-11-24 09:00');

    expect($queued->held_until)->not->toBeNull()
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Withdrawn);
})->with(['o připomínání nabídek' => ['quote_follow_ups'], 'o penězích' => ['money']]);

it('zákaz zahajovat: připomenutí drží zákaz o nabídkách i o penězích, zákaz jiné oblasti ne', function (array $rules, int $sent) {
    $quote = followUpQuote($this->company, $this->job, $this->novak);
    foreach ($rules as $topic => $forbids) {
        Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => $forbids, 'topic' => $topic]));
    }

    followUpThought($this->company, $this->job, $quote);

    expect(followUps($this->company, $this->room))->toHaveCount($sent);
})->with([
    'nabídky' => [['quote_follow_ups' => true], 0],
    'peníze' => [['money' => true], 0],
    'termíny' => [['appointments' => true], 1],
]);

it('připomenutí odejde samo a řemeslník se o něm dozví podle dohody, ledaže je „sama“', function (array $changes, bool $told) {
    $quote = followUpQuote($this->company, $this->job, $this->novak);
    followUpAgree($this->company, $this->agreed, $changes);

    followUpThought($this->company, $this->job, $quote);
    [$queued] = followUps($this->company, $this->room);
    $notice = followUpNotice($this->company, TemplateNotice::TEMPLATE_SENT, $queued->body);

    expect($queued->body)->toEndWith(FOLLOW_UP_TEXT)
        ->and(followUpCards($this->company))->toBe($told ? [['notice', $notice]] : []);
})->with([
    'výchozí dohody jako po registraci' => [[], true],
    'peníze „zeptej se“' => [['money' => 'ask'], true],
    'nabídky „sama“' => [['quote_follow_ups' => 'alone'], false],
    'jen zprávy „sama“: rozhoduje dohoda o připomínání nabídek' => [['messages' => 'alone'], true],
]);

it('obnovený tah po pádu před oznámením: jedno připomenutí a jedno oznámení řemeslníkovi', function () {
    $quote = followUpQuote($this->company, $this->job, $this->novak);
    Turns::breakInserts('proposals', null);

    expect(fn () => followUpThought($this->company, $this->job, $quote))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    app(AssistantTurns::class)->run($this->company->id, 'job', $this->job, AssistantMode::Watcher);
    $sent = followUps($this->company, $this->room);
    $notice = followUpNotice($this->company, TemplateNotice::TEMPLATE_SENT, $sent[0]->body);

    expect($sent)->toHaveCount(1)
        ->and(followUpCards($this->company))->toBe([['notice', $notice]]);
});
