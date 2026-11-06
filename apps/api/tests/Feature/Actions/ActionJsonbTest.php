<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Actions\UserAction;
use App\Domain\Company\Actions\RenameCompany;
use App\Domain\Company\Company;
use App\Domain\Company\Events\CompanyRenamed;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Events\EventType;
use App\Domain\Events\EventTypes;
use App\Domain\Events\Schema\Field;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;
use Tests\Support\PriceList;

it('odmítne nulový znak ve vstupu položky ceníku bez jakéhokoli zápisu', function () {
    $company = Companies::create('Hájek');
    PriceList::member($company);
    $counts = fn () => CompanyContext::run($company->id, fn () => [
        DB::table('price_list_items')->count(),
        DB::table('action_invocations')->count(),
        DB::table('domain_events')->count(),
    ]);
    $before = $counts();

    $result = PriceList::add($company, "Pokládka\0vinylu");

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode('fallback'))->toBe('invalid_input')
        ->and($result->invocationId)->toBeNull()
        ->and($counts())->toBe($before);
});

it('odmítne NUL ve vnořeném klíči vstupu uživatelské akce', function () {
    $user = Companies::user();
    $count = fn () => UserContext::run($user->id, fn () => DB::table('user_action_invocations')->count());
    $before = $count();
    $action = new class(['nested' => ["klíč\0" => 'hodnota']]) implements UserAction
    {
        public function __construct(public array $input) {}

        public function handle(ActionContext $context): array
        {
            throw new LogicException('Vstup s NUL se nesmí provést.');
        }
    };

    $result = app(Actions::class)->run(Actor::user($user->id), $action);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($count())->toBe($before);
});

it('vrátí zpět stav, události i záznam příkazu, když výsledek obsahuje NUL', function () {
    $company = Companies::create('Hájek');
    $state = fn () => CompanyContext::run($company->id, fn () => [
        Company::current()->name,
        DB::table('action_invocations')->count(),
        DB::table('domain_events')->count(),
    ]);
    $before = $state();
    $action = new class implements Action, Free
    {
        public function handle(ActionContext $context): array
        {
            Company::current()->update(['name' => 'Jiné jméno']);
            $context->record(CompanyRenamed::class, $context->companyId(), ['version' => 2]);

            return ['nested' => ["lomítko\\\0"]];
        }
    };

    $result = app(Actions::class)->run(Actor::system($company->id), $action);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->invocationId)->toBeNull()
        ->and($state())->toBe($before);
});

it('při porovnání vstupu odmítne NUL a doslovný zápis u0000 se zpětným lomítkem přehraje', function () {
    $company = Companies::create('Hájek');
    $actor = Actor::system($company->id);
    $actions = app(Actions::class);
    $command = new RenameCompany('Hájek \u0000', 1);
    $original = $actions->run($actor, $command, 'rename');
    $invalid = $actions->completedWith($actor, RenameCompany::class, 'rename', ['name' => "Hájek\0"]);

    expect($original->outcome)->toBe(Outcome::Ok)
        ->and($actions->run($actor, $command, 'rename')->replayed)->toBeTrue()
        ->and($invalid?->outcome)->toBe(Outcome::Rejected)
        ->and($invalid?->rejectionCode('fallback'))->toBe('invalid_input')
        ->and($actions->completedWith($actor, RenameCompany::class, 'rename', ['name' => $command->name])?->invocationId)
        ->toBe($original->invocationId);
});

it('klíč payloadu s NUL poruší schéma události', function () {
    $company = Companies::create('Hájek');
    $action = new class implements Action, Free
    {
        public function handle(ActionContext $context): array
        {
            $context->record(CompanyRenamed::class, $context->companyId(), ["ver\0sion" => 2]);

            return [];
        }
    };

    expect(fn () => app(Actions::class)->run(Actor::system($company->id), $action))
        ->toThrow(InvalidArgumentException::class, 'Payload události company.renamed neodpovídá schématu');
});

it('vrátí zpět stav, události i záznam příkazu, když schéma události výjimečně připustí NUL', function () {
    $company = Companies::create('Hájek');
    app()->tag([EventAllowingNul::class], EventsServiceProvider::TYPES);
    app()->forgetInstance(EventTypes::class);

    $state = fn () => CompanyContext::run($company->id, fn () => [
        Company::current()->name,
        DB::table('action_invocations')->count(),
        DB::table('domain_events')->count(),
    ]);
    $before = $state();
    $action = new class implements Action, Free
    {
        public function handle(ActionContext $context): array
        {
            Company::current()->update(['name' => 'Jiné jméno']);
            $context->record(CompanyRenamed::class, $context->companyId(), ['version' => 2]);
            $context->record(EventAllowingNul::class, $context->companyId(), ['value' => "a\0"]);

            return [];
        }
    };

    $result = app(Actions::class)->run(Actor::system($company->id), $action);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode('fallback'))->toBe('invalid_input')
        ->and($result->invocationId)->toBeNull()
        ->and($state())->toBe($before);
});

final class EventAllowingNul implements EventType
{
    public function name(): string
    {
        return 'test.allows_nul';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'company';
    }

    public function payload(): array
    {
        return ['value' => Field::oneOf("a\0")];
    }
}
