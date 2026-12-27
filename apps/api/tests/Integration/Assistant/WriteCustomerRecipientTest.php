<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalEntries;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Komu jde zpráva `write_customer` z rozhovoru s řemeslníkem (#631, #1996, #777; přeneseno z testů smazaného
 * `draft_customer_message`, #2064 D1) přes šev tahu s falešným modelem. Příjemce je vždy z databáze firmy tahu
 * (`CustomerRecipient`); karta ukáže jméno i kontakt, ať řemeslník rozezná stejná jména (review #2172 S2). Dohoda
 * o zprávách „zeptej se“, takže zpráva čeká na kartě. Zákazník bez jména: `WriteCustomerUnnamedTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | člověk jiné firmy jménem i id | nikdo (`NOBODY`), nic nevznikne nikde |
 * | parťák za jiného člena firmy | karta v jeho rozhovoru, schvaluje on |
 * | část jména s jedinou shodou, dvě stejná jména | kandidáti; s `person_id` karta správnému, s jeho kontaktem |
 * | telefon ve jméně | karta rovnou |
 * | Jana a Petra Nováková | karta ukáže jméno i číslo |
 * | #777 výsledek karty, kterou vyřídil kolega | Bára ho řekne jménem kolegy a zákazníka, jednou a jen vlastníkovi |
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    WriteCustomerScene::asks($this->scene);
    WriteCustomerScene::drain();
});

const WCR_TEXT = 'Pan Hájek dnes přijde asi o hodinu později.';

/**
 * Jana Nováková, která firmě napsala a představení má za sebou; vrátí její ID a místnost.
 *
 * @return array{person: string, room: string}
 */
function wcrNovakova(Appointments $scene, string $phone = '+420777555444', string $name = 'Jana Nováková'): array
{
    $found = WriteCustomerScene::introduced($scene, $name, $phone, 'Kdy dorazíte?');
    WriteCustomerScene::drain();

    return $found;
}

/**
 * Řemeslník napíše pokyn a Bára zavolá `write_customer` s argumenty `$input` (nebo odvozenými z promptu), pak odpoví;
 * `$checked` = kontrola proběhne a projde.
 *
 * @param  list<array<string, mixed>|Closure(Prompt): array<string, mixed>>  $calls
 */
function wcrTurn(Appointments $scene, array $calls = [['name' => 'Jana Nováková']], bool $checked = true): FakeModel
{
    $replies = array_map(fn (array|Closure $input, int $n) => fn (Prompt $prompt) => WriteCustomerScene::write($scene, ['text' => WCR_TEXT, ...($input instanceof Closure ? $input($prompt) : $input)], "call_{$n}")(), $calls, array_keys($calls));
    $model = TradesmanTurns::ask($scene, 'Napiš Novákové, že přijdu později.', [...$replies, ...($checked ? [ReplyTurns::checkPasses()] : []), Reply::withText('Mám to nachystané.')]);
    WriteCustomerScene::drain();

    return $model;
}

/** Karty schválení firmy scény. @return list<array<string, mixed>> */
function wcrCards(Appointments $scene): array
{
    return array_values(array_filter(WriteCustomerScene::cards($scene), fn (array $card) => $card['type'] === 'approval'));
}

it('izolace firem: člověk z jiné firmy dopadne jako neexistující, jménem i ID, a nic nevznikne', function () {
    $other = Appointments::scene(Companies::create('Novák instalace'), '602333444');
    $foreign = wcrNovakova($other);
    BlindFake::knows($foreign['person'], 'schválně poslaný člověk jiné firmy: test hlídá, že ho firma tahu nenajde');

    $byId = wcrTurn($this->scene, [['name' => 'Jana Nováková', 'person_id' => $foreign['person']]], checked: false);
    $byName = wcrTurn($this->scene, checked: false);

    expect(ReplyTurns::results($byId)[0][0])->toStartWith(PersonTargets::NOBODY)
        ->and(ReplyTurns::results($byName)[0][0])->toStartWith(PersonTargets::NOBODY)
        ->and(wcrCards($this->scene))->toBe([])
        ->and(wcrCards($other))->toBe([]);
});

it('parťák za jiného člena firmy: karta je v jeho rozhovoru, ne u kolegy, a schvaluje ji on', function () {
    wcrNovakova($this->scene);
    $colleague = Companies::user();
    Companies::addMember($this->scene->company, $colleague);
    $scene = new Appointments($this->scene->company, $colleague->id, $this->scene->customerId, $this->scene->jobId);
    $kinds = fn (Appointments $of) => array_values(array_diff(array_column(TradesmanTurns::entries($of), 0), ['step_ref']));

    wcrTurn($scene);
    Proposals::answer($scene->company, $colleague->id, (string) wcrCards($scene)[0]['id'], ['decision' => 'approve']);
    WriteCustomerScene::drain();

    expect($kinds($scene))->toBe(['text_user', 'text_assistant', 'proposal_ref', 'proposal_outcome'])
        ->and($kinds($this->scene))->toBe([])
        ->and(WriteCustomerScene::sent($scene)[0]->approved_by)->toBe($colleague->id);
});

it('kandidáti: jedna shoda podle části jména i dvě stejná jména nejsou jistota; s person_id karta správnému a s jeho kontaktem', function (string $name, string $pick, string $label) {
    $first = wcrNovakova($this->scene);
    // U části jména má druhý jiné jméno, takže shoda je jediná.
    $second = wcrNovakova($this->scene, '+420602555666', $name === 'Nováková' ? 'Petr Dvořák' : 'Jana Nováková');
    $chosen = ['777' => $first, '602' => $second][$pick];

    $model = wcrTurn($this->scene, [['name' => $name], fn (Prompt $prompt) => ['name' => $name, 'person_id' => WriteCustomerScene::candidate($prompt, $pick)]]);
    $results = ReplyTurns::results($model);
    $cards = wcrCards($this->scene);

    expect($results[0][0])->toContain($chosen['person'])->toContain(TradesmanWriting::AFTER_CANDIDATES)
        ->and($results[1][0])->toStartWith(CustomerCard::PENDING)
        ->and(array_column($cards, 'subject_id'))->toBe([$chosen['room']])
        ->and(WriteCustomerScene::cardText($cards[0]))->toBe("Komu: {$label}. Napsala bych takhle. Můžu to poslat?".WriteCustomerScene::ASKED);
})->with([
    'část jména s jedinou shodou' => ['Nováková', '777', 'Jana Nováková, +420 777 555 444'],
    'dvě Jany Novákové' => ['Jana Nováková', '602', 'Jana Nováková, +420 602 555 666'],
]);

it('telefon ve jméně určí člověka jistě a karta vznikne rovnou', function () {
    $target = wcrNovakova($this->scene);

    wcrTurn($this->scene, [['name' => '+420777555444']]);

    expect(array_column(wcrCards($this->scene), 'subject_id'))->toBe([$target['room']]);
});

it('Janu a Petru Novákovou řemeslník na kartě rozezná', function () {
    wcrNovakova($this->scene);
    $petra = wcrNovakova($this->scene, '+420602555666', 'Petra Nováková');
    BlindFake::knows($petra['person'], 'člověk z přípravy testu; Bára ho má z hledání nebo z kandidátů, test hlídá jen hlavičku karty');

    wcrTurn($this->scene, [['name' => 'Petra Nováková', 'person_id' => $petra['person']]]);

    expect(WriteCustomerScene::cardText(wcrCards($this->scene)[0]))->toStartWith('Komu: Petra Nováková, +420 602 555 666.');
});

/** Zákazník přestane být k zastižení: místnost bez zpráv a bez kontaktu. @param array{person: string, room: string} $target */
function wcrUnreachable(array $target): void
{
    DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', $target['room'])->delete();
    People::unreachable($target['person']);
}

it('#777 Bára řekne výsledek jménem kolegy a zákazníka, jednou a jen vlastníkovi', function (string $decision, bool $unreachable, SettlementOutcome $outcome, string $text) {
    $scene = $this->scene;
    $company = $scene->company;
    $colleague = Proposals::namedTradesman($company, 'Petr');
    $other = Companies::create('Jiná firma');
    $stranger = Proposals::tradesman($other);
    $target = wcrNovakova($scene);
    wcrTurn($scene);
    DB::connection(Connections::OWNER)->table('persons')->where('id', $target['person'])->update(['short_name' => 'Nováková', 'initial' => 'N', 'name_forms' => json_encode(['genitive' => 'Novákové', 'dative' => 'Novákové', 'accusative' => 'Novákovou', 'instrumental' => 'Novákovou'])]);
    $card = (string) wcrCards($scene)[0]['id'];
    $before = TradesmanTurns::entries($scene);

    expect(fn () => Proposals::answer($other, $stranger, $card, ['decision' => $decision]))->toThrow(ModelNotFoundException::class);
    $unreachable ? wcrUnreachable($target) : null;

    expect(Proposals::answer($company, $colleague, $card, ['decision' => $decision])->ok())->toBeTrue();
    WriteCustomerScene::drain();
    CompanyContext::run($company->id, function () use ($card) {
        $row = DB::table('domain_events')->where('type', 'proposal.settled')->where('aggregate_id', $card)->first();
        app(ProposalEntries::class)->handle(StoredEvent::fromRow($row, app(EventTypes::class)));
    });
    WriteCustomerScene::drain();

    expect(Proposals::load($company, $card)->outcome)->toBe($outcome)
        ->and(TradesmanTurns::entries($scene))->toEqual([...$before, ['text_assistant', ['text' => $text]]])
        ->and(Conversations::visible($company, $colleague))->toBe(0)
        ->and(Conversations::visible($other, $stranger))->toBe(0)
        ->and(count(WriteCustomerScene::sent($scene)))->toBe($outcome === SettlementOutcome::Approved ? 1 : 0);
})->with([
    'schváleno' => ['approve', false, SettlementOutcome::Approved, 'Odpověď pro Novákovou má Petr schválenou.'],
    'odeslání selhalo' => ['approve', true, SettlementOutcome::Failed, 'Odpověď pro Novákovou má Petr schválenou, ale odeslat se ji nepovedlo.'],
    'zamítnuto' => ['decline', false, SettlementOutcome::Declined, 'Odpověď pro Novákovou má Petr zamítnutou.'],
]);

it('#777 bez 4. pádu jména a bez jména člena věta nic neskloňuje ani neurčuje rod', function () {
    $colleague = Proposals::namedTradesman($this->scene->company, null);
    $target = wcrNovakova($this->scene);
    wcrTurn($this->scene);
    $card = (string) wcrCards($this->scene)[0]['id'];
    wcrUnreachable($target);

    expect(Proposals::answer($this->scene->company, $colleague, $card, ['decision' => 'approve'])->ok())->toBeTrue();
    WriteCustomerScene::drain();

    expect(array_last(TradesmanTurns::entries($this->scene)))->toEqual(['text_assistant', ['text' => 'Odpověď pro zákazníka (Jana Nováková) má někdo z firmy schválenou, ale odeslat se ji nepovedlo.']]);
});
