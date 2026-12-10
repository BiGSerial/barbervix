<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>DRE {{ $month }}</title>
<style>
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; color: #111; }
  h1 { font-size: 15pt; margin: 0 0 4px; }
  .muted { color: #555; }
  table { width: 100%; border-collapse: collapse; margin-top: 12px; }
  td, th { padding: 5px 6px; border-bottom: 1px solid #ddd; text-align: left; }
  .right { text-align: right; }
  tr.total td { font-weight: bold; border-top: 1px solid #333; }
  .warn { margin-top: 12px; padding: 8px; border: 1px solid #c90; background: #fff8e6; }
  .foot { margin-top: 18px; font-size: 8pt; color: #555; }
</style>
</head>
<body>
<h1>DRE gerencial · {{ $month }}</h1>
<div class="muted">{{ $org }} · {{ $units }}</div>
<table>
  <tr><th>Conta</th><th class="right">Valor</th><th class="right">% do bruto</th></tr>
  @foreach ($lines as $l)
  <tr class="{{ $l['total'] ? 'total' : '' }}"><td>{{ $l['label'] }}</td><td class="right">{{ $l['label_value'] }}</td><td class="right">{{ $l['percent'] }}</td></tr>
  @endforeach
</table>
<table>
  <tr><th colspan="2">Fora do resultado</th></tr>
  @foreach ($outside as $o)
  <tr><td>{{ $o['label'] }}</td><td class="right">{{ $o['value'] }}</td></tr>
  @endforeach
</table>
@if (count($warnings) > 0)
<div class="warn">
  @foreach ($warnings as $w)<div>• {{ $w['message'] }}</div>@endforeach
</div>
@endif
<div class="foot">{{ $disclaimer }} Gerado em {{ $generated }} · BarberVix · Vixforge Softwares</div>
</body>
</html>
