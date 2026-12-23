@extends('pdf.layout')
@section('title', 'Лист бюджета')
@section('content')
<h1>{{ $title }}</h1>
<p class="meta">{{ $recorded }}</p>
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

<h2>Лист, ₽</h2>
@php
    $columns = 3 + ($balances ? 2 : 0) + ($movement ? 2 : 0) + ($balances && $movement ? 1 : 0);
    $nameWidth = 100 - ($columns - 1) * 10.5;
@endphp
<table>
<thead>
<tr>
<th style="width: {{ $nameWidth }}%">Конверт</th>
@if ($balances)
<th class="num" style="width: 10.5%">Остаток наличными</th>
<th class="num" style="width: 10.5%">Остаток в банке</th>
@endif
@if ($movement)
<th class="num" style="width: 10.5%">Плюс</th>
@endif
@if ($balances && $movement)
<th class="num" style="width: 10.5%">Сумма</th>
@endif
@if ($movement)
<th class="num" style="width: 10.5%">Перенос в банк</th>
@endif
<th class="num" style="width: 10.5%">Итого наличными</th>
<th class="num" style="width: 10.5%">Итого в банке</th>
</tr>
</thead>
<tbody>
@foreach ($lines as $line)
@if ($line['group'])
<tr class="group"><th colspan="{{ $columns }}" style="padding-left: {{ 1.4 + $line['depth'] * 4 }}mm">{{ $line['name'] }}</th></tr>
@else
<tr>
<th style="padding-left: {{ 1.4 + $line['depth'] * 4 }}mm">{{ $line['name'] }}@if ($line['main']) <small>основной</small>@endif
@if ($line['note'] !== '')<br><small>{{ $line['note'] }}</small>@endif
</th>
@if ($balances)
<td class="num">@include('pdf.amount', ['a' => $line['cashStart']])</td>
<td class="num">@include('pdf.amount', ['a' => $line['bankStart']])</td>
@endif
@if ($movement)
<td class="num">{{ $line['plus'] }}</td>
@endif
@if ($balances && $movement)
<td class="num">{{ $line['sum'] }}</td>
@endif
@if ($movement)
<td class="num">@if ($line['transfer'] !== null)@include('pdf.amount', ['a' => $line['transfer']])@endif</td>
@endif
<td class="num">@include('pdf.amount', ['a' => $line['cashEnd']])</td>
<td class="num">@include('pdf.amount', ['a' => $line['bankEnd']])</td>
</tr>
@endif
@endforeach
</tbody>
</table>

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
<p>Руками делать ничего не нужно.</p>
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
