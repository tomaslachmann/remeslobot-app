// Seznam (`ListBlock`): odrážky, nebo čísla (`ordered`). Odrážka je znak, který písmo z repa má.
#import "../parts/theme.typ": *

#let render(slots, images) = layout(region => {
  let items = slots.items.map(item => as-written(item, width: region.width - gutter))
  if slots.ordered { enum(..items) } else { list(marker: [•], ..items) }
})
