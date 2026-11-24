// Konec dokladu pod poslední položkou: rekapitulace DPH, součty a blok platby (design sekce 19).
// Celé je to `tail` tabulky položek, takže se nikdy nerozdělí a přejde na další stranu i s poslední
// položkou. Bloky řídí data, ne druh dokladu:
// - rekapitulace jen když je (plátce, #1449);
// - základ a DPH v součtech jen když má doklad aspoň jeden řádek s daní; doklad jen s § 92e nebo
//   jen s osvobozeným plněním „DPH 0 Kč“ netiskne (koordinátor z review #1456);
// - zaokrouhlení hotovosti jen když je.
#import "../parts/theme.typ": *
#import "payment.typ": payment

#let recap-table(rows) = {
  set text(size: 10pt)
  table(
    columns: (1fr, 82pt, 72pt, 82pt),
    stroke: none,
    inset: (x, y) => (left: if x == 0 { 0pt } else { 4pt }, right: if x == 3 { 0pt } else { 4pt }, y: 5pt),
    align: (x, y) => if x == 0 { left } else { right },
    table.header(
      caption("Rekapitulace DPH"), caption("Základ"), caption("DPH"), caption("Celkem"),
      table.hline(stroke: 0.5pt + border),
    ),
    ..rows.map(row => (
      if row.vat_rate != none { row.vat_rate } else { text(fill: muted, row.label) },
      row.base,
      if row.vat != none { row.vat } else { [] },
      row.total,
    )).flatten(),
  )
}

#let sums-table(data) = {
  let taxed = data.recap.any(row => row.vat != none)
  let rows = (
    ("Základ daně", if taxed { data.sums.base }),
    ("DPH", if taxed { data.sums.vat }),
    ("Celkem", if data.sums.cash_rounding != none or taxed { data.sums.total }),
    ("Zaokrouhlení", data.sums.cash_rounding),
  ).filter(((label, value)) => value != none)
  if rows.len() > 0 {
    align(right, block(width: 200pt, {
      set text(size: 10.5pt)
      for (label, value) in rows {
        fact(label, value)
        v(5pt, weak: true)
      }
    }))
    v(10pt, weak: true)
  }
}

#let summary(data) = {
  v(16pt)
  if data.recap.len() > 0 {
    recap-table(data.recap)
    v(12pt)
  }
  payment(data, sums: sums-table(data))
}
