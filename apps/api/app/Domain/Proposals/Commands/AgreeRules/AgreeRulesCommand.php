<?php

namespace App\Domain\Proposals\Commands\AgreeRules;

use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\AgreeRule\AgreementInput;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ProposesAgreements;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Commands\SignsByContent;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Outbound\Stops\StoppedQueue;
use App\Domain\Rules\Actions\AgreeRules;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\Preview\PreviewedAgreement;
use App\Domain\Rules\RuleInEffect;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

/**
 * Víc dohod, které řemeslník řekl jednou větou, na jedné kartě (#2538): po „ano“ je zapíše {@see AgreeRules} všechny
 * vybrané, nebo žádnou. Vstup nese jen dohody, každou ve tvaru {@see AgreementInput}; co karta řekne, se skládá pokaždé
 * znovu z platných dohod ({@see AgreementPreview}). Text je táž karta v řádcích, pro Báru a pro historii.
 */
final readonly class AgreeRulesCommand implements ProposesAgreements, ReportsOutcome, SignsByContent
{
    public const string NAME = 'agree_rules';

    private const string CARD = 'Mám se tím řídit?';

    private const string REPLACES = 'Nahradí dosavadní dohodu „%s“';

    private const string ENDS = 'Ukončí dohodu „%s“';

    private const string FOR = 'Platí pro: %s.';

    private const string HOLDS = 'už platí';

    public function __construct(private AgreementsOnCard $agreements) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Co karta u dohody řekne pod její větou.
     *
     * @return list<string>
     */
    public static function details(PreviewedAgreement $agreement): array
    {
        return array_values(array_filter([
            $agreement->replaced === null ? null : sprintf(self::REPLACES, $agreement->replaced->sentence),
            ...array_map(fn (RuleInEffect $ended): string => sprintf(self::ENDS, $ended->sentence), $agreement->ended),
            $agreement->forEveryone ? null : sprintf(self::FOR, $agreement->for),
            $agreement->caveat,
        ]));
    }

    public function text(array $input): ?string
    {
        try {
            $preview = $this->preview($input);
        } catch (Rejection|ModelNotFoundException) {
            return null;
        }
        $lines = array_map(fn (PreviewedAgreement $agreement): string => '• '.implode(' ', [$agreement->says, ...self::details($agreement), ...($agreement->holds ? ['('.self::HOLDS.')'] : [])]), $preview->agreements);

        return implode("\n", [self::CARD, ...$lines, ...$preview->notes]);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['parts'], [], 'invalid_payload');
        $parts = self::parts($input);
        if (count($parts) < 2 || count($parts) > AgreementPreview::MAX_PARTS) {
            throw new Rejection('invalid_payload', 'Karta nese dvě až '.AgreementPreview::MAX_PARTS.' dohod.');
        }
        array_walk($parts, fn (array $part) => AgreementInput::check($part));
        $this->agreements->proposed($parts);
    }

    public function preview(array $input, ?array $chosen = null, array $decisions = []): AgreementPreview
    {
        $parts = self::parts($input);

        return $parts === [] ? throw new Rejection('invalid_payload', 'Karta nenese žádnou dohodu.') : $this->agreements->preview($parts, $chosen, $decisions);
    }

    /** Bez znalosti obsahu podpis nechce; podle obsahu rozhoduje {@see self::requiresSignatureFor()}. */
    public function requiresSignature(): bool
    {
        return false;
    }

    public function requiresSignatureFor(array $input): bool
    {
        return $this->agreements->requiresSignature(self::parts($input));
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        $parts = self::parts($command->input);

        return $parts === [] ? throw new LogicException('Karta dohod bez dohod nevznikne.') : $this->agreements->agree($actor, $command, $parts);
    }

    /** Jako u jediné dohody: zprávy ve frontě, které nová dohoda zastaví ({@see AgreeRuleCommand::outcomeNote()}). */
    public function outcomeNote(Result $result): ?string
    {
        return app(StoppedQueue::class)->note();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array<string, mixed>>
     */
    private static function parts(array $input): array
    {
        $parts = $input['parts'] ?? null;

        /** @var list<array<string, mixed>> */
        return is_array($parts) && array_all($parts, fn (mixed $part): bool => is_array($part)) ? array_values($parts) : [];
    }
}
