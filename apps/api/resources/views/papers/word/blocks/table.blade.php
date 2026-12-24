{{-- Tabulka (`TableBlock`): záhlaví se ve Wordu opakuje na každé straně. --}}
<table>
    <thead>
        <tr>@foreach ($slots['columns'] as $column)<th>{{ $text($column) }}</th>@endforeach</tr>
    </thead>
    <tbody>
        @foreach ($slots['rows'] as $row)
            <tr>@foreach ($row as $cell)<td>{{ $text($cell) }}</td>@endforeach</tr>
        @endforeach
    </tbody>
</table>
