<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Assistant\Tools\ReadReceipt\ReadReceiptTool;
use App\Domain\Assistant\Tools\ReadReceipt\ReceiptOutcomeText;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Otevřené zakázky ve výsledku `read_receipt` nesou i jméno zákazníka (#1676, rodič #65): řemeslník řekne zakázku
 * jménem zákazníka, které v názvu zakázky není, a Bára ji pozná z výsledku. Přiřazení dělá model (ADR 0041), kód
 * jen nese jméno. Test hlídá tvar výsledku (každá zakázka nese `customer_name`, jen zakázky firmy) a že se bez
 * jednoznačné zakázky nic nezapíše; „kdy se zeptat“ rozhoduje model (měří eval), v testu to hraje odvozený fake, který
 * z paměti nástrojů vybere zakázky podle `customer_name` a zapíše, jen když sedí právě jedna.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | nejasná zakázka, řemeslník řekne zákaznici, která má jednu otevřenou zakázku (jméno v názvu není) | `clarify_cost` s její zakázkou, bez doptání |
 * | zákaznice má víc otevřených zakázek | výsledek nese obě se stejným jménem; bez jednoznačné zakázky se nic nezapíše |
 * | jméno neodpovídá žádné otevřené zakázce | výsledek ho nenese u žádné zakázky; nic se nezapíše |
 * | cizí firma | její zakázky ani zákazníci ve výsledku nejsou |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;

    // Zákazník se jménem a otevřenou zakázkou, v jejímž názvu jméno není.
    $this->customer = function (string $name, string $phone, string $title, $company = null): string {
        $company ??= $this->scene->company;
        $person = People::create($company, $name, $phone);

        return Jobs::create($company, $person, $title);
    };

    // Účtenka s nejasnou zakázkou: Bára dostane `cost_id` a otevřené zakázky.
    $this->unclearReceipt = function (): void {
        $file = $this->turns->png('nejasna-'.uniqid());
        ToolMemories::say($this->scene, 'Tady je účtenka.', ReceiptTurns::call($file), $this->turns->receipt(['total' => 248690, 'job' => 'unclear']));
        TimeTravel::to($this, '2026-11-23 10:04');
    };

    // Zakázky z výsledku `read_receipt` v bloku paměti.
    $this->offered = fn (Prompt $prompt): array => json_decode(
        explode(trim(sprintf(ReceiptOutcomeText::OPEN_JOBS, '')), ToolMemories::remembered($prompt, ReadReceiptTool::NAME)['result'])[1] ?? '[]', true, flags: JSON_THROW_ON_ERROR,
    );

    // Odvozený fake: zakázky zákazníka `$name` z výsledku; právě jedna se zapíše, jinak se Bára zeptá.
    $this->assignTo = fn (string $name): Closure => function (Prompt $prompt) use ($name): Reply {
        $matching = array_values(array_filter(($this->offered)($prompt), fn (array $job) => ($job['customer_name'] ?? null) === $name));
        preg_match('~cost_id ([0-9a-f-]{36})~', ToolMemories::remembered($prompt, ReadReceiptTool::NAME)['result'], $cost);

        return count($matching) === 1
            ? Reply::withToolCall(ClarifyCostTool::NAME, [
                'cost_id' => $cost[1] ?? 'nevim', 'supplier' => null, 'purchased_on' => null, 'total' => null,
                'currency' => null, 'job_id' => $matching[0]['id'], 'overhead' => false,
            ])
            : Reply::withText('Ke které zakázce to patří?');
    };

    $this->row = fn (): array => (array) CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->first(['total', 'job_id', 'unclear_fields']));
});

afterEach(fn () => Turns::repairInserts());

it('řemeslník řekne zákaznici s jednou otevřenou zakázkou, jejíž jméno v názvu není: zakázka se přiřadí bez doptání', function () {
    $job = ($this->customer)('Kratochvílová', '608111222', 'Rekonstrukce bytu Vinohrady');
    ($this->unclearReceipt)();

    $model = ToolMemories::say($this->scene, 'To je na Kratochvílovou.', ($this->assignTo)('Kratochvílová'));

    expect(ReplyTurns::results($model)[0][0])->toStartWith('Náklad je upřesněný.')
        ->and(($this->row)()['job_id'])->toBe($job)
        ->and(json_decode(($this->row)()['unclear_fields'], true))->not->toContain('job');
});

it('zákaznice má víc otevřených zakázek: výsledek nese obě se jménem a bez jednoznačné zakázky se nic nezapíše', function () {
    $first = ($this->customer)('Kratochvílová', '608111222', 'Rekonstrukce bytu Vinohrady');
    $second = Jobs::create($this->scene->company, (string) CompanyContext::run($this->scene->company->id, fn () => DB::table('jobs')->where('id', $first)->value('customer_person_id')), 'Zahradní domek');
    ($this->unclearReceipt)();

    $model = ToolMemories::say($this->scene, 'To je na Kratochvílovou.', ($this->assignTo)('Kratochvílová'));
    $named = array_column(array_filter(($this->offered)($model->prompts()[0]), fn (array $job) => $job['customer_name'] === 'Kratochvílová'), 'id');

    expect($named)->toEqualCanonicalizing([$first, $second])
        ->and(ReplyTurns::results($model))->toBe([])
        ->and(($this->row)()['job_id'])->toBeNull();
});

it('jméno neodpovídá žádné otevřené zakázce: výsledek ho u žádné zakázky nenese a nic se nezapíše', function () {
    ($this->customer)('Kratochvílová', '608111222', 'Rekonstrukce bytu Vinohrady');
    ($this->unclearReceipt)();

    $model = ToolMemories::say($this->scene, 'To je na Dvořákovou.', ($this->assignTo)('Dvořáková'));

    expect(array_column(($this->offered)($model->prompts()[0]), 'customer_name'))->toContain('Kratochvílová')->not->toContain('Dvořáková')
        ->and(ReplyTurns::results($model))->toBe([])
        ->and(($this->row)()['job_id'])->toBeNull();
});

it('cizí firma: její zakázky ani zákazníci ve výsledku nejsou, vlastní nesou jméno', function () {
    $own = ($this->customer)('Kratochvílová', '608111222', 'Rekonstrukce bytu Vinohrady');
    $other = Companies::create('Cizí firma');
    $foreign = ($this->customer)('Zahradník', '608333444', 'Plot u domu', $other);
    ($this->unclearReceipt)();

    $model = ToolMemories::say($this->scene, 'To je na Zahradníka.', ($this->assignTo)('Zahradník'));
    $offered = ($this->offered)($model->prompts()[0]);

    expect(array_column($offered, 'id'))->toContain($own)->not->toContain($foreign)
        ->and(array_column($offered, 'customer_name'))->toContain('Kratochvílová')->not->toContain('Zahradník')
        ->and(($this->row)()['job_id'])->toBeNull();
});
