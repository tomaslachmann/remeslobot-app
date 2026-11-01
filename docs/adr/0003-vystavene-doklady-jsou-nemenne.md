# Vystavené doklady jsou neměnné a číslo se přiděluje atomicky

Doklad se dá libovolně upravovat jen jako koncept. Vystavením dostane číslo z číselné řady, zafixuje údaje odběratele i položky a od té chvíle se nesmí změnit ani smazat. Opravuje se jen dobropisem. Vyžaduje to zákon o DPH (uchování 10 let) a starý systém přiděloval čísla bez zámku (SELECT + UPDATE), takže mohly vzniknout duplicity. Číslo se proto přiděluje uvnitř transakce se zámkem číselné řady. Neměnnost se týká obsahu dokladu, ne jeho přiřazení k zakázce.
