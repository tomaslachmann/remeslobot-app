// Údaje dokladu pod stranami (design sekce 19): data vlevo, platba vpravo, mezi linkami.
// Číslo účtu a VS jen když je `PrintedDocument` tiskne (platba na účet a typ dokladu je tiskne), jinak řádek chybí.
#import "../parts/theme.typ": *

#let facts(data) = block(
  width: 100%,
  inset: (y: 14pt),
  stroke: (top: 0.5pt + border, bottom: 0.5pt + border),
  grid(
    columns: (1fr, 1fr),
    column-gutter: gutter,
    row-gutter: 6pt,
    fact("Datum vystavení", data.dates.issued),
    fact("Způsob úhrady", data.payment.method),
    fact("Datum uskut. plnění", data.dates.taxable),
    fact("Číslo účtu", data.payment.account, strong: true),
    fact("Datum splatnosti", data.dates.due, strong: true),
    fact("Variabilní symbol", data.payment.variable_symbol, strong: true),
  ),
)
