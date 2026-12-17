<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Documents\Billing\BillingState;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Hlavička faktury ze šuplíku pro aplikaci (#2066), jak ji přečetl druh záznamu ({@see InvoicesRecordKind::read()}).
 * Částky jsou celá čísla v haléřích, ty kreslí aplikace; Báře jdou ve tvaru k vyslovení a z jejího pohledu se sem
 * nebere nic než adresy, číslo, odběratel, dny a stav. Co je jen pro aplikaci, je v bloku `app` záznamu.
 *
 * @property array{address: string, number: string, buyer: string|null, issue_date: string|null, due_date: string|null, billing_state: string, job: string|null, customer: string, app: array{payable_hellers: int, outstanding_hellers: int, currency: string, vat_payer: bool}} $resource
 */
final class DrawerInvoiceResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{address: string, number: string, buyer: string|null, issue_date: string|null, due_date: string|null, payable_hellers: int, outstanding_hellers: int, currency: string, vat_payer: bool, billing_state: string, job: string|null, customer: string} */
    public function toArray(Request $request): array
    {
        $invoice = $this->resource;
        $app = $invoice['app'];

        // Tvar pole bere kontrakt z inline `@var`: čtení druhu je pro něj jen pole bez typů.
        return [
            /** @var string */
            'address' => $invoice['address'],
            /** @var string */
            'number' => $invoice['number'],
            /** @var string|null */
            'buyer' => $invoice['buyer'],
            /** @var string|null */
            'issue_date' => $invoice['issue_date'],
            /** @var string|null */
            'due_date' => $invoice['due_date'],
            /** @var int */
            'payable_hellers' => $app['payable_hellers'],
            /** Zbývá zaplatit; záporné je přeplatek (zaplacená faktura opravená dobropisem), `billing_state` je pak `paid`. @var int */
            'outstanding_hellers' => $app['outstanding_hellers'],
            /** @var string */
            'currency' => $app['currency'],
            /** @var bool */
            'vat_payer' => $app['vat_payer'],
            /** @var BillingState */
            'billing_state' => $invoice['billing_state'],
            /** @var string|null */
            'job' => $invoice['job'],
            /** @var string */
            'customer' => $invoice['customer'],
        ];
    }
}
