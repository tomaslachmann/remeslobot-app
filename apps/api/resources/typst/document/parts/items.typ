// Tabulka položek se stránkováním (požadavek zakladatele k #1450):
// - tabulka se láme přes strany a záhlaví se na každé straně opakuje;
// - řádek položky se nikdy nerozdělí;
// - poslední řádek a `tail` (u dokladu součty a platba) jsou jedna nedělitelná buňka přes všechny
//   sloupce: přejdou na další stranu celé, pod opakovaným záhlavím, a součty nikdy nezůstanou samy;
// - jen obsah vyšší než celá strana se zlomí, aby nic nepřeteklo pod patičku (review #1469).
//
// Sloupec je slovník `(title, width, align, key)`, volitelně `strong: true`; hodnota je `row.at(key)`,
// `none` dá prázdnou buňku. Záhlaví sází `column-label`, výchozí je `caption` (velká písmena).
// Šířky čísel jsou pevné, aby vnořená mřížka posledního řádku seděla na sloupce tabulky;
// nezlomitelná čísla (#1449) se tak nezalomí, dlouhý název ano.
#import "theme.typ": *

#let item-cell(column, row) = {
  let value = row.at(column.key, default: none)
  let strong = column.at("strong", default: false)
  align(column.align, if value == none { [] } else {
    text(weight: if strong { 600 } else { "regular" }, layout(region => as-written(value, width: region.width)))
  })
}

// Pojistka: obsah vyšší než strana (řádek, nebo poslední řádek se součty) se smí zlomit, aby nic
// nezmizelo pod patičkou. Běžný řádek je nedělitelný.
#let items-table(columns, rows, tail: none, column-label: caption) = layout(region => {
  let widths = columns.map(column => column.width)
  let last-column = columns.len() - 1
  let inset = (x, y) => (
    left: if x == 0 { 0pt } else { 4pt },
    right: if x == last-column { 0pt } else { 4pt },
    y: 8pt,
  )
  let cells = row => columns.map(column => item-cell(column, row))
  let rule = table.hline(stroke: 0.5pt + hairline)
  // Místo pod opakovaným záhlavím tabulky.
  let fits = body => measure(body, width: region.width).height < region.height - 40pt
  let row-cells = row => {
    let tall = not fits(text(size: 11pt, grid(columns: widths, inset: inset, ..cells(row))))
    cells(row).map(cell => table.cell(breakable: tall, cell))
  }
  let last = {
    if rows.len() > 0 {
      grid(columns: widths, inset: inset, ..cells(rows.last()))
      line(length: 100%, stroke: 0.5pt + hairline)
    }
    tail
  }

  set text(size: 11pt)
  table(
    columns: widths,
    stroke: none,
    inset: inset,
    table.header(
      ..columns.map(column => align(column.align, column-label(column.title))),
      table.hline(stroke: 1pt + ink),
    ),
    ..rows.slice(0, calc.max(rows.len() - 1, 0)).map(row => (..row-cells(row), rule)).flatten(),
    table.cell(colspan: columns.len(), inset: 0pt, breakable: not fits(last), last),
  )
})
