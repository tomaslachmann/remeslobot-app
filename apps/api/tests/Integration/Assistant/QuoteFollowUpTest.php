<?php

use App\Domain\Ai\Prompt;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\QuoteFollowUp\QuoteFollowUpOffer;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\Proposals\Proposal;
use App\Domain\Quotes\Actions\DiscardQuoteEdit;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpKey;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpSubject;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpTemplate;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Rechecks\StillAwaiting\QuoteStillAwaitingRecheck;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Domain\Rooms\Outbound\TemplateWordings\SetTemplateWording;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Kinds\Tone\ToneKind;
use App\Support\Time\LocalDate;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\QuoteFollowUps;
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
 * | v noci, řemeslník mezitím nabídku upraví a novou verzi nepošle | stažené (`quote_not_awaiting`) |
 * | v noci, úpravu do rána zahodí | ráno odejde |
 * | čeká novější neodeslaná verze | nic neodejde ani na kartu, `UPDATING`; po zahození úpravy odejde |
 * | v noci, zákazník mezitím napíše | stažené (`customer_wrote`) |
 * | odešla nová verze (25 m², 8 750 Kč) | připomenutí s částkou a klíčem verze 2 |
 * | nabídka stažená řemeslníkem | nic neodejde, model dostane `NOT_AWAITING` |
 * | nabídka jiného zákazníka | nic neodejde, `NOT_AWAITING` |
 * | po platnosti | nic neodejde, `LAPSED` |
 * | zpráva s odkazem k nabídce neodešla | nic neodejde, `NO_LINK` |
 * | šablona bez částky a platnosti | text bez nich; předmět e-mailu „Připomenutí nabídky“ |
 * | zpráva, jejíž klíč verzi nenese | přeověření ji nechá být |
 * | výchozí dohody jako po registraci / „nedávej vědět“ jen o zprávách vlastními slovy | odejde a řemeslník dostane oznámení: co, komu (Jan Novák) a celý text |
 * | o nabídkách „nedávej vědět“ (zúžená dohoda o komunikaci), i po dřívějším „u peněz se ptej“ | odejde, oznámení ne |
 * | myšlení po odpovědi řemeslníka na kartu Hlídače k zakázce, i při „dej vědět“ | odejde, oznámení ne: řemeslník o tom ví |
 * | zákaz zahajovat o nabídkách / o penězích / o termínech | nic / nic / odejde |
 * | pád po zařazení připomenutí, před oznámením; obnovený tah | jedno připomenutí, jedno oznámení |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['company' => $this->company, 'agreed' => $this->agreed, 'novak' => $this->novak, 'room' => $this->room, 'job' => $this->job] = QuoteFollowUps::scene();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/**
 * Oznámení řemeslníkovi o připomenutí pro Jana Nováka s textem `$body`, znění `$wording` v rodě persony.
 *
 * @param  array{string, string}  $wording
 */
function followUpNotice(Company $company, array $wording, string $body): string
{
    return sprintf(app(CustomerPersonas::class)->of($company->id)->gender->pick(...$wording), 'připomenutí nabídky', 'Jan Novák', $body);
}

it('čekající nabídka: Bára připomene částku, platnost a týž odkaz; zpráva odejde bez kontrolního volání', function () {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);

    $model = QuoteFollowUps::thought($this->company, $this->job, $quote);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    Outbound::dispatch('2026-11-23 10:01');
    $sent = Outbound::message($this->company, $queued->id);

    expect([$queued->initiated_by, $queued->link_kind, $queued->link_ref, $queued->held_until])->toBe([InitiatedBy::Assistant, PortalMessageLink::NAME, QuoteFollowUps::sentLink($this->company), null])
        ->and(QuoteFollowUpKey::revisionOf((string) $queued->idempotency_key))->toBe(Quotes::revision($this->company, $quote)->id)
        ->and(Outbound::zulu($queued->valid_until))->toBe('2026-12-05 23:00')
        ->and($sent->status)->toBe(OutboundStatus::Sent)
        ->and($sent->body)->toEndWith(QuoteFollowUps::TEXT)
        ->and([$queued->claims, (new QuoteFollowUpSubject)->of($queued)])->toBe([null, 'Připomenutí nabídky'])
        ->and(array_filter($model->prompts(), fn (Prompt $prompt): bool => $prompt->purpose !== Prompt::PURPOSE_TURN))->toBe([]);
});

it('firma schválila vlastní znění (tykání): připomenutí odejde v něm, s týmiž hodnotami z tvrzení a bez modelu (#56)', function () {
    $informal = 'Připomínám {quote}{validity}. Když k ní máš otázky, napiš mi. Najdeš ji tady a můžeš ji tam rovnou přijmout: {link}';
    expect(CompanyActions::run($this->company, new SetTemplateWording(QuoteFollowUpTemplate::NAME, $informal))->ok())->toBeTrue();
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);

    $model = QuoteFollowUps::thought($this->company, $this->job, $quote);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);

    expect($queued->body)->toEndWith('Připomínám nabídku na 7 000 Kč, která platí do 5. prosince. Když k ní máš otázky, napiš mi. Najdeš ji tady a můžeš ji tam rovnou přijmout: [odkaz do portálu]')
        ->and(array_filter($model->prompts(), fn (Prompt $prompt): bool => $prompt->purpose !== Prompt::PURPOSE_TURN))->toBe([]);
});

it('firma tyká, ale člověk má vlastní dohodu o tónu: dostane výchozí znění; dohoda firmy nebo jiného člověka ho nemění (#56)', function (string $scope, bool $own, string $said) {
    $informal = 'Připomínám {quote}{validity}. Když k ní máš otázky, napiš mi. Najdeš ji tady a můžeš ji tam rovnou přijmout: {link}';
    expect(CompanyActions::run($this->company, new SetTemplateWording(QuoteFollowUpTemplate::NAME, $informal))->ok())->toBeTrue();
    $person = $own ? $this->novak : People::create($this->company, 'Petr Svoboda', '+420777654321');
    Rules::id(Rules::agree($this->company, ToneKind::NAME, $scope, $scope === 'person' ? $person : null, 'Vykám.'));
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);

    QuoteFollowUps::thought($this->company, $this->job, $quote);

    expect(QuoteFollowUps::sent($this->company, $this->room)[0]->body)->toContain($said);
})->with([
    'jeho dohoda' => ['person', true, QuoteFollowUps::TEXT],
    'dohoda jiného člověka' => ['person', false, 'Když k ní máš otázky, napiš mi.'],
    'dohoda firmy' => ['company', false, 'Když k ní máš otázky, napiš mi.'],
]);

it('zpráva o nabídce nesla schválený název zakázky: připomenutí ho nese v textu i v předmětu e-mailu', function () {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak, message: false);
    QuoteFollowUps::portalMessage($this->company, $this->job, $this->novak, $quote, 'Podlaha v obýváku');

    QuoteFollowUps::thought($this->company, $this->job, $quote);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);

    expect($queued->body)->toEndWith(str_replace('nabídku na', 'nabídku k zakázce „Podlaha v obýváku“ na', QuoteFollowUps::TEXT))
        ->and($queued->claims)->toBe([['kind' => QuoteMessageClaim::APPROVED_JOB_TITLE, 'text' => 'Podlaha v obýváku']])
        ->and((new QuoteFollowUpSubject)->of($queued))->toBe('Připomenutí nabídky – Podlaha v obýváku');
});

it('připomenutí v noci počká na ráno a ráno odejde', function () {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    Outbound::at('2026-11-23 21:30');

    QuoteFollowUps::thought($this->company, $this->job, $quote);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    Outbound::dispatch('2026-11-24 09:00');

    expect($queued->held_until)->not->toBeNull()
        ->and(QuoteFollowUps::cards($this->company))->toBe([['notice', followUpNotice($this->company, TemplateNotice::TEMPLATE_HELD, $queued->body)]])
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Sent);
});

it('připomenutí čeká na ráno a nabídka mezitím přestane čekat: neodejde', function (Closure $meanwhile, string $reason) {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    Outbound::at('2026-11-23 21:30');

    QuoteFollowUps::thought($this->company, $this->job, $quote);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    Outbound::at('2026-11-23 21:45');
    $meanwhile($this, $quote);
    Outbound::dispatch('2026-11-24 09:00');

    // Oznámení vzniklo v noci a ranní stažení ho nemění: netvrdí, že zpráva odešla (review #2071 L1).
    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe($reason)
        ->and(QuoteFollowUps::cards($this->company))->toBe([['notice', followUpNotice($this->company, TemplateNotice::TEMPLATE_HELD, $queued->body)]]);
})->with([
    'zákazník ji přijal' => [fn (object $test, string $quote) => QuoteFollowUps::answer($test->company, $test->job, $test->novak, $quote), 'quote_not_awaiting'],
    'řemeslník poslal novou verzi' => [fn (object $test, string $quote) => QuoteFollowUps::secondRevision($test->company, $test->job, $test->novak, $quote), 'quote_not_awaiting'],
    'řemeslník ji upravil a novou verzi neposlal' => [fn (object $test, string $quote) => QuoteFollowUps::unsentRevision($test->company, $quote), 'quote_not_awaiting'],
    'zákazník napsal' => [fn (object $test) => Rooms::sms($test->company, '+420777123456', 'Ještě si to rozmyslím.'), 'customer_wrote'],
]);

it('po nové verzi nabídky připomene verzi 2 s její částkou', function () {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    Outbound::at('2026-11-24 10:00');
    QuoteFollowUps::secondRevision($this->company, $this->job, $this->novak, $quote);

    QuoteFollowUps::thought($this->company, $this->job, $quote);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);

    expect($queued->body)->toBe(str_replace('7 000 Kč', '8 750 Kč', QuoteFollowUps::TEXT))
        ->and($queued->link_ref)->toBe(QuoteFollowUps::sentLink($this->company))
        ->and(QuoteFollowUpKey::revisionOf((string) $queued->idempotency_key))->toBe(Quotes::revision($this->company, $quote)->id);
});

// Zakladatel 25. 12. 2026: „Cena staré verze není opora (Doporučeno)“.
it('nad odeslanou verzí čeká novější neodeslaná: starou cenu nepřipomene sama ani na kartě, po zahození úpravy ano', function (string $level) {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    // „Sama“ je výchozí dohoda; ať test počítá jen karty ke schválení, o připomenutí Bára nedává vědět.
    $level === 'ask' ? QuoteFollowUps::agree($this->company, $this->agreed, ['quote_follow_ups' => 'ask']) : Rules::agreeInitiatedNotify($this->company, 'log', 'quote_follow_ups');
    QuoteFollowUps::unsentRevision($this->company, $quote);

    $model = QuoteFollowUps::thought($this->company, $this->job, $quote);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(QuoteFollowUpOffer::UPDATING, $quote), true])
        ->and(QuoteFollowUps::sent($this->company, $this->room))->toBe([])
        ->and(QuoteFollowUps::cards($this->company))->toBe([]);

    Outbound::at('2026-11-23 10:10');
    expect(Quotes::run($this->company, new DiscardQuoteEdit($quote, 3))->ok())->toBeTrue();
    QuoteFollowUps::thought($this->company, $this->job, $quote);

    expect(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount($level === 'ask' ? 0 : 1)
        ->and(QuoteFollowUps::cards($this->company))->toHaveCount($level === 'ask' ? 1 : 0);
})->with(['dohoda „sama“ a „nedávej vědět“' => ['act'], 'dohoda „zeptej se“' => ['ask']]);

it('připomenutí čeká na ráno, řemeslník nabídku upraví a úpravu zase zahodí: ráno odejde', function () {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    Outbound::at('2026-11-23 21:30');
    QuoteFollowUps::thought($this->company, $this->job, $quote);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    Outbound::at('2026-11-23 21:45');
    QuoteFollowUps::unsentRevision($this->company, $quote);
    expect(Quotes::run($this->company, new DiscardQuoteEdit($quote, 3))->ok())->toBeTrue();

    Outbound::dispatch('2026-11-24 09:00');

    expect(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Sent);
});

it('nabídku, která na zákazníka nečeká nebo není jeho, nepřipomene a model se dozví proč', function (Closure $quoteOf) {
    $quote = $quoteOf($this);
    BlindFake::knows($quote, 'nabídka mimo složku zakázky z přípravy testu');

    $model = QuoteFollowUps::thought($this->company, $this->job, $quote);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(QuoteFollowUpOffer::NOT_AWAITING, $quote), true])
        ->and(QuoteFollowUps::sent($this->company, $this->room))->toBe([]);
})->with([
    'stažená řemeslníkem' => [function (object $test) {
        $quote = QuoteFollowUps::quote($test->company, $test->job, $test->novak);
        expect(Quotes::run($test->company, new WithdrawQuote($quote, 2))->ok())->toBeTrue();

        return $quote;
    }],
    'jiného zákazníka' => [function (object $test) {
        $other = People::create($test->company, 'Eva Malá', '+420602111222');
        Rooms::sms($test->company, '+420602111222', 'Dobrý den.');

        return QuoteFollowUps::quote($test->company, Jobs::create($test->company, $other, 'Dlažba'), $other);
    }],
]);

it('po platnosti nabídku nepřipomene', function () {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    Outbound::at('2026-12-06 10:00');

    $model = QuoteFollowUps::thought($this->company, $this->job, $quote);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(QuoteFollowUpOffer::LAPSED, $quote), true])
        ->and(QuoteFollowUps::sent($this->company, $this->room))->toBe([]);
});

it('bez zprávy s odkazem k nabídce připomenutí neodejde', function () {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak, message: false);

    $model = QuoteFollowUps::thought($this->company, $this->job, $quote);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(QuoteFollowUpOffer::NO_LINK, $quote), true])
        ->and(QuoteFollowUps::sent($this->company, $this->room))->toBe([]);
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

it('zákaz zahajovat: připomenutí drží zákaz o nabídkách i o penězích, zákaz jiné oblasti ne', function (array $rules, int $sent) {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    foreach ($rules as $topic => $forbids) {
        Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => $forbids, 'topic' => $topic]));
    }

    QuoteFollowUps::thought($this->company, $this->job, $quote);

    expect(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount($sent);
})->with([
    'nabídky' => [['quote_follow_ups' => true], 0],
    'peníze' => [['money' => true], 0],
    'termíny' => [['appointments' => true], 1],
]);

it('připomenutí odejde samo a řemeslník se o něm dozví, ledaže dohoda o komunikaci v té oblasti říká „nedávej vědět“', function (?string $quiet, bool $told) {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    if ($quiet !== null) {
        Rules::agreeInitiatedNotify($this->company, 'log', $quiet);
    }

    QuoteFollowUps::thought($this->company, $this->job, $quote);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    $notice = followUpNotice($this->company, TemplateNotice::TEMPLATE_SENT, $queued->body);

    expect($queued->body)->toEndWith(QuoteFollowUps::TEXT)
        ->and(QuoteFollowUps::cards($this->company))->toBe($told ? [['notice', $notice]] : []);
})->with([
    'výchozí dohody jako po registraci' => [null, true],
    'o nabídkách „nedávej vědět“' => ['quote_follow_ups', false],
    'jen o zprávách vlastními slovy „nedávej vědět“: rozhoduje oblast připomínání nabídek' => ['messages', true],
]);

it('připomenutí po odpovědi řemeslníka na kartu Hlídače odejde bez oznámení: řemeslník o něm ví', function () {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    $turn = Turns::finished($this->company, AssistantMode::Watcher, $this->job, subjectType: 'job');
    $asked = Proposals::id(Proposals::send($this->company, Proposals::make('question', ['kind' => 'text', 'text' => 'Mám Novákovi připomenout nabídku?', 'options' => ['ano', 'ne']], $this->job, subjectType: 'job', turnId: $turn)));
    Turns::drainEvents();
    expect(Proposals::answer($this->company, Proposals::tradesman($this->company), $asked, ['option' => 'ano'])->ok())->toBeTrue();
    Turns::drainEvents();

    QuoteFollowUps::thought($this->company, $this->job, $quote);

    expect(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount(1)
        ->and(array_map(fn (Proposal $card): string => $card->id, Outbound::proposals($this->company)))->toBe([$asked]);
});

// Zakladatel 25. 12. 2026: o penězích řečené platí i pro připomenutí, dokud pro nabídky neřekne něco užšího.
it('„u peněz se ptej“ a potom „nabídky připomínej sama“: platí poslední slovo, připomenutí odejde bez karty i oznámení', function () {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    QuoteFollowUps::agree($this->company, $this->agreed, ['money' => 'ask']);
    Outbound::at('2026-11-23 10:05');
    QuoteFollowUps::agree($this->company, [], ['quote_follow_ups' => 'act']);
    Rules::agreeInitiatedNotify($this->company, 'log', 'quote_follow_ups');

    QuoteFollowUps::thought($this->company, $this->job, $quote);

    expect(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount(1)
        ->and(QuoteFollowUps::cards($this->company))->toBe([]);
});

it('obnovený tah po pádu před oznámením: jedno připomenutí a jedno oznámení řemeslníkovi', function () {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    Turns::breakInserts('proposals', null);

    expect(fn () => QuoteFollowUps::thought($this->company, $this->job, $quote))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    app(AssistantTurns::class)->run($this->company->id, 'job', $this->job, AssistantMode::Watcher);
    $sent = QuoteFollowUps::sent($this->company, $this->room);
    $notice = followUpNotice($this->company, TemplateNotice::TEMPLATE_SENT, $sent[0]->body);

    expect($sent)->toHaveCount(1)
        ->and(QuoteFollowUps::cards($this->company))->toBe([['notice', $notice]]);
});
