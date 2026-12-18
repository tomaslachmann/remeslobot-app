<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Tools\Calculate\Operations\CalculationOperations;
use App\Domain\Assistant\Tools\Calculate\Operations\Divide\DivideOperation;
use App\Domain\Assistant\Tools\Calculate\Operations\Multiply\MultiplyOperation;
use App\Domain\Assistant\Tools\Calculate\Operations\Subtract\SubtractOperation;
use App\Domain\Assistant\Tools\Calculate\Operations\Sum\SumOperation;
use App\Domain\Assistant\Tools\CalculateDate\Operations\CalendarOperations;
use App\Domain\Assistant\Tools\CalculateDate\Operations\Day\DayOperation;
use App\Domain\Assistant\Tools\CalculateDate\Operations\Difference\DifferenceOperation;
use App\Domain\Assistant\Tools\CalculateDate\Operations\Shift\ShiftOperation;
use App\Domain\Assistant\Tools\CalculateDate\Operations\WorkingDays\WorkingDaysOperation;
use App\Domain\Assistant\Tools\ProposeBankAccount\Operations\Add\AddOperation;
use App\Domain\Assistant\Tools\ProposeBankAccount\Operations\BankAccountOperations;
use App\Domain\Assistant\Tools\ProposeBankAccount\Operations\Remove\RemoveOperation;
use App\Domain\Assistant\Tools\RecordPerson\Operations\PersonOperations;
use App\Domain\Assistant\Tools\RecordPerson\Operations\PreferChannel\PreferChannelOperation;
use App\Domain\Assistant\Tools\RecordPerson\Operations\Record\RecordOperation;
use App\Domain\Assistant\Tools\RecordPerson\Operations\RemoveContact\RemoveContactOperation;
use App\Domain\Assistant\Tools\UpdateJobContact\Operations\Add\AddContactOperation;
use App\Domain\Assistant\Tools\UpdateJobContact\Operations\JobContactOperations;
use App\Domain\Assistant\Tools\UpdateJobContact\Operations\Remove\RemoveJobContactOperation;
use Illuminate\Support\ServiceProvider;

/**
 * Registry operací uvnitř nástrojů parťáka: počty `calculate`, kalendářní výpočty `calculate_date`, operace nad člověkem
 * `record_person`, nad kontakty zakázky `update_job_contact` a nad bankovním účtem firmy `propose_bank_account`. Vyčleněné z {@see TurnToolsServiceProvider}, který
 * přerostl strop délky (#525); hodnoty tagů ani chování registrů se nemění. Nová operace je nový modul v podsložce
 * `Operations` svého nástroje a registrace tady.
 */
final class TurnToolOperationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([SumOperation::class, SubtractOperation::class, MultiplyOperation::class, DivideOperation::class], AssistantServiceProvider::CALCULATIONS);
        CalculationOperations::bind($this->app, AssistantServiceProvider::CALCULATIONS);
        $this->app->tag([DayOperation::class, ShiftOperation::class, DifferenceOperation::class, WorkingDaysOperation::class], CalendarOperations::TAG);
        CalendarOperations::bind($this->app, CalendarOperations::TAG);
        $this->app->tag([RecordOperation::class, RemoveContactOperation::class, PreferChannelOperation::class], PersonOperations::TAG);
        PersonOperations::bind($this->app, PersonOperations::TAG);
        $this->app->tag([AddContactOperation::class, RemoveJobContactOperation::class], JobContactOperations::TAG);
        JobContactOperations::bind($this->app, JobContactOperations::TAG);
        $this->app->tag([AddOperation::class, RemoveOperation::class], BankAccountOperations::TAG);
        BankAccountOperations::bind($this->app, BankAccountOperations::TAG);
    }
}
