// Tabulka položek se stránkováním (požadavek zakladatele k #1450):
// - tabulka se láme přes strany a záhlaví se na každé straně opakuje;
// - řádek položky se nikdy nerozdělí;
// - poslední řádek a `tail` (u dokladu součty a platba) jsou jedna nedělitelná buňka přes všechny
//   sloupce: přejdou na další stranu celé, pod opakovaným záhlavím, a součty nikdy nezůstanou samy.
//
// Sloupec je slovník `(title, width, align, key)`, volitelně `strong: true`; hodnota je `row.at(key)`,
// `none` dá prázdnou buňku. Šířky čísel jsou pevné, aby vnořená mřížka posledního řádku seděla
// na sloupce tabulky; nezlomitelná čísla (#1449) se tak nezalomí, dlouhý název ano.
#import "theme.typ": *

#let item-cell(column, row) = {
  let value = row.at(column.key, default: none)
  align(column.align, if value == none { [] } else if column.at("strong", default: false) {
    text(weight: 600, value)
  } else { value })
}

#let items-table(columns, rows, tail: none) = {
  let widths = columns.map(column => column.width)
  let last-column = columns.len() - 1
  let inset = (x, y) => (
    left: if x == 0 { 0pt } else { 4pt },
    right: if x == last-column { 0pt } else { 4pt },
    y: 8pt,
  )
  let cells = row => columns.map(column => item-cell(column, row))
  let rule = table.hline(stroke: 0.5pt + hairline)

  set table.cell(breakable: false)
  set text(size: 11pt)
  table(
    columns: widths,
    stroke: none,
    inset: inset,
    table.header(
      ..columns.map(column => align(column.align, caption(column.title))),
      table.hline(stroke: 1pt + ink),
    ),
    ..rows.slice(0, calc.max(rows.len() - 1, 0)).map(row => (..cells(row), rule)).flatten(),
    table.cell(colspan: columns.len(), inset: 0pt, breakable: false, {
      if rows.len() > 0 {
        grid(columns: widths, inset: inset, ..cells(rows.last()))
        line(length: 100%, stroke: 0.5pt + hairline)
      }
      tail
    }),
  )
}
