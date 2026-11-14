<?php

use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Neznámý obsah návrhu tah řemeslníka neshodí (#739, rozhodnutí zakladatele 14. 11. 2026
 * „Přeskočit a alarm“): výpis čekajících návrhů ho vynechá a zapíše alarm; ostatní návrhy zůstanou.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    $this->company = Companies::create('Hájek podlahy');
    $this->room = Proposals::room($this->company);
    $this->good = Proposals::question($this->company, $this->room);
    $this->broken = Proposals::id(Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Zavolat Novákovi?', 'options' => ['ano', 'ne']], $this->room));
    Log::spy();
});

/** @return list<string> ID čekajících návrhů */
function waitingIds(string $companyId): array
{
    return CompanyContext::run($companyId, fn () => array_map(fn (OpenProposal $open) => $open->proposal->id, app(DomainProposals::class)->waiting()));
}

it('návrh s obsahem, který registr nezná, se z výpisu přeskočí, ostatní zůstanou a vznikne alarm', function () {
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $this->broken)->update(['payload' => DB::raw("jsonb_set(payload, '{kind}', '\"retired_content\"')")]);

    expect(waitingIds($this->company->id))->toBe([$this->good]);
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => $context['alarm'] === 'proposal_content_unreadable'
        && $context['proposal_id'] === $this->broken
        && $context['company_id'] === $this->company->id
        && ! array_key_exists('payload', $context));
});

it('návrh s druhem, který registr nezná, se přeskočí také', function () {
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $this->broken)->update(['type' => 'retired_type']);

    expect(waitingIds($this->company->id))->toBe([$this->good]);
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => $context['proposal_id'] === $this->broken && $context['reason'] === 'unknown_type');
});

it('čitelné návrhy alarm nevyvolají', function () {
    expect(waitingIds($this->company->id))->toEqualCanonicalizing([$this->good, $this->broken]);
    Log::shouldNotHaveReceived('critical');
});
