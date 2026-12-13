// Odeslaná verze nabídky jako PDF/A-3b (#1457), vzhled jako faktura (rozhodnutí zakladatele 25. 11. 2026).
// Data skládá `Quotes/Pdf/PrintedQuote`: všechno už text pro člověka, šablona jen skládá. Společné části tištěných
// dokumentů jsou v `parts/` (odkazy na `document/parts`, renderer je zkopíruje jako soubory). Nabídka není daňový
// doklad: bez QR Platby, účtu, variabilního symbolu, ISDOC a rekapitulace DPH; plátce má v položkách cenu bez DPH,
// sazbu a základ, součty jsou základ, DPH a cena nabídky.
#import "parts/theme.typ": *
#import "parts/page.typ": document-page
#import "parts/head.typ": document-head
#import "parts/parties.typ": parties, party
#import "parts/items.typ": items-table

#let data = json("data.json")

#let columns = if data.vat_payer {
  (
    (title: "Položka", width: 1fr, align: left, key: "name"),
    (title: "Množ.", width: 46pt, align: right, key: "quantity"),
    (title: "J.", width: 44pt, align: left, key: "unit"),
    (title: "Cena bez DPH", width: 86pt, align: right, key: "unit_price_net"),
    (title: "Sazba", width: 40pt, align: right, key: "vat_rate"),
    (title: "Základ", width: 82pt, align: right, key: "base", strong: true),
  )
} else {
  (
    (title: "Položka", width: 1fr, align: left, key: "name"),
    (title: "Množ.", width: 50pt, align: right, key: "quantity"),
    (title: "J.", width: 44pt, align: left, key: "unit"),
    (title: "Cena/j.", width: 76pt, align: right, key: "unit_price"),
    (title: "Celkem", width: 82pt, align: right, key: "amount", strong: true),
  )
}

// Konec nabídky pod poslední položkou: součty, které data mají, cena nabídky a poznámky. Je to `tail` tabulky
// položek, takže se nikdy nerozdělí a nezůstane samo na straně.
#let summary = {
  v(16pt)
  let rows = (
    ("Základ daně", data.sums.base),
    ("DPH", data.sums.vat),
    ("Celkem", data.sums.total),
    ("Zaokrouhlení", data.sums.cash_rounding),
  ).filter(((label, value)) => value != none)
  align(right, {
    if rows.len() > 0 {
      block(width: 200pt, {
        set text(size: 10.5pt)
        for (label, value) in rows {
          fact(label, value)
          v(5pt, weak: true)
        }
      })
      v(10pt, weak: true)
    }
    text(size: 11pt, fill: muted, data.total_label)
    v(8pt, weak: true)
    text(font: display-font, weight: 800, size: 34pt, tracking: -0.02em, data.sums.payable)
    // Věty dodává kód (konstanty), ne uživatel, takže bez `as-written`; tečka nesmí viset za pravý okraj (`overhang`).
    for notice in data.notices {
      v(6pt, weak: true)
      text(size: 10pt, fill: muted, overhang: false, notice)
    }
  })
}

#show: document-page.with(
  title: data.title + " " + data.number,
  author: data.supplier.name,
  running: [#data.title · #as-written(data.job)],
)

#document-head(title: data.title, subtitle: as-written(data.job), number-label: "verze", number: data.number)
#v(28pt)
#parties(
  party("Dodavatel", data.supplier, notes: (data.supplier.vat_status, data.supplier.registry)),
  if data.customer != none { party("Zákazník", data.customer) },
)
#v(gutter)
#block(
  width: 100%,
  inset: (y: 14pt),
  stroke: (top: 0.5pt + border, bottom: 0.5pt + border),
  grid(
    columns: (1fr, 1fr),
    column-gutter: gutter,
    row-gutter: 6pt,
    fact("Datum odeslání", data.dates.sent),
    fact("Platí do", data.dates.valid_until, strong: true),
  ),
)
#v(gutter)
#items-table(columns, data.lines, tail: summary)
