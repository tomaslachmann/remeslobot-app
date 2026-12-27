<?php

namespace App\Domain\Assistant\Tools\OfferAccountantPack;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\ConditionalOffer;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Events\CueSubject;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\DuePackOffer;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Nabídka měsíčního balíku účetní `offer_accountant_pack(export_id)` (#2442): myšlení nad firmou ho z podnětu `export:{id}:offer`
 * řemeslníkovi nabídne k poslání. Jestli ho nabídnout, posoudí Bára podle dohod, které má ve složce („balík mi
 * nepřipomínej“); co řemeslník dostane, určují data ({@see DuePackOffer}). E-mail neposílá ani s dohodou o samostatnosti:
 * karta čeká na řemeslníka (#2443). Druhé volání pro týž balík nic nezaloží.
 */
final readonly class OfferAccountantPackTool implements ConditionalOffer
{
    public const string NAME = 'offer_accountant_pack';

    /** TODO(#746): texty pro model bez evalu. */
    private const string DESCRIPTION = 'Nabídni řemeslníkovi, že pošleš účetní hotový balík podkladů za uplynulý měsíc: dostane kartu, kterou to schválí, nebo zprávu, co k poslání chybí. '
        .'Jen z podnětu `export:…:offer`, a jen když ti v dohodách neřekl, že mu balík nemáš připomínat. Účetní tím nic neodejde.';

    public const string OFFERED = 'Řemeslník to má před sebou: kartu, kterou balík účetní pošle, nebo zprávu o balíku. Účetní zatím nic neodešlo. Sama už mu o balíku nepiš.';

    public const string NOTHING = 'Teď není co nabídnout: balík už odešel, řemeslník ho už řešil, nebo se po změně podkladů sestavuje znovu a pak přijde nový podnět. Sama mu o balíku nepiš.';

    public const string NOT_FOUND = 'Takový balík k nabídnutí není. ID vezmi z podnětu `export:…:offer`; když žádný takový nemáš, nic nenabízej.';

    public function __construct(private DuePackOffer $offer) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'export_id' => ['type' => 'string', 'description' => 'ID balíku ze `source_ref` podnětu, mezi `export:` a `:offer`.'],
        ]), StrictSchema::JSON_FLAGS));
    }

    /** Třída rizika je založení návrhu: řemeslníkovi, zákazníkovi ani účetní nic nejde. */
    public function riskType(): string
    {
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    /** Podnět nabídky je nad firmou; myšlení nad člověkem nebo zakázkou nástroj nemá. */
    public function offered(AssistantTurn $turn): bool
    {
        return $turn->subjectType === CueSubject::COMPANY;
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $id = $call->input['export_id'] ?? null;

        return CompanyContext::run($run->turn->companyId, function () use ($id, $run): ToolOutcome {
            if (! $this->offered($run->turn) || ! is_string($id) || ! Str::isUuid($id) || ! CompanyExport::query()->whereKey($id)->where('offers_sending', true)->exists()) {
                return ToolOutcome::error(self::NOT_FOUND);
            }
            $proposalId = $this->offer->offer($id);

            return new ToolOutcome($proposalId === null ? self::NOTHING : self::OFFERED, proposalId: $proposalId);
        });
    }
}
