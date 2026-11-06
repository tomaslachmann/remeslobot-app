<?php

use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\Actions\UpdateStepResult;
use App\Domain\Steps\StepKind;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;

/*
 * Stav kroku v deníku (#36, „Jeden krok se stavem“): deník je stopa, doplnit jde jen stav
 * a odkaz na zprávu, přepsat nic jiného; krok cizí firmy neexistuje (404).
 */

function stepOf(object $company): string
{
    return (string) CompanyActions::run($company, new RecordStep(StepKind::Did, result: ['outcome' => 'ok', 'reason' => null]))->data['step_id'];
}

it('stav kroku jde doplnit, odkaz na zprávu jen jednou a jiné klíče výsledku vůbec', function () {
    $a = Companies::create('Hájek podlahy');
    $step = stepOf($a);
    $message = '0190a5b4-0000-7000-8000-000000000001';

    $status = CompanyActions::run($a, new UpdateStepResult($step, ['message_id' => $message, 'status' => 'sent', 'status_reason' => null]));
    $relink = CompanyActions::run($a, new UpdateStepResult($step, ['message_id' => '0190a5b4-0000-7000-8000-000000000002']));
    $outcome = CompanyActions::run($a, new UpdateStepResult($step, ['outcome' => 'rejected']));

    expect($status->ok())->toBeTrue()
        ->and($relink->data['code'] ?? null)->toBe('step_result_locked')
        ->and($outcome->data['code'] ?? null)->toBe('step_result_locked')
        ->and(Outbound::steps($a)[0]->result)->toEqual(['outcome' => 'ok', 'reason' => null, 'message_id' => $message, 'status' => 'sent', 'status_reason' => null]);
});

it('firma B nezmění krok firmy A: jeho ID u ní neexistuje (404)', function () {
    [$a, $b] = Companies::two();
    $step = stepOf($a);

    expect(fn () => CompanyActions::run($b, new UpdateStepResult($step, ['status' => 'sent'])))->toThrow(ModelNotFoundException::class)
        ->and(Outbound::steps($a)[0]->result)->toEqual(['outcome' => 'ok', 'reason' => null]);
});
