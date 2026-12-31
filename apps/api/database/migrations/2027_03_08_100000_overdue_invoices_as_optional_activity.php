<?php

use App\Support\Database\DefaultActivityAgreement;
use Illuminate\Database\Migrations\Migration;

/** Hlídání faktur po splatnosti jde vypnout dohodou (#2540): stávající firmy ho dostanou zapnuté. */
return new class extends Migration
{
    public function up(): void
    {
        $this->agreement()->write();
    }

    /** Zapomene i to, že si řemeslník hlídání vypnul; po novém běhu ho má zase zapnuté. */
    public function down(): void
    {
        $this->agreement()->remove();
    }

    private function agreement(): DefaultActivityAgreement
    {
        return new DefaultActivityAgreement('overdue_invoices', 'Hlídej mi faktury po splatnosti.');
    }
};
