<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<title>@yield('title')</title>
<style>
@page { margin: 13mm 12mm 16mm 12mm; }
body { font-family: "DejaVu Sans", sans-serif; font-size: 9pt; line-height: 1.15; color: #000; }
h1 { font-size: 14pt; margin: 0 0 2mm; }
h2 { font-size: 11pt; margin: 4mm 0 1.5mm; page-break-after: avoid; }
p { margin: 0 0 2mm; }
p.meta, p.hint { font-size: 8pt; color: #333; }
ul, ol { margin: 0 0 2mm; padding-left: 6mm; }
li { margin-bottom: 0.8mm; }
table { width: 100%; border-collapse: collapse; table-layout: fixed; margin-bottom: 2mm; }
th, td { border: 0.5pt solid #555; padding: 0.8mm 1.3mm; vertical-align: top; text-align: left; font-weight: normal; word-wrap: break-word; }
thead th { font-weight: bold; background: #e9e9e9; }
tfoot th, tfoot td { font-weight: bold; }
.num { text-align: right; }
tr { page-break-inside: avoid; }
tr.group th { font-weight: bold; background: #f4f4f4; }
small { font-size: 7.5pt; color: #333; font-weight: normal; }
td.words { padding-left: 2.5mm; }
table.facts { width: auto; table-layout: auto; }
table.facts th, table.facts td { border: 0; padding: 0.6mm 6mm 0.6mm 0; }
table.facts th { color: #333; }
table.tiles td { width: 25%; padding: 2mm; }
table.tiles .value { font-size: 12pt; font-weight: bold; }
td.write, th.write { height: 6mm; }
.line { border-bottom: 0.5pt solid #555; height: 7mm; }
/* Короткий блок не разрывается между страницами. */
.keep { page-break-inside: avoid; }
</style>
</head>
<body>
@yield('content')
</body>
</html>
