<?php

use App\Domain\AccessGrants\Actions\OfferAccess;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\AccessOffer\AccessOfferContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;

/*
 * Vypínač v Účtu u nabídnutého přístupu (#1636, rozhodnutí zakladatele 21. 12. 2026: zapnutí z Účtu zároveň vyřídí čekající
 * kartu) přes HTTP šev mobilu. Provedení příkazu karty a idempotence proti ťuknutí jsou v `AccessGrantFromAccountTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zapnutí z Účtu, karta nabídky čeká | přístup `granted`, karta vyřízená odpovědí „Povolit“ |
 * | stejný požadavek znovu (stejný klíč) | stejná odpověď, karta se nevyřizuje podruhé |
 * | zapnutí bez karty (nic nenabídnuto) | přístup `granted`, žádná karta nevznikne |
 * | karta téhož člena v jiné firmě | zůstane čekat |
 * | karta jiného druhu přístupu téhož člena | zůstane čekat |
 */

/** Karta nabídky přístupu `$access` v rozhovoru člena `$userId` jako ji položí nástroj Báry; vrátí ID karty. */
function accessOfferCard(string $company, string $userId, string $access): string
{
    app(Actions::class)->run(Actor::assistant($company), new OfferAccess($access, $userId));
    $raised = app(Proposals::class)->raise(Actor::assistant($company), new RaiseProposal(
        type: QuestionType::NAME, subjectType: 'conversation', subjectId: $userId, payload: AccessOfferContent::content($access, 'Termíny pak domluvím jen do volna.'),
        idempotencyKey: TurnKey::call((string) Str::uuid7(), 1, 0), groupKey: AccessOfferContent::groupKey($userId, $access),
    ));

    return (string) $raised->data['proposal_id'];
}

/** @return array{status: string, answer: array<string, mixed>|null, answered_by: string|null} */
function accessOfferCardRow(string $company, string $card): array
{
    $row = CompanyContext::run($company, fn () => DB::table('proposals')->where('id', $card)->first(['status', 'answer', 'answered_by']));

    return ['status' => $row->status, 'answer' => $row->answer === null ? null : json_decode($row->answer, true), 'answered_by' => $row->answered_by];
}

it('zapnutí z Účtu vyřídí čekající kartu nabídky stejnou odpovědí jako „Povolit“', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $card = accessOfferCard($company, $user->id, 'calendar');
    $url = "/api/companies/{$company}/access-grants/calendar/grant";
    $headers = IdempotencyKey::header();

    $this->withToken($token)->putJson($url, [], $headers)->assertOk()->assertExactJson(['kind' => 'calendar', 'state' => 'granted', 'snoozed_until' => null]);

    expect(accessOfferCardRow($company, $card))->toBe(['status' => ProposalStatus::Answered->value, 'answer' => ['option' => AccessOfferContent::ALLOW], 'answered_by' => $user->id]);

    // Opakování téhož požadavku (telefon po výpadku spojení) vrátí totéž a kartu nevyřizuje znovu.
    $this->withToken($token)->putJson($url, [], $headers)->assertOk()->assertJsonPath('state', 'granted');
    // Další zapnutí pod novým klíčem (karta už je vyřízená) je v pořádku, nic neselže.
    $this->withToken($token)->putJson($url, [], IdempotencyKey::header())->assertOk()->assertJsonPath('state', 'granted');
});

it('zapnutí bez nabídky přístup udělí a žádnou kartu nezakládá', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);

    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/contacts/grant", [], IdempotencyKey::header())->assertOk()->assertJsonPath('state', 'granted');

    expect(CompanyContext::run($company, fn () => DB::table('proposals')->count()))->toBe(0);
});

it('kartu jiného druhu přístupu a kartu téhož člena v jiné firmě zapnutí z Účtu nevyřídí', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, $user);
    $contacts = accessOfferCard($company, $user->id, 'contacts');
    $calendarElsewhere = accessOfferCard($other->id, $user->id, 'calendar');

    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/calendar/grant", [], IdempotencyKey::header())->assertOk();

    expect(accessOfferCardRow($company, $contacts)['status'])->toBe(ProposalStatus::Pending->value)
        ->and(accessOfferCardRow($other->id, $calendarElsewhere)['status'])->toBe(ProposalStatus::Pending->value);
});
