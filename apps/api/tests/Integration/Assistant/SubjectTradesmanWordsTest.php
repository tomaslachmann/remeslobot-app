<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Sources\Subject\SubjectSource;
use App\Domain\Company\Company;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Slova řemeslníka z odpovězených karet subjektu jako podklad kontroly v běžném tahu zákazníka (#1989; zakladatel
 * 13. 12. 2026: „Ano, vždy (Doporučeno)“: Bára smí zákazníkovi kdykoli zopakovat, co jí k němu řemeslník řekl, včetně
 * podmínek, které mu vzkázal; sleva a cena zůstávají pod dohodami). Šev tahu s fake modelem a zdroj tahu přímo.
 * Případ z E2E 13. 12.: řemeslník odpověděl na kartu „vzorek ve středu přivezu“, navazující tah to předal a další
 * odpověď zákazníkovi to zopakovala; kontrola tehdy slova neměla a odpověď zamítla.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | karta místnosti, na kterou řemeslník odpověděl vlastními slovy | kontrola běžného tahu dostane `tradesman_words` se slovy, otázkou a časem odpovědi; `relayed_terms` projde |
 * | bez odpovězené karty | `relayed_terms` dál oporu nemá, kontrola neběží |
 * | karta s příkazem, který po odpovědi neprošel (`failed`) | nic nedokládá |
 * | karta jiné místnosti, karta bez slov (oznámení), karta starší než okno složky | nic nedokládá |
 * | navazující tah po odpovědi na kartu | předávaná karta je v podkladech jednou, před ní slova z dřívější karty místnosti |
 * | instrukce kontroly | domluvený termín dokládá příjezd; starší zpráva parťáka nic nepopírá; pokyn řemeslníka je jeho rozhodnutí; čas odpovědi |
 *
 * Myšlení (každá karta jednou, i z dřívějšího tahu) testuje `WatcherRelaysWordsTest`.
 * „Teď“ je pondělí 9. 11. 2026 10:00 na hodinách PHP i databáze (čas odpovědi na kartu je z hodin databáze).
 */

uses(CleanDatabase::class);

const STW_SAID = 'Dub Natura sehnat jde, vzorek ve středu přivezu.';

const STW_QUESTION = 'Seženeš dekor Dub Natura?';

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    Outbound::at('2026-11-09 10:00');
    Queue::fake([RunAssistantTurn::class, RunFollowUpTurn::class]);
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->company = Companies::create('Hájek podlahy');
    $this->room = ReplyTurns::room($this->company);
    $this->tradesman = Proposals::tradesman($this->company);
});

/** Karta `$payload` nad místností `$room` z tahu `$mode`, zodpovězená `$answer`; vrátí ID karty. */
function stwAnswered(Company $company, string $room, string $tradesman, array $answer, string $type = 'question', array $payload = ['kind' => 'text', 'text' => STW_QUESTION], AssistantMode $mode = AssistantMode::Customer): string
{
    $card = Proposals::id(Proposals::send($company, Proposals::make($type, $payload, $room, turnId: Turns::finished($company, $mode, $room))));
    Turns::drainEvents();
    expect(Proposals::answer($company, $tradesman, $card, $answer)->ok())->toBeTrue();
    Turns::drainEvents();

    return $card;
}

/** Podklady `tradesman_words`, které by kontrola dostala v běžném tahu zákazníka nad místností `$room`. @return list<array<string, mixed>> */
function stwWords(Company $company, string $room): array
{
    // Začátek tahu dává databáze, jejíž hodiny s testem necestují: tah začne „teď“ podle hodin testu.
    Turns::repairInserts();
    Turns::startAt(CarbonImmutable::now());
    $turn = Turns::finished($company, AssistantMode::Customer, $room);

    return CompanyContext::run($company->id, fn (): array => array_column(app(SubjectSource::class)->checkFacts(TurnRecord::query()->findOrFail($turn)->turn()), 'content'));
}

it('běžný tah zákazníka: kontrola dostane slova řemeslníka z odpovězené karty místnosti i s časem odpovědi a relayed_terms projde', function () {
    // Odpověď na kartu už zákazníkovi předal dřívější tah (tady otázka z myšlení, navazující tah nevznikne).
    stwAnswered($this->company, $this->room, $this->tradesman, ['text' => STW_SAID], mode: AssistantMode::Watcher);
    Turns::startAt(Outbound::at('2026-11-11 09:00'));
    Rooms::sms($this->company, '+420777123456', 'Kdy tedy přijedete a přivezete ten vzorek?');
    $model = FakeModel::swap([ReplyTurns::call('Vzorek dekoru Dub Natura vám pan Hájek přiveze ukázat.', [['kind' => 'relayed_terms']]), ReplyTurns::checkPasses()]);

    Turns::run($this->company, $this->room);
    $input = ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0]);

    expect($input['claims'])->toBe([['kind' => 'relayed_terms', 'rests_on' => ClaimCheck::TRADESMAN_WORDS]])
        ->and(array_values(array_filter($input['facts'], fn (array $fact) => $fact['kind'] === ClaimCheck::TRADESMAN_WORDS)))->toBe([[
            'kind' => ClaimCheck::TRADESMAN_WORDS,
            'content' => ['said' => STW_SAID, 'question' => STW_QUESTION, 'answered' => ['date' => '2026-11-09', 'weekday' => 'pondělí', 'time' => '10:00']],
        ]])
        ->and(array_column(Turns::outbound($this->company, $this->room), 'body'))->toContain('Vzorek dekoru Dub Natura vám pan Hájek přiveze ukázat.');
});

it('bez odpovězené karty relayed_terms v běžném tahu oporu nemá: kontrola neběží a nic neodejde', function () {
    $model = FakeModel::swap([ReplyTurns::call('Vzorek vám pan Hájek přiveze ve středu.', [['kind' => 'relayed_terms']]), Reply::withText('Konec.'), ReplyTurns::forcedFails()]);

    Turns::run($this->company, $this->room);

    expect(ReplyTurns::checkCalls($model))->toBe([])
        ->and(ReplyTurns::results($model)[0][0])->toContain('nemá oporu')
        ->and(array_column(Turns::outbound($this->company, $this->room), 'body'))->not->toContain('Vzorek vám pan Hájek přiveze ve středu.');
});

it('karty, které nic nedokládají: jiná místnost, karta bez slov a karta starší než okno složky; ostatní od nejstarší', function () {
    $other = (string) Rooms::sms($this->company, '+420777999888', 'Dobrý den, máte volno?')->roomId;
    stwAnswered($this->company, $other, $this->tradesman, ['text' => 'K nim přijedu v pátek.']);
    stwAnswered($this->company, $this->room, $this->tradesman, ['acknowledged' => true], 'notice', ['text' => 'Novák poslal fotky koupelny.']);
    expect(stwWords($this->company, $this->room))->toBe([]);

    Outbound::at('2026-11-09 11:00');
    stwAnswered($this->company, $this->room, $this->tradesman, ['text' => STW_SAID]);
    Outbound::at('2026-11-09 12:00');
    stwAnswered($this->company, $this->room, $this->tradesman, ['text' => 'Předsíň ať taky uvolní.'], payload: ['kind' => 'text', 'text' => 'Co má Nováková připravit?']);
    expect(array_column(stwWords($this->company, $this->room), 'said'))->toBe([STW_SAID, 'Předsíň ať taky uvolní.']);

    Outbound::at('2026-11-24 11:00');
    expect(stwWords($this->company, $this->room))->toBe([]);
});

it('karta s příkazem, který po odpovědi neprošel: slova na kartě má, ale nic nedokládá', function () {
    // Poznámka od zákazníka z místnosti bez člověka: „Zapamatovat“ nemá ke komu zapsat, karta skončí `failed`.
    $room = (string) Rooms::hiddenCall($this->company, 'call-1')->roomId;
    $note = Proposals::id(Proposals::raise($this->company, 'question', ['kind' => 'customer_note', 'text' => 'Zvoňte dvakrát, máme psa.'], $room));
    Turns::drainEvents();
    expect(Proposals::answer($this->company, $this->tradesman, $note, ['option' => 'remember'])->ok())->toBeTrue();
    Turns::drainEvents();

    expect(Proposals::load($this->company, $note)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(stwWords($this->company, $room))->toBe([]);
});

it('navazující tah: předávaná karta je v podkladech jednou, před ní slova z dřívější karty místnosti', function () {
    TradesmanTurns::install();
    // Dřívější otázka z myšlení: její odpověď navazující tah nezaloží.
    stwAnswered($this->company, $this->room, $this->tradesman, ['text' => STW_SAID], mode: AssistantMode::Watcher);
    Outbound::at('2026-11-09 10:05');
    $card = CardAnswers::ask($this->company, $this->room);
    expect(Proposals::answer($this->company, $this->tradesman, $card, ['option' => CardAnswers::OPTION])->ok())->toBeTrue();
    Turns::drainEvents();

    Turns::startAt(CarbonImmutable::now());
    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(CardAnswers::REPLY), ReplyTurns::checkPasses()]);
    $facts = ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['facts'];

    expect(array_column(array_values(array_filter($facts, fn (array $fact) => $fact['kind'] === ClaimCheck::TRADESMAN_WORDS)), 'content'))->toBe([
        ['said' => STW_SAID, 'question' => STW_QUESTION, 'answered' => ['date' => '2026-11-09', 'weekday' => 'pondělí', 'time' => '10:00']],
        ['said' => CardAnswers::OPTION, 'question' => CardAnswers::QUESTION],
    ]);
});

it('instrukce kontroly: domluvený termín dokládá příjezd, starší zpráva parťáka nic nepopírá, pokyn řemeslníka je jeho rozhodnutí', function () {
    $reply = (new CustomerReplyCheck)->instructions();

    expect($reply)->toContain('agreed = domluvený: tvrzení dokládá i to, že řemeslník v ten čas přijede, takže slib příjezdu v čase z phrase oporu má;')
        ->toContain('Řemeslník mluví k parťákovi, takže jeho slova bývají pokyn („napiš jí, že…“, „slevu jí nedávej“, „potvrď jí středu“): pokyn říká jeho rozhodnutí a parťák ho smí zákazníkovi předat jako rozhodnutí řemeslníka. Věta o pokynech pro parťáka u tvrzení agreement se slov řemeslníka netýká.')
        ->toContain('Kdy to řekl, říká content.answered (date, weekday, time): den, který řekl vůči chvíli odpovědi (zítra, pozítří), se počítá od ní.');
    // Sdílený odstavec o assistant_said platí pro obě kontroly textu zákazníkovi.
    foreach ([$reply, (new InitiatedMessageCheck)->instructions()] as $instructions) {
        expect($instructions)->toContain('Starší zpráva v assistant_said tvrzení ani podklad nepopírá: jak věc stojí teď, říkají claims a facts, ne to, co parťák psal dřív (třeba že termín teprve ověří).');
    }
});
