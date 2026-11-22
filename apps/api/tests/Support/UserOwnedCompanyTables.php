<?php

namespace Tests\Support;

/**
 * Firemní tabulky, jejichž řádky patří navíc jednomu uživateli firmy (`CompanyTable::ownedByUser`):
 * vedle běžných politik firmy mají restriktivní politiku vlastníka. Testy oddělení firem ji
 * u nich ověří jménem a tvarem.
 */
final class UserOwnedCompanyTables
{
    public const array TABLES = ['contact_syncs', 'contact_hashes', 'contact_privacy', 'contact_questions', 'conversation_entries', 'conversation_reads', 'conversation_change_sentences', 'conversation_summaries', 'drawer_searches'];
}
