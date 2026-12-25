<?php

namespace App\Domain\Drawer\Searches\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchTurnSubject;
use App\Domain\Drawer\Searches\DrawerSearch;
use Illuminate\Support\Facades\Bus;

/**
 * Řemeslník se z lišty v Šuplíku zeptal Báry (#848): založí hledání a pošle job tahu, ve kterém
 * mu Bára odpoví. Subjekt tahu je on sám, ne hledání: jeho otázky jdou po sobě, každá vlastním
 * tahem. Zapisuje se v jeho `UserContext` (RLS `company_user_owner`), hledání vidí jen on.
 * Opakovaný požadavek se stejným klíčem z telefonu akci neprovede znovu (`Actions::run`), takže
 * z jednoho stisku nevzniknou dvě hledání ani dva tahy.
 *
 * Otázka může jmenovat lidi a jako vstup příkazu je i v `action_invocations.input`, bez vazby na
 * člověka (ADR 0040).
 * Výmaz člověka smaže hledání celé firmy i s otázkami a vyprázdní vstupy téhle akce (krok
 * `assistant_derived_texts`, #298, #1570).
 *
 * Třída rizika: zápis bez dopadu ven (`Free`); strana zákazníka se do šuplíku řemeslníka neptá
 * nikdy (`CustomerNever`).
 */
final readonly class StartDrawerSearch implements Action, CustomerNever, ForgettableInput, Free
{
    public function __construct(
        public string $userId,
        public string $question,
        /** Jméno přihrádky, odkud se ptá; `null` = celý šuplík. */
        public ?string $section,
    ) {}

    public function handle(ActionContext $context): array
    {
        $userId = strtolower($this->userId);
        $search = DrawerSearch::query()->create(['user_id' => $userId, 'question' => $this->question, 'section' => $this->section]);
        // Databázová fronta je na stejném spojení: hledání a job se commitnou spolu, nebo vůbec.
        Bus::dispatch(new RunAssistantTurn($context->companyId(), DrawerSearchTurnSubject::NAME, $userId, AssistantMode::DrawerSearch));

        return ['search_id' => $search->id];
    }
}
