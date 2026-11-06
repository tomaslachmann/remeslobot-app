<?php

use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Návrh z rozhovoru řemeslníka (subjekt `conversation`, #219) je soukromý jako rozhovor sám
 * (RLS `company_user_owner`): vidí a zodpoví ho jen vlastník rozhovoru, ne každý člen firmy
 * (rozhodnutí manažera k PR #460). Návrhy místnosti dál vidí celá firma.
 */

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Proposals::tradesman($this->company);
    $this->colleague = Proposals::tradesman($this->company);
    $this->question = Proposals::id(Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Napsat Novákové, že přijdeš v pátek?', 'options' => ['ano', 'ne']], $this->owner, subjectType: 'conversation'));
    $this->roomQuestion = Proposals::question($this->company, Proposals::room($this->company));
});

/** @return list<string> ID čekajících návrhů, jak je vidí uživatel `$userId` */
function waitingFor(string $companyId, string $userId): array
{
    return UserContext::run($userId, fn () => CompanyContext::run($companyId, fn () => array_map(
        fn (OpenProposal $open) => $open->proposal->id,
        app(DomainProposals::class)->waiting(),
    )));
}

it('návrh z rozhovoru vidí ve výpisu jen vlastník rozhovoru; návrh místnosti vidí oba', function () {
    expect(waitingFor($this->company->id, $this->owner))->toEqualCanonicalizing([$this->question, $this->roomQuestion])
        ->and(waitingFor($this->company->id, $this->colleague))->toBe([$this->roomQuestion])
        ->and(CompanyContext::run($this->company->id, fn () => app(DomainProposals::class)->open()->count()))->toBe(1);
});

it('na návrh z cizího rozhovoru kolega neodpoví: 404 jako cizí návrh; vlastník ano', function () {
    expect(fn () => Proposals::answer($this->company, $this->colleague, $this->question, ['text' => 'ano']))->toThrow(ModelNotFoundException::class);

    expect(Proposals::answer($this->company, $this->owner, $this->question, ['text' => 'ano'])->ok())->toBeTrue()
        ->and(Proposals::answer($this->company, $this->colleague, $this->roomQuestion, ['text' => 'zítra'])->ok())->toBeTrue();
});
