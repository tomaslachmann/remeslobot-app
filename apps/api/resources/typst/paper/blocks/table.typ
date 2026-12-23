// Tabulka (`TableBlock`) společnou tabulkou tištěných dokumentů: záhlaví se opakuje na každé straně a řádek se nedělí.
// Sloupce jsou stejně široké; klíč sloupce je jeho pořadí, protože řádek je seznam buněk.
#import "../parts/theme.typ": *
#import "../parts/items.typ": items-table

#let render(slots, images) = items-table(
  slots.columns.enumerate().map(((index, title)) => (
    title: layout(region => as-written(title, width: region.width)),
    width: 1fr,
    align: left,
    key: index,
  )),
  slots.rows,
)
