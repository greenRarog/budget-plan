{{ $a['plan'] }}@if (($a['exact'] ?? null) !== null)<br><small>точно {{ $a['exact'] }}</small>@endif
@if (($a['remark'] ?? null) !== null)<br><small>{{ $a['remark'] }}</small>@endif
