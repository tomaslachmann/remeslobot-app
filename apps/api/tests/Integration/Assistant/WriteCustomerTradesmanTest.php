<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * `write_customer` v tahu řemeslníka (#1997 díl 2b) přes šev tahu se slepým falešným modelem. Zakladatel 13. 12. 2026:
 * „proc se bara SAMA nedoptala v sms na email ?“, „ano? to je clekem core feunkionalita báry proč by to neměla umět ?“;
 * 16. 12. 2026: „Na můj pokyn odejde hned (Doporučeno)“. Okraje rozhodl orchestrátor 16. 12. 2026 (komentář v #1997).
 * Dohody jsou skutečné výchozí dohody nové firmy (`Rules::messagesDefault`), žádné `GrantedAreas`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | pokyn řemeslníka ve 21:00 a zákazník má dnes 3 zahájené zprávy | zpráva s původem `tradesman` odejde hned, bez tichých hodin i nad stropem; oznámení nevznikne |
 * | po zařazení zprávy | tah pokračuje a končí odpovědí řemeslníkovi |
 * | zákazník, který ještě nenapsal (jen zapsané číslo) | místnost vznikne, první zpráva začne představením s firmou |
 * | dohoda o zprávách „zeptej se“ / firma bez dohody | odmítnuto s cestou na kartu se zněním (`draft_customer_message`), bez kontroly, zákazníkovi nic |
 * | „mluvím jen já“ | odmítnuto s cestou na kartu se zněním |
 * | druhá zpráva témuž zákazníkovi v tahu | odmítnuta (`ALREADY`), tah nekončí; jinému zákazníkovi odejde |
 * | karta se zněním v tomtéž tahu | zprávu Báry neblokuje |
 * | kontrola najde údaj bez opory | nic neodejde, výsledek ukáže cestu na kartu se zněním, tah nekončí |
 * | Hlídač s `person_id` jiného člověka | argument cíle nebere, píše zákazníkovi subjektu tahu |
 */

uses(CleanDatabase::class);

const WCT_TEXT = 'Dobrý den, paní Nováková, pošlete nám prosím fotky koupelny, ať to pan Hájek může nacenit.';

const WCT_ANSWER = 'Napsala jsem paní Novákové, ať pošle fotky koupelny.';

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Jana Nováková, která firmě napsala SMS; vrátí člověka a místnost. @return array{person: string, room: string} */
function wctNovakova(Appointments $scene, string $name = 'Jana Nováková', string $phone = '+420777555444'): array
{
    $person = People::create($scene->company, $name, $phone);

    return ['person' => $person, 'room' => (string) Rooms::sms($scene->company, $phone, 'Dobrý den, kdy se můžete podívat?')->roomId];
}

/** Volání `write_customer` Nováková jménem; `$name` jiný zákazník. */
function wctWrite(string $id = 'call_write', string $name = 'Jana Nováková', string $text = WCT_TEXT): Reply
{
    return Reply::withToolCall(WriteCustomerTool::NAME, ['name' => $name, 'text' => $text, 'topic' => 'messages'], id: $id);
}

/** Řemeslník napíše pokyn a model odpoví `$replies`; vrátí model. @param list<Reply|Closure(Prompt): Reply> $replies */
function wctAsk(Appointments $scene, array $replies): FakeModel
{
    return TradesmanTurns::ask($scene, 'Ozvi se Novákové, ať pošle fotky koupelny.', $replies);
}

/** @return list<RoomMessage> odchozí zprávy všech místností firmy scény */
function wctOutbound(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => array_values(RoomMessage::query()->where('direction', MessageDirection::Outbound)->orderBy('id')->get()->all()));
}

/** Text poslední odpovědi Báry v rozhovoru řemeslníka: tah po zprávě zákazníkovi pokračoval až k ní. */
function wctAnswer(Appointments $scene): ?string
{
    $answers = array_values(array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === 'text_assistant'));

    return $answers === [] ? null : end($answers)[1]['text'] ?? null;
}

/** Kolik kontrolních volání zahajované zprávy tah udělal. */
function wctChecks(FakeModel $model): int
{
    return count(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));
}

it('pokyn ve 21:00 nad denním stropem: zpráva odejde hned s původem řemeslníka, tah pokračuje odpovědí řemeslníkovi a oznámení nevznikne', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);
    foreach (range(1, 3) as $ignored) {
        Outbound::send($this->scene->company, $novakova['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    Outbound::dispatch('2026-11-09 10:05');
    Outbound::at('2026-11-09 21:00');

    $model = wctAsk($this->scene, [wctWrite(), ReplyTurns::checkPasses(), Reply::withText(WCT_ANSWER)]);
    $mine = array_values(array_filter(Outbound::outgoing($this->scene->company, $novakova['room']), fn (RoomMessage $message) => $message->initiated_by === InitiatedBy::Tradesman));
    Outbound::dispatch('2026-11-09 21:05');

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT, false]])
        ->and($mine)->toHaveCount(1)
        ->and($mine[0])->held_until->toBeNull()
        ->and(Outbound::message($this->scene->company, $mine[0]->id))->status->toBe(OutboundStatus::Sent)->body->toBe(WCT_TEXT)
        ->and(wctAnswer($this->scene))->toBe(WCT_ANSWER)
        ->and(Outbound::proposals($this->scene->company))->toBe([]);
});

it('zákazník, který ještě nenapsal: místnost vznikne a první zpráva začne představením s firmou', function () {
    Rules::messagesDefault($this->scene->company);
    People::create($this->scene->company, 'Jana Nováková', '+420777555444');

    wctAsk($this->scene, [wctWrite(), ReplyTurns::checkPasses(), Reply::withText(WCT_ANSWER)]);
    $persona = app(CustomerPersonas::class)->of($this->scene->company->id);
    $sent = array_values(array_filter(wctOutbound($this->scene), fn (RoomMessage $message) => $message->initiated_by === InitiatedBy::Tradesman));
    Outbound::dispatch('2026-11-09 10:05');

    expect($sent)->toHaveCount(1)
        ->and(Outbound::message($this->scene->company, $sent[0]->id))->status->toBe(OutboundStatus::Sent)->channel->toBe('sms')
        ->body->toBe(AiDisclosure::text($persona, 'Hájek podlahy').' '.WCT_TEXT);
});

it('bez dohody nebo s dohodou „zeptej se“ zprávu neposílá, nevolá kontrolu a ukáže cestu na kartu se zněním', function (bool $asks, string $refusal) {
    if ($asks) {
        $default = Rules::messagesDefault($this->scene->company);
        Outbound::at('2026-11-09 10:01');
        Rules::id(Rules::agree($this->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages'], supersedes: $default));
    }
    $novakova = wctNovakova($this->scene);

    $model = wctAsk($this->scene, [wctWrite(), Reply::withText('Dám ti to na kartu.')]);

    expect(ReplyTurns::results($model))->toBe([[$refusal, true]])
        ->and($refusal)->toContain(DraftCustomerMessageTool::NAME)
        ->and(wctChecks($model))->toBe(0)
        ->and(Outbound::outgoing($this->scene->company, $novakova['room']))->toBe([]);
})->with([
    'dohoda „zeptej se“' => [true, TradesmanWriting::ASK_FIRST],
    'firma bez dohody o zprávách' => [false, TradesmanWriting::NO_AGREEMENT],
]);

it('„mluvím jen já“: Bára sama nepíše a ukáže cestu na kartu se zněním', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);
    Outbound::silent($this->scene->company, $novakova['person']);

    $model = wctAsk($this->scene, [wctWrite(), Reply::withText('Dám ti to na kartu.')]);

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SILENT, true]])
        ->and(Outbound::outgoing($this->scene->company, $novakova['room']))->toBe([]);
});

it('druhá zpráva témuž zákazníkovi v tahu neodejde a tah pokračuje; jinému zákazníkovi ano', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);
    $dvorak = wctNovakova($this->scene, 'Petr Dvořák', '+420602555666');

    $model = wctAsk($this->scene, [
        wctWrite(), ReplyTurns::checkPasses(),
        wctWrite('call_again', text: 'Ještě jednou prosím o ty fotky.'),
        wctWrite('call_dvorak', 'Petr Dvořák', 'Dobrý den, pane Dvořáku, pošlete nám prosím fotky kuchyně.'), ReplyTurns::checkPasses(),
        Reply::withText('Napsala jsem oběma.'),
    ]);

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT, false], [TradesmanWriting::ALREADY, true], [TradesmanWriting::SENT, false]])
        ->and(Outbound::outgoing($this->scene->company, $novakova['room']))->toHaveCount(1)
        ->and(Outbound::outgoing($this->scene->company, $dvorak['room']))->toHaveCount(1)
        ->and(wctAnswer($this->scene))->toBe('Napsala jsem oběma.');
});

it('karta se zněním v tomtéž tahu zprávu Báry témuž zákazníkovi neblokuje', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);

    $model = wctAsk($this->scene, [
        fn () => Reply::withToolCall(DraftCustomerMessageTool::NAME, ['name' => 'Jana Nováková', 'text' => 'Přijdu o hodinu později.', 'claims' => TradesmanTurns::saidClaims($this->scene)], id: 'call_draft'),
        ReplyTurns::checkPasses(),
        wctWrite(), ReplyTurns::checkPasses(),
        Reply::withText(WCT_ANSWER),
    ]);

    expect(ReplyTurns::results($model)[1])->toBe([TradesmanWriting::SENT, false])
        ->and(Outbound::outgoing($this->scene->company, $novakova['room']))->toHaveCount(1);
});

it('kontrola najde údaj bez opory: nic neodejde, výsledek vede na kartu se zněním a tah pokračuje', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);
    $text = 'Dobrý den, pan Hájek přijde ve čtvrtek v 9.';

    $model = wctAsk($this->scene, [wctWrite(text: $text), ReplyTurns::checkFinds('ve čtvrtek v 9'), Reply::withText('Dám ti to na kartu.')]);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(WriteCustomerTool::UNSENT)->toEndWith(InstructedMessageChannel::INSTEAD)
        ->and(Outbound::outgoing($this->scene->company, $novakova['room']))->toBe([])
        ->and(wctAnswer($this->scene))->toBe('Dám ti to na kartu.');
});

it('Hlídač argumenty cíle nebere: s person_id jiného člověka píše zákazníkovi subjektu tahu', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);
    $dvorak = People::create($this->scene->company, 'Petr Dvořák', '+420602555666');
    BlindFake::knows($dvorak, 'člověk z přípravy testu; Hlídač argument cíle nebere a test hlídá, že ho ignoruje');
    $company = $this->scene->company;
    CompanyActions::run($company, new RecordCue('room', $novakova['room'], CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    FakeModel::swap([Reply::withToolCall(WriteCustomerTool::NAME, ['text' => WCT_TEXT, 'topic' => 'messages', 'person_id' => $dvorak], id: 'call_write'), ReplyTurns::checkPasses()]);

    Turns::run($company, $novakova['room'], AssistantMode::Watcher);

    expect(Outbound::outgoing($company, $novakova['room']))->toHaveCount(1)
        ->and(Outbound::outgoing($company, $novakova['room'])[0])->initiated_by->toBe(InitiatedBy::Assistant)
        ->and(wctOutbound($this->scene))->toHaveCount(1);
});
