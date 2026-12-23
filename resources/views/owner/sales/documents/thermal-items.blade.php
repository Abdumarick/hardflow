@foreach($rows as $row)
    @php
        $store = $sheet === 'collection';
        $values = $store
            ? array_map(fn ($key) => $qty($row[$key]), array_keys($columns))
            : [$qty($row['qty']).' '.$row['unit'], $money($row['price']), $money($row['discount']), $money($row['total'])];
    @endphp
    <table class="roll-item">
        <tr><td colspan="2">
            @if($store || $sheet==='order')<span class="box"></span>@endif
            <strong>{{ $row['name'] }}</strong> <small>{{ $row['sku'] }}{{ $store ? ' · '.$row['unit'] : '' }}</small>
        </td></tr>
        @foreach([[0,1],[2,3]] as $pair)
            <tr>
                @foreach($pair as $i)
                    <td>{{ $labels[$i] }} <span @if($i===($store ? 2 : 3)) class="emphasis" @endif>{{ $values[$i] }}</span></td>
                @endforeach
            </tr>
        @endforeach
    </table>
@endforeach
