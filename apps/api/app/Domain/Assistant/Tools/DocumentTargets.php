<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Drawer\Records\RecordAddress;
use App\Support\Tenancy\CompanyContext;

/**
 * Doklad, který nástroj řemeslníka myslí svým `document_id`: holé ID, nebo adresa záznamu (`invoices/…`, `credit_notes/…`).
 * Sdílí ho nástroje, které zákazníkovi pošlou něco o vystaveném dokladu (`resend_document`, `remind_invoice`).
 */
final class DocumentTargets
{
    /** ID dokladu z volání, nebo `null`, když v něm není. */
    public static function id(ToolCall $call): ?string
    {
        $given = $call->input['document_id'] ?? null;

        return is_string($given) ? RecordAddress::idOf($given) : null;
    }

    /** Zákazník dokladu z volání, kterého brána porovná se zákazníkem tahu; `null` bez dokladu. Čte ve firmě tahu. */
    public static function customer(ToolCall $call, AssistantTurn $turn): ?string
    {
        $id = self::id($call);

        return $id === null ? null : CompanyContext::run($turn->companyId, function () use ($id): ?string {
            $document = Document::query()->find($id);

            return $document === null ? null : DocumentCustomer::of($document);
        });
    }
}
