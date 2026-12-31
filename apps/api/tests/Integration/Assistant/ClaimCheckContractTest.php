<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ScriptClock;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Risk\GrantedAreas;

/*
 * Kontrakt kontroly odpovědi (#854, zakladatel: „to je source of truth a vety remeslnika co taky“): kontrola
 * dostane text Báry se zástupnými místy, zvlášť tvrzení ověřená kódem s frázemi a zvlášť podklady od kódu.
 * Posuzuje jen, co Bára napsala sama; hodnoty za místy vidí kvůli rozporu se slovy řemeslníka. Co kontrola
 * posoudí, je tu fake (měří se proti skutečnému modelu); testy hlídají, co dostane a jak tah po nálezu nebo
 * po chybě kontraktu pokračuje. Formální neúspěch (chyba kontraktu, rada k tvrzení) a nález mají každý vlastní strop
 * (#1716): formální 3, nálezy 2, takže tah má nejvýš 4 neúspěšná volání odpovědi a 2 kontrolní volání. Volné časy jsou z kalendáře `Appointments`, „teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

const CONTRACT_TUESDAY = 'v úterý 10. listopadu v 8:00';

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ScriptClock::pin(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    // Konzumenti začínají od chvíle, kdy poprvé běží: tady si založí kurzor.
    app(EventConsumers::class)->run();
});

afterEach(fn () => Turns::repairInserts());

/** @return list<string|null> druh neúspěchu u výsledků `reply_customer` v pořadí tahu (#1716); `null` = bez chyby */
function contractFailures(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_name', ReplyCustomerTool::NAME)
        ->orderBy('created_at')->orderBy('seq')->pluck('failure')->all());
}

/** Tvrzení `slot` na první volný čas ze scénáře (úterý 10. 11. v 8:00). */
function contractSlot(Appointments $scene): array
{
    $slots = app(Script::class)->for($scene->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-09 10:00'))->slots;

    return ['kind' => 'slot', 'slot_id' => $slots[0]->id];
}

it('kontrola dostane text Báry se zástupným místem, tvrzení s frází zvlášť a podklady zvlášť; složený čas v jejím textu není', function () {
    $scene = $this->scene;
    $room = HoldTurns::room($scene);
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $model = FakeModel::swap([ReplyTurns::call('Můžu vám nabídnout {claim:1}.', [contractSlot($scene)]), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);
    $input = ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0]);

    expect(array_keys($input))->toEqualCanonicalizing(['reply', 'claims', 'facts', 'customer_said', 'assistant_said'])
        ->and($input['reply'])->toBe('Můžu vám nabídnout {claim:1}.')
        ->and($input['claims'])->toHaveCount(1)
        ->and($input['claims'][0])->toMatchArray(['kind' => 'slot', 'phrase' => CONTRACT_TUESDAY])
        ->and($input['facts'])->toBe([])
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Můžu vám nabídnout '.CONTRACT_TUESDAY.'.']);
});

it('vymyšlený čas vedle platného tvrzení: kontrola ho vidí jako slova Báry, nález odpověď zastaví a opravená odejde jen s časem z tvrzení', function () {
    $scene = $this->scene;
    $room = HoldTurns::room($scene);
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $model = FakeModel::swap([
        ReplyTurns::call('Můžu {claim:1} nebo ve 14:00.', [contractSlot($scene)]), ReplyTurns::checkFinds('ve 14:00'),
        ReplyTurns::call('Můžu {claim:1}.', [contractSlot($scene)], 'call_second'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);
    [$first, $second] = ReplyTurns::checkCalls($model);

    expect(ReplyTurns::checkInput($first)['reply'])->toBe('Můžu {claim:1} nebo ve 14:00.')
        ->and(ReplyTurns::checkInput($first)['claims'][0]['phrase'])->toBe(CONTRACT_TUESDAY)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith('Odpověď neodešla, tohle v ní nemá oporu: „ve 14:00“: nemá oporu.')->toContain('tvrzení nepotřebuješ')
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::checkInput($second)['reply'])->toBe('Můžu {claim:1}.')
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Můžu '.CONTRACT_TUESDAY.'.'])
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('navazující tah: slova řemeslníka jsou podklad vedle hodnot z tvrzení, čas za {claim:1} kontrola vidí a „v úterý nemůžu“ zastaví odpověď', function () {
    $scene = $this->scene;
    $company = $scene->company;
    $room = FollowUpTurns::room($company, '777123456');
    FollowUpTurns::close($scene, FollowUpTurns::handoff($company, $room), 'V úterý nemůžu.');
    $before = FollowUpTurns::outbound($company, $room);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [
        ReplyTurns::call('Můžu vám nabídnout {claim:1}.', [contractSlot($scene)]), ReplyTurns::checkFinds('v úterý nemůžu, doptej se ho'),
        Reply::withText('Zeptám se ho.'),
    ]);
    $input = ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0]);

    expect($input['reply'])->toBe('Můžu vám nabídnout {claim:1}.')
        ->and($input['claims'][0])->toMatchArray(['kind' => 'slot', 'phrase' => CONTRACT_TUESDAY])
        // Vedle jeho slov dostane kontrola, komu odpověď jde.
        ->and(array_column($input['facts'], 'kind'))->toBe([ClaimCheck::TRADESMAN_WORDS, ClaimCheck::RECIPIENT])
        ->and($input['facts'][0]['content']['said'])->toBe('V úterý nemůžu.')
        ->and(ReplyTurns::results($model)[0][0])->toContain('doptej se ho')
        ->and(FollowUpTurns::outbound($company, $room))->toBe($before)
        ->and(FollowUpTurns::cards($company))->toBe([]);
});

it('chyba kontraktu poslední pokus nespotřebuje: po nálezu a nepoužitém tvrzení ještě odejde otázka zákazníkovi bez tvrzení', function () {
    $scene = $this->scene;
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    $model = FakeModel::swap([
        ReplyTurns::call('Hodí se vám v úterý v 10?'), ReplyTurns::checkFinds('v úterý v 10'),
        ReplyTurns::call('V kolik se vám hodí?', [contractSlot($scene)], 'call_second'),
        ReplyTurns::call('V kolik se vám hodí?', [], 'call_third'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);
    $results = ReplyTurns::results($model);

    expect($results[0][0])->toContain('nemá oporu: „v úterý v 10“', 'na otázku zákazníkovi tvrzení nepotřebuješ')
        ->and($results[1][0])->toContain('Tvrzení 1 není v textu použité')
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(2)
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['V kolik se vám hodí?'])
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('tvrzení bez opory je chyba kontraktu: po nálezu pokus nespotřebuje a otázka zákazníkovi bez tvrzení ještě odejde', function () {
    $scene = $this->scene;
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    $model = FakeModel::swap([
        ReplyTurns::call('Hodí se vám v úterý v 10?'), ReplyTurns::checkFinds('v úterý v 10'),
        ReplyTurns::call('Jak jsme psali, přijedeme.', [['kind' => 'info', 'topic_id' => 'neexistuje']], 'call_second'),
        ReplyTurns::call('V kolik se vám hodí?', [], 'call_third'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);
    $results = ReplyTurns::results($model);

    expect($results[1][0])->toContain('Tvrzení 1 nemá oporu, nic neodešlo')
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(2)
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['V kolik se vám hodí?']);
});

it('tři chyby kontraktu tah ukončí: kontrola neběží, model se už nevolá, zákazník dostane šablonu', function () {
    $scene = $this->scene;
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    $unused = fn (string $id) => ReplyTurns::call('V kolik se vám hodí?', [contractSlot($scene)], $id);
    $model = FakeModel::swap([$unused('call_first'), $unused('call_second'), $unused('call_third'), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($scene->company, $room);

    expect($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($scene->company))->toHaveCount(1);
});

it('formální chyba a pak platná odpověď: odejde', function () {
    $scene = $this->scene;
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    $model = FakeModel::swap([
        ReplyTurns::call('V kolik se vám hodí?', [contractSlot($scene)]),
        ReplyTurns::call('V kolik se vám hodí?', [], 'call_second'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);

    expect(ReplyTurns::results($model)[0][0])->toContain('Tvrzení 1 není v textu použité')
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['V kolik se vám hodí?'])
        ->and(contractFailures($scene))->toBe(['formal', null]);
});

it('formální chyba pokus na nález nespotřebuje: po ní a jednom nálezu platná odpověď odejde (dřív záložní věta, #1716)', function () {
    $scene = $this->scene;
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    $model = FakeModel::swap([
        ReplyTurns::call('V kolik se vám hodí?', [contractSlot($scene)]),
        ReplyTurns::call('Hodí se vám v úterý v 10?', [], 'call_second'), ReplyTurns::checkFinds('v úterý v 10'),
        ReplyTurns::call('V kolik se vám hodí?', [], 'call_third'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);

    expect(ReplyTurns::results($model)[1][0])->toContain('nemá oporu: „v úterý v 10“')
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(2)
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['V kolik se vám hodí?'])
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(contractFailures($scene))->toBe(['formal', 'finding', null]);
});

it('rada k tvrzení je formální neúspěch: po radě a jednom nálezu platná odpověď odejde (#1716)', function () {
    $scene = $this->scene;
    $room = HoldTurns::room($scene);
    GrantedAreas::install(true);
    $model = FakeModel::swap([
        ReplyTurns::call('Počítáme s vámi {claim:1}.', [['kind' => 'appointment', 'appointment_id' => 'nesmysl']]),
        ReplyTurns::call('Hodí se vám v úterý v 10?', [], 'call_second'), ReplyTurns::checkFinds('v úterý v 10'),
        ReplyTurns::call('Na který termín se ptáte?', [], 'call_third'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);

    expect(ReplyTurns::results($model)[0][0])->toContain(AppointmentClaim::UNKNOWN)
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Na který termín se ptáte?'])
        ->and(contractFailures($scene))->toBe(['formal', 'finding', null]);
});

it('dva nálezy kontroly: záloha jako dřív, model se už nevolá', function () {
    $scene = $this->scene;
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    $model = FakeModel::swap([
        ReplyTurns::call('Hodí se vám v úterý v 10?'), ReplyTurns::checkFinds('v úterý v 10'),
        ReplyTurns::call('Hodí se vám ve středu v 10?', [], 'call_second'), ReplyTurns::checkFinds('ve středu v 10'),
        Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($scene->company, $room);

    expect($model->remaining())->toBe(1)
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($scene->company))->toHaveCount(1);
});

it('horní mez tahu: nejvýš 4 neúspěšná volání odpovědi a 2 kontrolní volání, pak záloha a model se už nevolá (#1716)', function () {
    $scene = $this->scene;
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    $unused = fn (string $id) => ReplyTurns::call('V kolik se vám hodí?', [contractSlot($scene)], $id);
    $model = FakeModel::swap([
        $unused('call_first'), $unused('call_second'),
        ReplyTurns::call('Hodí se vám v úterý v 10?', [], 'call_third'), ReplyTurns::checkFinds('v úterý v 10'),
        ReplyTurns::call('Hodí se vám ve středu v 10?', [], 'call_fourth'), ReplyTurns::checkFinds('ve středu v 10'),
        $unused('call_fifth'), Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($scene->company, $room);

    expect($model->remaining())->toBe(2)
        ->and(count($model->prompts()))->toBe(6)
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(2)
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(contractFailures($scene))->toBe(['formal', 'formal', 'finding', 'finding']);
});

it('obnovený tah po pádu počítá z uloženého druhu: formální chyba a nález se přehrají a platná odpověď odejde jako bez pádu (#1716)', function () {
    $scene = $this->scene;
    $room = HoldTurns::room($scene);
    GrantedAreas::install(false);
    $model = FakeModel::swap([
        ReplyTurns::call('V kolik se vám hodí?', [contractSlot($scene)]),
        ReplyTurns::call('Hodí se vám v úterý v 10?', [], 'call_second'), ReplyTurns::checkFinds('v úterý v 10'),
        fn () => throw ModelFailed::because('Výpadek poskytovatele.'),
    ]);

    expect(fn () => Turns::run($scene->company, $room))->toThrow(TurnFailed::class);
    $model->push(ReplyTurns::call('V kolik se vám hodí?', [], 'call_third'), ReplyTurns::checkPasses());
    Turns::run($scene->company, $room);

    expect(ReplyTurns::checkCalls($model))->toHaveCount(2)
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['V kolik se vám hodí?'])
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(contractFailures($scene))->toBe(['formal', 'finding', null]);
});

it('otázka řemeslníkovi a poznámka z tahu jsou ve facts, ne mezi tvrzeními: otázka se zněním, poznámka bez slov zákazníka', function () {
    $scene = $this->scene;
    $room = HoldTurns::room($scene);
    $question = 'Kolik bude stát výměna baterie?';
    $model = FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => $question], id: 'call_ask'),
        Reply::withToolCall(NoteFromCustomerTool::NAME, ['text' => 'Zvonit dvakrát.', 'about_money' => false], id: 'call_note'),
        ReplyTurns::call('Zeptám se na to řemeslníka a ozvu se vám.'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);
    $input = ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0]);

    expect($input['claims'])->toBe([])
        ->and(array_column($input['facts'], 'kind'))->toBe([ClaimCheck::TRADESMAN_QUESTION, ClaimCheck::TOOL_RESULT])
        ->and($input['facts'][0]['content']['text'])->toBe($question)
        ->and($input['facts'][1]['content'])->toBe(['tool' => NoteFromCustomerTool::NAME, 'result' => NoteFromCustomerTool::NOTED])
        ->and(ReplyTurns::firstMessage(ReplyTurns::checkCalls($model)[0]))->not->toContain('Zvonit dvakrát')
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Zeptám se na to řemeslníka a ozvu se vám.']);
});
