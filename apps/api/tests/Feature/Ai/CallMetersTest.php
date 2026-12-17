<?php

use App\Domain\Ai\Calls\CallMeasurement;
use App\Domain\Ai\Calls\CallMeter;
use App\Domain\Ai\Calls\CallMeters;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;

/*
 * Měřič útraty na portu (eval sada): dostane každé volání i s cenou, smí volání odmítnout dřív,
 * než se model zavolá, a platí jen po dobu práce.
 */

function meter(bool $refuse = false): CallMeter
{
    return new class($refuse) implements CallMeter
    {
        /** @var list<array{string, int|null}> */
        public array $measured = [];

        public function __construct(private bool $refuse) {}

        public function admit(Prompt $prompt): void
        {
            if ($this->refuse) {
                throw new RuntimeException('Rozpočet došel.');
            }
        }

        public function measured(Prompt $prompt, CallMeasurement $call): void
        {
            $this->measured[] = [$call->answer()?->text() ?? '', $call->costMicroUsd];
        }
    };
}

it('připojený měřič dostane každé volání portu s cenou; po skončení práce už ne', function () {
    config(['ai.model' => 'claude-haiku-5-5']);
    FakeModel::swap([Reply::withText('Ahoj', new Usage(inputTokens: 1000, outputTokens: 200)), Reply::withText('Znovu')]);
    $meter = meter();
    $prompt = new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_EVAL);

    app(CallMeters::class)->during($meter, fn () => app(Model::class)->reply($prompt));
    app(Model::class)->reply($prompt);

    expect($meter->measured)->toBe([['Ahoj', 200]]);
});

it('měřič smí volání odmítnout: model se nezavolá a měřič se po chybě odpojí', function () {
    $fake = FakeModel::swap([Reply::withText('Ahoj')]);
    $prompt = new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_EVAL);

    expect(fn () => app(CallMeters::class)->during(meter(refuse: true), fn () => app(Model::class)->reply($prompt)))
        ->toThrow(RuntimeException::class, 'Rozpočet došel.');

    expect($fake->prompts())->toBe([])
        ->and(app(Model::class)->reply($prompt)->text())->toBe('Ahoj');
});

it('víc měřičů najednou: každý dostane každé volání; týž měřič dvakrát připojit nejde (#196)', function () {
    config(['ai.model' => 'claude-haiku-5-5']);
    FakeModel::swap([Reply::withText('Ahoj', new Usage(inputTokens: 1000, outputTokens: 200))]);
    $meters = app(CallMeters::class);
    [$outer, $inner] = [meter(), meter()];
    $prompt = new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_EVAL);

    $meters->during($outer, fn () => $meters->during($inner, fn () => app(Model::class)->reply($prompt)));

    expect($outer->measured)->toBe([['Ahoj', 200]])
        ->and($inner->measured)->toBe([['Ahoj', 200]])
        ->and(fn () => $meters->during($outer, fn () => $meters->during($outer, fn () => null)))->toThrow(LogicException::class, 'už je připojený');
});
