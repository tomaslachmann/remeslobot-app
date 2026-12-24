{{-- Seznam (`ListBlock`): odrážky, nebo čísla (`ordered`). --}}
@php($tag = $slots['ordered'] ? 'ol' : 'ul')
<{{ $tag }}>
    @foreach ($slots['items'] as $item)
        <li>{{ $text($item) }}</li>
    @endforeach
</{{ $tag }}>
