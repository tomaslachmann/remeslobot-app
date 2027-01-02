<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\ToolCalls;
use App\Domain\Assistant\Internal\TurnRounds;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Konec tahu kolem `reply_customer` (#626): odpovědí tah končí, co odejít nemůže, jde rovnou do
 * zálohy se správným důvodem a na pojistce kol (#1274) dostane zákazník šablonu předání. Zákazník má jednu zprávu a
 * řemeslník otázku jen, když je potřeba.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

/**
 * Volání ostatního nástroje, každé ve vlastní odpovědi modelu.
 *
 * @return list<Reply>
 */
function otherCalls(int $count): array
{
    return array_map(fn (int $i) => Reply::withToolCall('lookup', ['n' => $i], id: "call_{$i}"), range(1, $count));
}

it('po odeslané odpovědi se model už nevolá: tah je hotový, jedna zpráva a žádné předání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($a, $room);

    expect($model->remaining())->toBe(1)
        ->and($model->prompts())->toHaveCount(2)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('odpověď a otázka v jedné odpovědi modelu: brána odmítne obě, nic se neztratí a po jednom projdou', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $both = new Reply([
        new ToolCall('call_reply', ReplyCustomerTool::NAME, '{"text":"Zeptám se řemeslníka.","claims":[],"channel":null,"waiting_reply_stands":null}'),
        new ToolCall('call_ask', AskTradesmanTool::NAME, '{"question":"Kolik to bude stát?"}'),
    ], StopReason::ToolCall);
    $ask = Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Kolik to bude stát?'], id: 'call_ask_alone');
    $model = FakeModel::swap([$both, $ask, ReplyTurns::call('Zeptám se řemeslníka.', [], 'call_reply_alone'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);
    $questions = CompanyContext::run($a->id, fn () => DB::table('proposals')->where('type', 'question')->count());

    expect(array_map(fn (array $result) => $result[0], array_slice(ReplyTurns::results($model), 0, 2)))->toBe([ToolCalls::ONE_PER_REPLY, ToolCalls::ONE_PER_REPLY])
        ->and($questions)->toBe(1)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Zeptám se řemeslníka.'])
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('odpověď v posledním kole pojistky: tah je hotový bez předání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([...otherCalls(TurnRounds::LIMIT - 1), ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and($model->remaining())->toBe(1)
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('počet volání se neomezuje: po dvaceti voláních ostatních nástrojů odpověď ještě odejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([...otherCalls(20), ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[19][0])->toContain('Dokonči konverzaci')->not->toContain('pojistk')
        ->and(LookupTool::$runs)->toHaveCount(20)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('po dvaceti voláních má odpověď i další pokus po nálezu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    FakeModel::swap([
        ...otherCalls(20),
        ReplyTurns::call('Přijedeme zítra.'), ReplyTurns::checkFinds('Přijedeme zítra'),
        ReplyTurns::call('Kde to je?', [], 'call_second'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('neúspěšná odpověď se do rady nepočítá: po čtyřech jiných voláních výsledek k odpovědi ještě netlačí', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([
        ...otherCalls(4),
        ReplyTurns::call('Přijedeme zítra.'), ReplyTurns::checkFinds('Přijedeme zítra'),
        Reply::withText('Předám to.'),
        ReplyTurns::forcedFails(),
    ]);

    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[4][0])->not->toContain('Dokonči konverzaci');
});

it('nález v předposledním kole a pak jiný nástroj: na pojistce kol tah končí zálohou a šablonou předání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([
        ...otherCalls(TurnRounds::LIMIT - 2),
        ReplyTurns::call('Přijedeme zítra.'), ReplyTurns::checkFinds('Přijedeme zítra'),
        Reply::withToolCall('lookup', ['n' => 999], id: 'call_last'),
        Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($a, $room);

    expect($model->remaining())->toBe(1)
        ->and(LookupTool::$runs)->toHaveCount(TurnRounds::LIMIT - 1)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff(Turns::all($a)[0], FallbackReason::ToolLimit->value, true)]);
});

it('odpověď s NUL ve vstupu nejde zacyklit: brána ji odmítá a na pojistce kol tah končí zálohou', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([
        ...array_map(fn (int $i) => ReplyTurns::call("Kde\0 to je?", [], "call_nul_{$i}"), range(1, TurnRounds::LIMIT)),
        Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($a, $room);

    expect($model->prompts())->toHaveCount(TurnRounds::LIMIT)
        ->and($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff(Turns::all($a)[0], FallbackReason::ToolLimit->value, true)]);
});

it('pojistka kol u zákazníka: po 25 kolech jiných nástrojů se model už nevolá, zákazník dostane šablonu předání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([...otherCalls(TurnRounds::LIMIT), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($a, $room);
    $turn = Turns::all($a)[0];

    expect($model->prompts())->toHaveCount(TurnRounds::LIMIT)
        ->and($model->remaining())->toBe(1)
        ->and(LookupTool::$runs)->toHaveCount(TurnRounds::LIMIT)
        ->and(Turns::steps($a))->not->toContain('gate_decision:reject')
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, FallbackReason::ToolLimit->value, true)])
        ->and($turn->state)->toBe('done');
});

it('po dvaceti voláních bez odpovědi: zákazník dostane šablonu a řemeslník předání s důvodem, že odpověď nepadla', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    FakeModel::swap([...otherCalls(20), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff(Turns::all($a)[0], FallbackReason::NoCustomerReply->value, true)]);
});

it('odchozí zprávy odpověď odmítnou: tah neskončí jako odeslaný, model se nevolá, zákazník dostane šablonu a řemeslník předání', function () {
    RecordingOutbound::reset();
    RecordingOutbound::$rejectWith = 'limit';
    RecordingOutbound::$rejectOnly = CheckedReply::class;
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($a, $room);
    $turn = Turns::all($a)[0];

    expect($model->remaining())->toBe(1)
        ->and(RecordingOutbound::$sent)->toHaveCount(2)
        ->and(RecordingOutbound::$sent[0]['message']->content)->toBeInstanceOf(CheckedReply::class)
        ->and(RecordingOutbound::template(RecordingOutbound::$sent[1]['message']))->toBe(HandoffTemplate::NAME)
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, FallbackReason::NoCustomerReply->value, true)])
        ->and($turn->state)->toBe('done');
});

it('otázka na řemeslníka a vyčerpané pokusy: předání nepřibude, zákazník dostane šablonu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Kolik to bude stát?'], id: 'call_ask'),
        ReplyTurns::call('Bude to pět tisíc.'), ReplyTurns::checkFinds('pět tisíc'),
        ReplyTurns::call('Bude to levné.', [], 'call_second'), ReplyTurns::checkFinds('levné'),
        Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($a, $room);

    expect($model->remaining())->toBe(1)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('druhý nález končí tah: výsledek nese důvod a nevyzývá k dalšímu volání', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    FakeModel::swap([
        ReplyTurns::call('Dám vám 20 % slevu.'), ReplyTurns::checkFinds('20 % slevu'),
        ReplyTurns::call('Dám vám slevu.', [], 'call_second'), ReplyTurns::checkFinds('slevu'),
    ]);

    Turns::run($a, $room);
    $first = RecordingDecision::output('call_reply');
    $second = RecordingDecision::output('call_second');

    expect($first->endsTurn)->toBeFalse()
        ->and($first->text)->toContain('20 % slevu', 'zeptej řemeslníka', 'zavolej nástroj znovu')
        ->and($second->endsTurn)->toBeTrue()
        ->and($second->text)->toStartWith(ReplyCustomerTool::NO_ATTEMPTS)->toContain('slevu')->not->toContain('zavolej');
});

it('kontrola: otázka z tahu je v jejím podkladu, bez otázky tam není; nález, otázka a úspěšná odpověď bez spotřeby pokusu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $question = 'Kolik bude stát výměna baterie?';
    $model = FakeModel::swap([
        ReplyTurns::call('Zeptám se řemeslníka.'), ReplyTurns::checkFinds('Zeptám se řemeslníka'),
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => $question], id: 'call_ask'),
        ReplyTurns::call('Zeptám se řemeslníka.', [], 'call_second'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);
    [$before, $after] = ReplyTurns::checkCalls($model);

    expect(ReplyTurns::firstMessage($before))->not->toContain(ClaimCheck::TRADESMAN_QUESTION)
        ->and(ReplyTurns::firstMessage($after))->toContain('"kind":"tradesman_question"', $question)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Zeptám se řemeslníka.'])
        ->and(Turns::all($a)[0]->state)->toBe('done')
        ->and(Turns::handoffs($a))->toBe([]);
});

it('kontrola: otázka, na kterou tah odkázal, je v podkladu v podobě, jakou smí tah znát', function (bool $fromCustomerTurn) {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $question = 'Kolik bude stát výměna baterie?';
    FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => $question], id: 'call_first'), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    Turns::run($a, $room);
    $waiting = (string) CompanyContext::run($a->id, fn () => DB::table('proposals')->where('type', 'question')->value('id'));
    if (! $fromCustomerTurn) {
        // Otázka odjinud než z tahu zákazníka: text tah znát nesmí (zakladatel: „Text jen z tahů zákazníka“).
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $waiting)->update(['turn_id' => null]);
    }
    Rooms::sms($a, '+420777123456', 'Tak co, už něco víte?');
    $model = FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $waiting], id: 'call_wait'),
        ReplyTurns::call('Ještě čekám na řemeslníka.'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);
    $prompt = ReplyTurns::firstMessage(ReplyTurns::checkCalls($model)[0]);

    expect($prompt)->toContain('"kind":"tradesman_question"', $waiting);
    $fromCustomerTurn ? expect($prompt)->toContain($question) : expect($prompt)->not->toContain($question);
})->with(['otázka z tahu zákazníka' => [true], 'otázka odjinud' => [false]]);

it('kontrola: instrukce říká, že podklad dokládá jen, že se ptá, a nesvazuje tón ani doptávání', function () {
    $a = Companies::create('Hájek instalatérství');
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);

    Turns::run($a, ReplyTurns::room($a));
    $instructions = ReplyTurns::checkInstructions(ReplyTurns::checkCalls($model)[0]);

    expect($instructions)->toContain(
        'Vlastní další krok parťáka, který teprve udělá (že to řemeslníkovi předá, že se ho zeptá, že čas ověří, že zákazníkovi nabídne termín), oporu nepotřebuje: dělá ho parťák sám a systém to umí.',
        'Tvrzení tradesman_question dokládá jen, že se řemeslníka ptá: cenu, termín, slevu ani dostupnost nepodpírá, ani když v něm jsou.',
        'Na co se ptá, říká content.text nebo content.question; podle toho poznáš, ke které věci otázka je.',
        'Obsah bez nich, i prázdný, znamená, že otázka u řemeslníka je, jen její znění neznáš.',
        'Nehodnoť tón, styl, pozdrav, představení ani doptávání',
    );
});

it('kontrola: možnosti otázky v podkladu nejsou, jen její znění ve stejné podobě jako u čekajících otázek', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Můžu nabídnout čtvrtek?', 'options' => ['Ano, ve čtvrtek můžu a slevu dám', 'Ne, až v pátek']], id: 'call_ask'),
        ReplyTurns::call('Zeptám se řemeslníka.'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);
    $questions = array_values(array_filter(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]), fn (array $claim) => $claim['kind'] === ClaimCheck::TRADESMAN_QUESTION));

    expect($questions)->toHaveCount(1)
        ->and(array_keys($questions[0]['content']))->toEqualCanonicalizing(['id', 'created_at', 'text'])
        ->and($questions[0]['content']['text'])->toBe('Můžu nabídnout čtvrtek?')
        ->and(ReplyTurns::firstMessage(ReplyTurns::checkCalls($model)[0]))->not->toContain('slevu dám');
});

it('kontrola: poznámka od zákazníka v podkladu není, jeho věta se mezi tvrzení nedostane', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([
        Reply::withToolCall(NoteFromCustomerTool::NAME, ['text' => 'Slíbili jste mi slevu 20 %.', 'about_money' => true], id: 'call_note'),
        ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);

    expect(ReplyTurns::firstMessage(ReplyTurns::checkCalls($model)[0]))->not->toContain(ClaimCheck::TRADESMAN_QUESTION)->not->toContain('Slíbili jste');
});

it('kontrola: odkaz na čekající otázku nepřinese otázku jiného druhu ani větu z poznámky', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $question = 'Kolik bude stát výměna baterie?';
    FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => $question], id: 'call_first'), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    Turns::run($a, $room);
    $note = Proposals::id(Proposals::send($a, new RaiseProposal('question', RoomSubject::NAME, $room, ['kind' => 'customer_note', 'text' => 'Slíbili jste mi slevu 20 %.'], (string) Str::uuid7(), toolCallId: 'call_seed', about: About::card())));
    Rooms::sms($a, '+420777123456', 'Tak co, už něco víte?');
    $model = FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $note], id: 'call_wait'),
        ReplyTurns::call('Ještě čekám na řemeslníka.'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);
    $prompt = ReplyTurns::firstMessage(ReplyTurns::checkCalls($model)[0]);

    expect($prompt)->toContain('"kind":"tradesman_question"', $note)->not->toContain($question)->not->toContain('Slíbili jste');
});

it('kontrola: podržení se srážkou dá prázdný obsah, tah je hotový a předání nevznikne', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));
    GrantedAreas::install(false);
    $room = HoldTurns::room($scene);
    $model = FakeModel::swap([
        HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId)),
        ReplyTurns::call('Termín ještě potvrdí řemeslník.'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);

    expect(RecordingDecision::output('call_hold')->cards->pendingQuestion)->toBe('collision_resolution')
        ->and(ReplyTurns::firstMessage(ReplyTurns::checkCalls($model)[0]))->toContain('"kind":"tradesman_question","content":[]')
        ->and(Turns::all($scene->company)[0]->state)->toBe('done')
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('odmítnutá volání pokus nespotřebují: po dvou odpovědích v jedné odpovědi modelu má nález ještě další pokus', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $both = new Reply([
        new ToolCall('call_a', ReplyCustomerTool::NAME, '{"text":"Kde to je?","claims":[],"channel":null,"waiting_reply_stands":null}'),
        new ToolCall('call_b', ReplyCustomerTool::NAME, '{"text":"A kdy?","claims":[],"channel":null,"waiting_reply_stands":null}'),
    ], StopReason::ToolCall);
    $model = FakeModel::swap([
        $both,
        ReplyTurns::call('Přijedeme zítra.', [], 'call_first'), ReplyTurns::checkFinds('Přijedeme zítra'),
        ReplyTurns::call('Kde to je?', [], 'call_second'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);

    expect(RecordingDecision::output('call_first')->endsTurn)->toBeFalse()
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(2)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('chyba jiného nástroje pokus na odpověď nespotřebuje: po nálezu má Bára ještě další pokus', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    BlindFake::knows($gone = (string) Str::uuid7(), 'test chyby: otázka, která neexistuje; fake ji posílá schválně, aby nástroj selhal');
    $model = FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $gone], id: 'call_gone'),
        ReplyTurns::call('Přijedeme zítra.', [], 'call_first'), ReplyTurns::checkFinds('Přijedeme zítra'),
        ReplyTurns::call('Kde to je?', [], 'call_second'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);

    expect(RecordingDecision::output('call_gone')->isError)->toBeTrue()
        ->and(RecordingDecision::output('call_first')->endsTurn)->toBeFalse()
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(2)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?']);
});

it('kontrola: krok s druhem otázky, který registr nezná, podklad nedá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([
        Reply::withToolCall('lookup', [], id: 'call_lookup'),
        function () {
            DB::connection(Connections::OWNER)->table('assistant_turn_steps')->where('kind', 'tool_result')->update(['pending_question' => 'unknown_kind']);

            return ReplyTurns::call('Kde to je?');
        },
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, $room);

    expect(ReplyTurns::firstMessage(ReplyTurns::checkCalls($model)[0]))->not->toContain(ClaimCheck::TRADESMAN_QUESTION);
});

it('od pátého volání výsledek nástroje tlačí k odpovědi, ale nic nezakazuje: tah s osmi voláními doběhne odpovědí (#1189)', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([...otherCalls(8), ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);

    expect(ReplyTurns::results($model)[3][0])->not->toContain('Dokonči konverzaci')
        ->and(ReplyTurns::results($model)[4][0])->toContain('Dokonči konverzaci', 'Nástroje dál fungují a vrací všechna data')
        ->and($model->remaining())->toBe(0)
        ->and(LookupTool::$runs)->toHaveCount(8)
        ->and(Turns::steps($a))->not->toContain('gate_decision:reject')
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('šest a sedm volání nástrojů tah zákazníka neukončí: doběhne odpovědí bez předání', function (int $calls) {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([...otherCalls($calls), ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);

    expect($model->remaining())->toBe(0)
        ->and(LookupTool::$runs)->toHaveCount($calls)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?'])
        ->and(Turns::handoffs($a))->toBe([]);
})->with([6, 7]);
