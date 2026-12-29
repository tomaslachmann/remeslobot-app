<?php

namespace App\Domain\People\Names;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\ModelFailed;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * Doplní člověku krátké jméno, iniciálu, tvary a rod od modelu (#458, #2537). Jde do fronty `assistant`, kde
 * běží volání modelu; pokusy a čekání mezi nimi má fronta z konfigurace (`config/queue.php`).
 * Po vyčerpání pokusů tvary chybí a člověk se dál ukazuje svým jménem: kód nic neodvozuje, řemeslník
 * je doplní větou (nástroj `name_person`).
 *
 * Model se nevolá, když není co doplnit: člověk bez jména, s tvary (dodal je nástroj rovnou), nebo
 * sloučený do jiného. Kdo má tvary z doby před rodem, dostane rod touž otázkou, až když ho něco potřebuje
 * ({@see self::forGender()}); hromadně se nedoplňuje nikdo.
 * Na samotný rod se model u jednoho jména ptá nejvýš jednou: jméno, které ho neprozradí, by jinak zkoušel při každé
 * kartě. Poznačí to klíč zápisu, který proběhl. Jméno v něm je jen otiskem, protože klíč výmaz člověka nemaže.
 * Zápis nepřepíše nic novějšího ({@see RecordPersonNameForms}).
 */
final class FillPersonNameForms implements ShouldQueue
{
    use Queueable;

    /** Ptát se i na člověka, který tvary má a chybí mu jen rod. Mimo konstruktor: job zařazený starším kódem ho nenese. */
    public bool $genderWanted = false;

    public function __construct(
        public string $companyId,
        public string $personId,
    ) {
        $this->onQueue('assistant');
    }

    /** Doplnění rodu člověku, který ho nemá ({@see Person::lacksGender()}). */
    public static function forGender(string $companyId, string $personId): self
    {
        $job = new self($companyId, $personId);
        $job->genderWanted = true;

        return $job;
    }

    /**
     * @throws ModelFailed
     */
    public function handle(PersonNameAsk $ask, Actions $actions): void
    {
        // Sloučený člověk je jen přesměrování: jeho tvary by stráž zápisu odmítla, model by se volal zbytečně.
        $person = CompanyContext::run($this->companyId, fn () => PersonMerge::anyMerged($this->personId) ? null : Person::query()->find($this->personId));
        if ($person === null || $person->display_name === null || ($person->short_name !== null && ! ($this->genderWanted && $person->lacksGender()))) {
            return;
        }
        $actor = Actor::system($this->companyId);
        $key = $person->short_name === null ? null : "person-gender:{$person->id}:".hash_hmac('sha256', $person->display_name, Config::string('app.key'));
        if ($key !== null && $actions->completed($actor, RecordPersonNameForms::class, $key) !== null) {
            return;
        }
        $forms = CompanyContext::actingFor($this->companyId, fn () => $ask->ask((string) $person->display_name, $person->kind))
            ?? throw new RuntimeException('Model vrátil tvary jména mimo tvar.');

        $actions->run($actor, new RecordPersonNameForms($this->personId, $forms->toArray(), $person->display_name), $key);
    }
}
