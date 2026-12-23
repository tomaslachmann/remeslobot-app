// Tabulka (`TableBlock`) společnou tabulkou tištěných dokumentů: záhlaví se opakuje na každé straně a řádek se nedělí.
// Sloupce jsou stejně široké; klíč sloupce je jeho pořadí, protože řádek je seznam buněk.
#import "../parts/theme.typ": *
#import "../parts/items.typ": items-table
#import "../parts/printable.typ": uncovered

// Záhlaví se tiskne velkými písmeny (`caption`). Znak mikro zůstane malý vždy: jeho velká podoba je řecké velké mí, které
// vypadá jako M, takže by z „µm“ bylo „MM“. Malý zůstane i znak, jehož velkou podobu písma nemají; jinak by ho PDF/A
// nepovolilo a dokument by nevznikl.
#let column-title(title, width) = {
  let kept = title.clusters().filter(character => character == "\u{B5}" or upper(character).contains(uncovered)).dedup()
  if kept.len() == 0 { as-written(title, width: width) } else {
    show regex(kept.join("|")): lower
    as-written(title, width: width)
  }
}

#let render(slots, images) = items-table(
  slots.columns.enumerate().map(((index, title)) => (
    title: layout(region => column-title(title, region.width)),
    width: 1fr,
    align: left,
    key: index,
  )),
  slots.rows,
)
