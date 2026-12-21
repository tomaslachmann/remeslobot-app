<?php

namespace App\Domain\Assistant\Tools\Devices;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Modes\Tradesman\TurnInputs;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Company;
use App\Domain\Users\Devices\OwnDevices;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * Čtecí nástroj `list_devices` (#1633, story #82 „Vidět zařízení“): přihlášená zařízení řemeslníka, se kterým Bára mluví,
 * aby z nich vybrala to, které chce odhlásit (`propose_device_sign_out`). Stejný seznam jako obrazovka Účet ({@see OwnDevices},
 * #515): platforma, poslední přihlášení a poslední použití, od nejnovějšího přihlášení. Název zařízení server nemá. Zařízení
 * jsou data uživatele, ne paměť Báry: čte je pod RLS uživatele, cizí zařízení nevidí. Zařízení, ze kterého řemeslník píše,
 * zná server ze zpráv tahu ({@see TurnInputs::device()}) a výsledek ho označí `writing_from_this`; fakt `writing_from` řekne,
 * že ho odhlásit navrhnout nejde a kde se odhlásí sám ({@see self::SIGN_OUT_HERE}, živá zkouška 31: model to jinak nabídl).
 * Když ho žádný vstup tahu nenese, fakt řekne, že to Bára neví (živé zkoušky: model si to jinak domýšlel z času přihlášení).
 * Jen v rozhovoru s řemeslníkem; třída rizika je čtení.
 */
final readonly class DevicesTool implements Free, TurnTool
{
    public const string NAME = 'list_devices';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Přihlášená zařízení řemeslníka a jejich počet (count): id, platforma (třeba iPhone), kdy se na něm naposledy přihlásil (signed_in) '
        .'a kdy ho naposledy použil (last_used; null znamená, že se na něm nepřihlásil). Název zařízení neznáš. '
        .'Zařízení, ze kterého řemeslník právě píše, má writing_from_this: true; když to známé není, řekne to výsledek ve writing_from. '
        .'Když není jasné, které zařízení myslí, zeptej se podle platformy a času přihlášení. '
        .'Použij ho, když chce řemeslník zařízení odhlásit, nebo se ptá, kde je přihlášený.';

    /**
     * Fakt o zařízení, ze kterého řemeslník píše: odhlásit ho navrhnout nejde a kde se na něm odhlásí sám (Účet v aplikaci,
     * stejné místo jako text aplikace u `current_device`). Jedna definice pro výpis i pro odmítnutí návrhu
     * (`propose_device_sign_out`). TODO(#746): změna textu pro model bez evalu.
     */
    public const string SIGN_OUT_HERE = 'Takové zařízení odhlásit navrhnout nejde; řemeslník se na něm odhlásí sám v aplikaci, v Účtu tlačítkem „Odhlásit se“ dole na obrazovce.';

    /** Fakt k výsledku, když zařízení tahu mezi jeho zařízeními je. TODO(#746): změna textu pro model bez evalu. */
    public const string WRITING_FROM_KNOWN = 'Zařízení s writing_from_this: true je to, ze kterého řemeslník právě píše. '.self::SIGN_OUT_HERE;

    /** Fakt k výsledku: žádný vstup tahu nenese zařízení, ze kterého řemeslník píše. TODO(#746): změna textu pro model bez evalu. */
    public const string WRITING_FROM_UNKNOWN = 'Ze kterého z těchto zařízení řemeslník právě píše, nevíš; nepoznáš to ani z času přihlášení nebo posledního použití.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{}}');
    }

    public function riskType(): string
    {
        return self::class;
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
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $userId = ConversationOwner::of($run->turn);
        $timezone = CompanyContext::run($run->turn->companyId, fn () => Company::current()->timezone);
        $current = TurnInputs::device($run->turn);
        $devices = UserContext::run($userId, fn (): array => OwnDevices::all($current));
        // Zařízení tahu, které mezi jeho zařízeními není, je stejné jako neznámé: označit nejde nic.
        $known = in_array(true, array_column($devices, 'current'), true);

        return SourcedResult::of(self::NAME, [
            'count' => count($devices),
            'writing_from' => $known ? self::WRITING_FROM_KNOWN : self::WRITING_FROM_UNKNOWN,
            'devices' => array_map(fn (array $device): array => [
                'id' => $device['id'],
                'platform' => OwnDevices::platformName($device['platform']) ?? $device['platform'],
                'signed_in' => SpokenTime::withYear(CarbonImmutable::parse($device['signed_in_at'])->toDateTimeImmutable(), $timezone),
                'last_used' => $device['last_used_at'] === null ? null : SpokenTime::withYear(CarbonImmutable::parse($device['last_used_at'])->toDateTimeImmutable(), $timezone),
                ...($known ? ['writing_from_this' => $device['current']] : []),
            ], $devices),
        ]);
    }
}
