@extends('pdf.layout')
@section('title', 'Лист бюджета')
@section('content')
<h1>{{ $title }}</h1>
@if ($note !== '')
<p>{{ $note }}</p>
@endif

@if ($receipts !== [])
<h2>Поступления</h2>
<ul>
@foreach ($receipts as $receipt)
<li>{{ $receipt }}</li>
@endforeach
</ul>
@endif

@foreach ($tables as $table)
<h2>{{ $table['title'] }}</h2>
@if ($table['lines'] === [])
<p>{{ $table['none'] }}</p>
@else
<table>
<thead>
<tr>
@foreach ($table['head'] as [$label, $width, $numeric])
<th @class(['num' => $numeric]) style="width: {{ $width }}%">{{ $label }}</th>
@endforeach
</tr>
</thead>
<tbody>
@foreach ($table['lines'] as $line)
@if ($line['group'])
<tr class="group"><th colspan="{{ count($table['head']) }}" style="padding-left: {{ 1.4 + $line['depth'] * 4 }}mm">{{ $line['name'] }}</th></tr>
@else
<tr>
<th style="padding-left: {{ 1.4 + $line['depth'] * 4 }}mm">{{ $line['name'] }}@if ($line['main']) <small>основной</small>@endif
@if ($line['note'] !== '')<br><small>{{ $line['note'] }}</small>@endif
</th>
@foreach ($line['cells'] as $cell)
<td @class(['num' => $cell['num'], 'words' => !$cell['num']])>@include('pdf.amount', ['a' => $cell])</td>
@endforeach
</tr>
@endif
@endforeach
</tbody>
@if ($table['total'] !== null)
<tfoot>
<tr>
<th>Всего</th>
@foreach ($table['total'] as $cell)
<td @class(['num' => $cell['num']])>@include('pdf.amount', ['a' => $cell])</td>
@endforeach
</tr>
</tfoot>
@endif
</table>
@endif
@endforeach
@if ($empty !== [])
<p class="hint">Конверты без денег: {{ implode(', ', $empty) }}.</p>
@endif

@if ($withdrawals !== [])
<h2>Изъятия</h2>
<ul>
@foreach ($withdrawals as $withdrawal)
<li>{{ $withdrawal }}</li>
@endforeach
</ul>
@endif

<div class="keep">
<h2>Итоги</h2>
<table class="facts">
@foreach ($facts as [$label, $value])
<tr><th>{{ $label }}</th><td>{{ $value }}</td></tr>
@endforeach
</table>
</div>

<h2>Что сделать руками</h2>
@if ($actions === [])
<p>{{ $noActions }}</p>
@else
<ol>
@foreach ($actions as $action)
<li>{{ $action }}</li>
@endforeach
</ol>
@endif
@if ($remarks !== [])
<ul>
@foreach ($remarks as $remark)
<li>{{ $remark }}</li>
@endforeach
</ul>
@endif
@endsection
