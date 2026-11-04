# Číselníky ARES

`legal-forms.json` a `nace-2025.json` jsou snímky českých názvů z číselníků ARES `PravniForma` a `CzNace` zdroje `res` k 4. 11. 2026. Zdroj je [ARES: REST API – veřejné, verze 1.4](https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/v3/api-docs), operace `POST /ciselniky-nazevniky/vyhledat`. `czNace` v `EkonomickySubjekt` je klasifikace CZ-NACE 2025; nejde o výpis živnostenských oprávnění z RŽP ani o určení hlavní činnosti.

Z položek jsou použité české názvy a při opakovaném kódu nejnovější záznam s `platnostOd` nejpozději v den pořízení. Snímek záměrně obsahuje i právní formy s prošlou platností, které mohou mít starší subjekty. Snímek umožňuje vyhledání bez dalších dotazů a nezávisle na dostupnosti služby číselníků; při změně oficiálního číselníku je potřeba jej aktualizovat. Neznámý kód činnosti se vrací s názvem `null`, neznámá právní forma s `legal_form_name: null`.
