@extends('pdf.layout')
@section('title', 'Пустой бланк листа')
@section('content')
<h1>Лист бюджета</h1>
<p>Дата: ____ . ____ . ________ &nbsp;&nbsp;&nbsp; Вид: полная раскладка / быстрое пополнение / ревизия</p>
<p>Поступления (откуда, сколько, наличными или на карту):</p>
<div class="line"></div>
<div class="line"></div>

<h2>Лист, ₽</h2>
<table>
<thead>
<tr>
<th style="width: 26.5%">Конверт</th>
<th class="num" style="width: 10.5%">Остаток наличными</th>
<th class="num" style="width: 10.5%">Остаток в банке</th>
<th class="num" style="width: 10.5%">Плюс</th>
<th class="num" style="width: 10.5%">Сумма</th>
<th class="num" style="width: 10.5%">Перенос в банк</th>
<th class="num" style="width: 10.5%">Итого наличными</th>
<th class="num" style="width: 10.5%">Итого в банке</th>
</tr>
</thead>
<tbody>
@foreach ($lines as $line)
@if ($line['group'])
<tr class="group"><th colspan="8" style="padding-left: {{ 1.4 + $line['depth'] * 4 }}mm">{{ $line['name'] }}</th></tr>
@else
<tr>
<th style="padding-left: {{ 1.4 + $line['depth'] * 4 }}mm">{{ $line['name'] }}@if ($line['main']) <small>основной</small>@endif</th>
<td class="write"></td><td class="write"></td><td class="write"></td><td class="write"></td><td class="write"></td><td class="write"></td><td class="write"></td>
</tr>
@endif
@endforeach
@for ($i = 0; $i < $spare; $i++)
<tr class="spare"><th class="write"></th><td class="write"></td><td class="write"></td><td class="write"></td><td class="write"></td><td class="write"></td><td class="write"></td><td class="write"></td></tr>
@endfor
</tbody>
</table>

<p>Изъятия (из какого конверта, сколько, на что):</p>
<div class="line"></div>
<div class="line"></div>
<p>Заметка:</p>
<div class="line"></div>
@endsection
