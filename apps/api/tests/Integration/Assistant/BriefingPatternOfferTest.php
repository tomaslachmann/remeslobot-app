<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Context\Dossier\Observations\CardResults\CardResults;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\ProposeRule\Learning\LearningOffer;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Types\Question\Contents\Learning\LearningContent;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Rules;

/*
 * Porada: návrh dohody z opakování (#265, náhrada zametače; ADR 0044 smyčka učení, rozhodnutí zakladatele 18. 11. 2026
 * „vzory večer, nejvýš jednu věc za poradu“). Šev 3 s fake modelem nad večerní poradou: celá cesta postřeh → karta → dohoda.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | řemeslník třikrát přijal návrh stejného druhu, večerní porada | ve složce firmy tři řádky `card_results` s odkazem na kartu |
 * | model z nich nabídne `propose_rule` s důkazem (odkazy z řádků, `pattern`) | karta `learning` v rozhovoru vlastníka, žádná dohoda, zákazníkovi nic |
 * | řemeslník vybere rozsah | dohoda na něm, původ `proposal`, odkaz na kartu, potvrdil on |
 *
 * Že si model opakování všimne a nabídne nejvýš jednu věc, říká pokyn porady; jeho kvalitu měří eval (TODO(#746),
 * případ v komentáři #265). Ověření důkazu a nejmenší počet testuje LearningProposalTest (#1214). „Teď“ je pondělí
 * 9. 11. 2026 18:00, čas večerní porady.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 18:00'));
    Proposals::registerTestModules();
    // Tahy, které vyřízení karet spustí, tu neběží: test pouští jen poradu.
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
    $this->scene = Appointments::scene();
    $this->room = Dossiers::room($this->scene->company, $this->scene->customerId);
});

afterEach(fn () => Turns::repairInserts());

/** Večerní porada firmy, jak ji založí plánovač a pustí job. */
function runEveningBriefing(Company $company): void
{
    [$evening] = array_values(array_filter(
        CompanyContext::run($company->id, fn () => app(Briefings::class)->forToday(now()->toImmutable())),
        fn ($record) => str_starts_with($record->sourceRef, 'briefing:evening:'),
    ));
    CompanyActions::run($company, $evening);
    app(AssistantTurns::class)->run($company->id, CueSubject::COMPANY, $company->id, AssistantMode::Watcher);
}

/**
 * Odkazy z postřehu „jak člověk vyřídil kartu“ ve složce, kterou model v poradě dostal.
 *
 * @return list<string>
 */
function briefingCardResultRefs(Prompt $prompt): array
{
    foreach (explode("\n", $prompt->system) as $line) {
        $data = json_decode($line, true);
        if (is_array($data) && isset($data['observations'])) {
            return array_column($data['observations'][CardResults::NAME] ?? [], 'ref');
        }
    }

    return [];
}

it('po třech přijetích stejného druhu večerní porada nabídne dohodu kartou learning; po volbě rozsahu vznikne dohoda', function () {
    $approvals = array_map(fn () => Proposals::approval($this->scene->company, $this->room), range(1, 3));
    Turns::drainEvents();
    foreach ($approvals as $approval) {
        Proposals::answer($this->scene->company, $this->scene->workerId, $approval, ['decision' => 'approve']);
    }
    Turns::drainEvents();
    $sentence = 'Schválené odpovědi zákazníkům posílej rovnou.';
    $model = FakeModel::swap([
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Dnes je všechno vyřízené.'], id: 'call_closing'),
        // Bára se opře o řádky postřehů, které ve složce opravdu dostala.
        fn (Prompt $prompt) => Reply::withToolCall(ProposeRuleTool::NAME, [
            'kind' => 'free', 'sentence' => $sentence, 'about_price_or_discount' => false, 'basis' => 'pattern',
            'evidence' => briefingCardResultRefs($prompt), 'change' => 'Všimla jsem si, že odpovědi pokaždé schválíš beze změny.',
            'scopes' => [['scope' => 'company'], ['scope' => 'person', 'scope_id' => $this->scene->customerId]],
        ], id: 'call_offer'),
        Reply::withText('Hotovo.'),
    ]);

    runEveningBriefing($this->scene->company);

    $refs = briefingCardResultRefs($model->prompts()[0]);
    [$offered, $error] = ReplyTurns::results($model)[1];
    $cards = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->>'kind' = ?", [LearningContent::NAME])->get()->all());
    expect($refs)->toEqualCanonicalizing(array_map(fn (string $id) => "proposals/{$id}", $approvals))
        ->and([explode("\n\nV tomto tahu", $offered)[0], $error])->toBe([LearningOffer::ASKED, false])
        ->and($cards)->toHaveCount(1)
        ->and([$cards[0]->subject_type, $cards[0]->subject_id, $cards[0]->status])->toBe(['conversation', $this->scene->workerId, 'pending'])
        ->and(json_decode($cards[0]->payload, true)['evidence'])->toEqualCanonicalizing($refs)
        ->and(Rules::count($this->scene->company))->toBe(0)
        ->and(RecordingOutbound::$sent)->toBe([]);

    Proposals::answer($this->scene->company, $this->scene->workerId, $cards[0]->id, ['option' => 'company']);
    Turns::drainEvents();
    $rule = CompanyContext::run($this->scene->company->id, fn () => (array) DB::table('rule_versions')->sole());

    expect($rule)->toMatchArray([
        'kind' => 'free', 'scope_type' => 'company', 'canonical_sentence' => $sentence,
        'origin' => 'proposal', 'origin_ref' => $cards[0]->id, 'confirmed_by' => $this->scene->workerId,
    ]);
});
