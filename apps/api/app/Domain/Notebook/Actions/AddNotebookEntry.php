<?php

namespace App\Domain\Notebook\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\CompanyRoles;
use App\Domain\Jobs\Job;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Units\Unit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Zapíše záznam do seznamu Zápisníku (#299, story #70 UC-1, UC-2): seznam, text, volitelně množství s jednotkou,
 * zakázka a původ přišly ve strukturovaném vstupu modelu; akce je jen ověří (tvar, meze, zakázka téže firmy),
 * nic nečte z textu. Nový záznam je otevřený.
 *
 * Seznam, který už ve firmě je, se zapíše jeho dosavadním jménem i při jiné velikosti písmen, ať se jeden seznam
 * nerozpadne na dva. Stejný otevřený záznam (týž seznam, text i zakázka bez ohledu na velikost písmen) se znovu
 * nezapíše: akce vrátí ten dosavadní s `already_open`. Bára zapisuje sama na výslovný pokyn; nic nejde ven.
 */
final readonly class AddNotebookEntry implements Action, CustomerNever, FreeForUser
{
    public const string ADDED = 'added';

    public const string ALREADY_OPEN = 'already_open';

    public const int LIST_LIMIT = 60;

    public const int TEXT_LIMIT = 300;

    /** Největší množství, které sloupec `quantity` (12, 3) unese. */
    public const float MAX_QUANTITY = 999999999.999;

    public function __construct(
        public string $list,
        public string $text,
        public ?float $quantity,
        public ?Unit $unit,
        public ?string $jobId,
        public string $origin,
    ) {}

    /**
     * @throws Rejection
     * @throws ModelNotFoundException cizí nebo neexistující zakázka (404)
     */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        $list = trim($this->list);
        $text = trim($this->text);
        $this->assertValues($list, $text);
        if ($this->jobId !== null) {
            AggregateLookup::shared(Job::class, $this->jobId);
        }
        $list = DB::table('notebook_entries')->whereRaw('lower(list) = lower(?)', [$list])->orderBy('created_at')->value('list') ?? $list;
        $existing = DB::table('notebook_entries')->where('list', $list)->whereRaw('lower(text) = lower(?)', [$text])
            ->where('job_id', $this->jobId)->where('state', NotebookEntry::OPEN)->value('id');
        if (is_string($existing)) {
            return ['entry_id' => $existing, 'outcome' => self::ALREADY_OPEN];
        }

        $id = (string) Str::uuid7();
        DB::table('notebook_entries')->insert([
            'id' => $id, 'company_id' => $context->companyId(), 'job_id' => $this->jobId, 'list' => $list, 'text' => $text,
            'quantity' => $this->quantity === null ? null : number_format($this->quantity, 3, '.', ''), 'unit' => $this->unit?->value,
            'origin' => $this->origin, 'state' => NotebookEntry::OPEN, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['entry_id' => $id, 'outcome' => self::ADDED];
    }

    /** @throws Rejection */
    private function assertValues(string $list, string $text): void
    {
        if ($list === '' || mb_strlen($list) > self::LIST_LIMIT) {
            throw new Rejection('invalid_list', 'Seznam potřebuje krátký název, nejvýš na '.self::LIST_LIMIT.' znaků.');
        }
        if ($text === '' || mb_strlen($text) > self::TEXT_LIMIT) {
            throw new Rejection('invalid_text', 'Záznam potřebuje text, nejvýš na '.self::TEXT_LIMIT.' znaků.');
        }
        if ($this->quantity !== null && ($this->quantity <= 0 || $this->quantity > self::MAX_QUANTITY)) {
            throw new Rejection('invalid_quantity', 'Množství musí být kladné číslo.');
        }
        if ($this->unit !== null && $this->quantity === null) {
            throw new Rejection('unit_without_quantity', 'Jednotka patří jen k množství.');
        }
        if (! in_array($this->origin, NotebookEntry::ORIGINS, true)) {
            throw new Rejection('invalid_origin', 'Původ záznamu je z rozhovoru, nebo z nabídky.');
        }
    }
}
