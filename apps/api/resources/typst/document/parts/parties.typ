// Strany dokumentu ve dvou sloupcích (design sekce 19). Strana má tvar `PrintedParty`: jméno, ulice,
// obec s PSČ, stát (jen zahraniční), IČO a DIČ; chybějící údaj se vynechá. `notes` jsou šedé řádky
// pod stranou, které dodá volající (např. „Není plátce DPH“, údaj o zápisu v rejstříku); tisknou se, jak
// jsou napsané, protože údaj o zápisu může být text od uživatele.
#import "theme.typ": *

#let party(label, data, notes: ()) = layout(region => {
  caption(label)
  v(6pt, weak: true)
  text(size: 13pt, weight: 700, as-written(data.name, width: region.width))
  set text(size: 10.5pt)
  for line in (data.street, data.city, data.at("country", default: none)) {
    if line != none and line != "" {
      linebreak()
      as-written(line, width: region.width)
    }
  }
  if data.at("ico", default: none) != none {
    linebreak()
    [IČO #data.ico]
  }
  if data.at("dic", default: none) != none {
    linebreak()
    [DIČ #data.dic]
  }
  for note in notes.filter(note => note != none) {
    linebreak()
    text(size: 10pt, fill: muted, as-written(note, width: region.width))
  }
})

#let parties(left, right) = grid(
  columns: (1fr, 1fr),
  column-gutter: gutter,
  left,
  right,
)
