<?php

namespace Tests\Support\Assistant;

use App\Domain\AccessGrants\Actions\GrantAccess;
use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\OfferAccess\OfferAccessTool;
use App\Domain\Assistant\Tools\RevokeAccess\RevokeAccessTool;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Types\Question\Contents\AccessOffer\AccessOfferContent;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/**
 * Scéna a pomocné závorky testů přístupů (#1634, #1635): řemeslník s firmou, věta a nástroj, karty, stav, odpověď na kartu,
 * udělení a složka. Sdílí je `AccessToolsTest` (nabídka a vypnutí) a `AccessAllowTest` („Povolit“ na kartě).
 */
final class AccessScene
{
    public static function install(object $test): void
    {
        CardOutcomeWaits::install();
        TradesmanTurns::install();
        $test->travelTo(Appointments::at('2026-11-09 10:00'));
        $test->scene = Appointments::scene();
        Turns::drainEvents();
        $test->company = $test->scene->company;
        $test->worker = $test->scene->workerId;
        // Řemeslník napíše větu a Bára zavolá `$tool`; vrátí výsledek nástroje [text, chyba].
        $test->say = function (string $tool, array $input, string $said = 'Domluv mu to.') use ($test): array {
            $model = TradesmanTurns::ask($test->scene, $said, [Reply::withToolCall($tool, $input, id: 'call_access'), Reply::withText('Dobře.')]);
            Turns::drainEvents();

            return ReplyTurns::results($model)[0];
        };
        $test->revoke = fn (string $access): array => ($test->say)(RevokeAccessTool::NAME, ['said' => 'Kalendář ti už nedám', 'access' => $access], 'Kalendář ti už nedám.');
        $test->offer = fn (string $access = 'calendar'): array => ($test->say)(OfferAccessTool::NAME, ['access' => $access, 'text' => 'Termíny pak domluvím jen do volna.', 'user_id' => null]);
        $test->cards = fn (string $type = 'question'): array => CompanyContext::run($test->company->id, fn () => DB::table('proposals')->where('type', $type)->orderBy('created_at')->get()
            ->map(fn (object $card) => ['id' => $card->id, 'subject' => [$card->subject_type, $card->subject_id], 'outcome' => $card->outcome, 'signed' => $card->requires_signature, 'payload' => json_decode($card->payload, true)])
            ->filter(fn (array $card) => $type !== 'question' || $card['payload']['kind'] === AccessOfferContent::NAME)->values()->all());
        $test->state = fn (string $access = 'calendar'): ?string => CompanyContext::run($test->company->id, fn () => DB::table('access_grants')->where('kind', $access)->value('state'));
        $test->answer = function (string $cardId, array $answer) use ($test): void {
            Proposals::answer($test->company, $test->worker, $cardId, $answer);
            Turns::drainEvents();
        };
        $test->grant = fn (string $access) => expect(CompanyActions::run($test->company, new GrantAccess($access), actor: Actor::tradesman($test->company->id, $test->worker))->ok())->toBeTrue();
        $test->missing = fn (): array => Dossiers::of($test->company, CueSubject::COMPANY, $test->company->id)['open_items']['missing_access'] ?? [];
    }
}
