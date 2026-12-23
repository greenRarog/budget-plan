@extends('pdf.layout')
@section('title', 'Отчёт по бюджету')
@section('content')
<h1>Отчёт: {{ $period }}</h1>
<p class="meta">{{ $bounds }} {{ $composed }}</p>

@if ($empty)
<p>Листов пока нет. Отчёт появится после первого листа.</p>
@else
<h2>Итоги</h2>
<table class="tiles">
<tr>
@foreach ($tiles as [$label, $value, $remark])
<td>{{ $label }}<br><span class="value">{{ $value }}</span>@if ($remark !== '')<br><small>{{ $remark }}</small>@endif</td>
@endforeach
</tr>
</table>

<div class="{{ count($sources) <= 12 ? 'keep' : '' }}">
<h2>Откуда пришло, ₽</h2>
@if ($sources === [])
<p>Поступлений не было.</p>
@else
<table>
<thead><tr><th style="width: 50%">Источник</th><th style="width: 30%">Что это</th><th class="num" style="width: 20%">Сумма</th></tr></thead>
<tbody>
@foreach ($sources as $row)
<tr><th>{{ $row['source'] }}</th><td>{{ $row['kind'] }}</td><td class="num">{{ $row['amount'] }}</td></tr>
@endforeach
</tbody>
<tfoot>
<tr><th colspan="2">Доход</th><td class="num">{{ $income }}</td></tr>
@if ($storageReturns !== null)
<tr><th colspan="2">Возвраты из хранения, в доход не входят</th><td class="num">{{ $storageReturns }}</td></tr>
@endif
</tfoot>
</table>
@endif
</div>

<h2>Выделено конвертам, ₽</h2>
@if ($allocation === [])
<p>Конверты не пополнялись.</p>
@else
<table>
<thead><tr><th style="width: 55%">Конверт</th><th style="width: 25%">Вид</th><th class="num" style="width: 20%">Выделено</th></tr></thead>
<tbody>
@foreach ($allocation as $row)
<tr><th>{{ $row['path'] }}{{ $row['name'] }}</th><td>{{ $row['type'] }}</td><td class="num">{{ $row['amount'] }}</td></tr>
@endforeach
</tbody>
<tfoot><tr><th colspan="2">Итого</th><td class="num">{{ $allocated }}</td></tr></tfoot>
</table>
@if ($released)
<p class="hint">Сумма с минусом — деньги, которые забрали из конверта и отдали другим.</p>
@endif
@endif

<div class="{{ count($stretches) <= 12 ? 'keep' : '' }}">
<h2>Потрачено, оценка, ₽</h2>
@if (!$known)
<p>Недостаточно данных. Расход считается между двумя пересчётами остатков: сколько было после одного листа и сколько оказалось на следующем. В этом периоде не закончился ни один такой отрезок.</p>
@else
<table>
<thead><tr><th style="width: {{ $found ? 50 : 70 }}%">Отрезок</th><th class="num" style="width: {{ $found ? 25 : 30 }}%">Потрачено</th>@if ($found)<th class="num" style="width: 25%">Неучтённый приход</th>@endif</tr></thead>
<tbody>
@foreach ($stretches as $stretch)
<tr><th>{{ $stretch['title'] }}@if ($stretch['skipped'] > 0)<br><small>не пересчитано мест: {{ $stretch['skipped'] }}</small>@endif</th><td class="num">{{ $stretch['spent'] }}</td>@if ($found)<td class="num">{{ $stretch['found'] }}</td>@endif</tr>
@endforeach
</tbody>
<tfoot><tr><th>Итого</th><td class="num">{{ $spent }}</td>@if ($found)<td class="num">{{ $foundTotal }}</td>@endif</tr></tfoot>
</table>
<p class="hint">Расход известен только за отрезок целиком, по дням он не делится. Отрезок показан в том периоде, где он закончился.@if ($found) Неучтённый приход — денег оказалось больше, чем по учёту; в доход он не входит.@endif
@if ($skipped) Расход непересчитанных мест попадёт в следующий отрезок.@endif</p>
@endif
</div>

<div class="{{ count($purposes) <= 12 ? 'keep' : '' }}">
<h2>Изъятия, ₽</h2>
@if ($purposes === [])
<p>Изъятий не было.</p>
@else
<table>
<thead><tr><th style="width: 50%">Назначение</th><th style="width: 25%">Вид</th><th class="num" style="width: 25%">Сумма</th></tr></thead>
<tbody>
@foreach ($purposes as $row)
<tr><th>{{ $row['purpose'] }}</th><td>{{ $row['kind'] }}</td><td class="num">{{ $row['amount'] }}</td></tr>
@endforeach
</tbody>
<tfoot>
<tr><th colspan="2">На хранение</th><td class="num">{{ $toStorage }}</td></tr>
<tr><th colspan="2">На целевые расходы</th><td class="num">{{ $toTarget }}</td></tr>
</tfoot>
</table>
@endif
</div>

<div class="keep">
<h2>Отложено</h2>
<table class="facts">
@foreach ($saved as [$label, $value])
<tr><th>{{ $label }}</th><td>{{ $value }}</td></tr>
@endforeach
</table>
<p class="hint">{{ $savedHint }}</p>
</div>

<div class="keep">
<h2>Баланс периода</h2>
<table class="facts">
@foreach ($balance as [$label, $value])
<tr><th>{{ $label }}</th><td>{{ $value }}</td></tr>
@endforeach
</table>
</div>

<h2>Листы периода</h2>
@if ($sheets === [])
<p>В этом периоде листов нет.</p>
@else
<ul>
@foreach ($sheets as $sheet)
<li>{{ $sheet }}</li>
@endforeach
</ul>
@endif
@endif
@endsection
