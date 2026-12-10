@php /** @var array<string, mixed> $d */ @endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>Recibo {{ $d['code'] }}</title>
<style>
  @page { margin: 28mm 18mm 22mm 18mm; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; color: #1c1917; }
  header { position: fixed; top: -20mm; left: 0; right: 0; height: 14mm; border-bottom: 2px solid #8b1d2c; }
  footer { position: fixed; bottom: -15mm; left: 0; right: 0; font-size: 7.5pt; color: #78716c; border-top: 1px solid #e7e5e4; padding-top: 2mm; }
  h1 { font-size: 16pt; margin: 0 0 1mm 0; }
  h2 { font-size: 10.5pt; margin: 6mm 0 2mm 0; color: #8b1d2c; text-transform: uppercase; letter-spacing: 0.5pt; }
  .muted { color: #78716c; }
  .right { text-align: right; }
  table { width: 100%; border-collapse: collapse; }
  td, th { padding: 1.6mm 2mm; border-bottom: 1px solid #e7e5e4; vertical-align: top; }
  th { text-align: left; font-size: 8.5pt; color: #78716c; font-weight: normal; }
  .total td { font-size: 13pt; font-weight: bold; border-bottom: 2px solid #1c1917; }
  .box { border: 1px solid #d6d3d1; border-radius: 3mm; padding: 4mm; margin-top: 5mm; }
  .stamp { position: fixed; top: 95mm; left: 0; right: 0; text-align: center; font-size: 34pt; font-weight: bold; color: rgba(139, 29, 44, 0.16); transform: rotate(-18deg); }
  .sig img { height: 24mm; }
  .code { font-family: 'DejaVu Sans Mono', monospace; font-size: 8pt; word-break: break-all; }
</style>
</head>
<body>
<header>
  <table><tr>
    <td style="border:0;padding:0"><strong style="font-size:12pt">{{ $d['organization']['name'] }}</strong><br><span class="muted">{{ $d['unit']['name'] }}@if($d['unit']['address']) · {{ $d['unit']['address'] }}@endif</span></td>
    <td style="border:0;padding:0" class="right"><strong>Recibo {{ $d['code'] }}</strong><br><span class="muted">Emitido em {{ $d['issued']['at'] }}</span></td>
  </tr></table>
</header>
<footer>
  {{ $d['legal'] }}<br>
  Impressão digital do documento (SHA-256): <span class="code">{{ $hash }}</span> · Gerado pelo BarberVix · Vixforge Softwares
</footer>

@if($stamp)<div class="stamp">{{ $stamp }}</div>@endif

<h1>Recibo de pagamento de comissão</h1>
<p class="muted">{{ $d['organization']['legal_name'] }}</p>

<table>
  <tr><th style="width:32%">Profissional</th><td><strong>{{ $d['professional']['full_name'] ?? $d['professional']['name'] }}</strong>@if($d['professional']['full_name'] && $d['professional']['full_name'] !== $d['professional']['name']) <span class="muted">({{ $d['professional']['name'] }})</span>@endif</td></tr>
  <tr><th>Período dos serviços</th><td>{{ $d['period']['from'] }} a {{ $d['period']['to'] }}</td></tr>
  <tr><th>Serviços</th><td>{{ $d['services'] }} · produção (base) {{ $d['base'] }}</td></tr>
  <tr><th>Pagamento</th><td>{{ $d['payment']['method'] }} em {{ $d['payment']['paid_on'] }}@if($d['payment']['note']) · {{ $d['payment']['note'] }}@endif</td></tr>
  <tr><th>Emitido por</th><td>{{ $d['issued']['by'] }}</td></tr>
</table>

@if(! empty($d['service_items']))
<h2>Serviços</h2>
<table>
  <tr><th>Serviço</th><th class="right">Qtd.</th><th class="right">Base</th><th class="right">{{ $d['share_label'] ?? 'Comissão' }}</th></tr>
  @foreach($d['service_items'] as $s)
    <tr><td>{{ $s['name'] }}</td><td class="right">{{ $s['quantity'] }}</td><td class="right">{{ $s['base'] }}</td><td class="right">{{ $s['commission'] }}</td></tr>
  @endforeach
  <tr><td><strong>Total de serviços</strong></td><td class="right"><strong>{{ $d['service_quantity'] }}</strong></td><td class="right">{{ $d['base'] }}</td><td class="right"><strong>{{ $d['totals']['commission'] }}</strong></td></tr>
</table>
@endif

@if(! empty($d['consumption_items']))
<h2>Consumo de produtos</h2>
<table>
  <tr><th>Produto</th><th class="right">Qtd.</th><th class="right">Valor</th></tr>
  @foreach($d['consumption_items'] as $c)
    <tr><td>{{ $c['name'] }}</td><td class="right">{{ $c['quantity'] }}</td><td class="right">{{ $c['total'] }}</td></tr>
  @endforeach
  <tr><td><strong>Total de consumo</strong></td><td class="right"><strong>{{ $d['consumption_quantity'] }}</strong></td><td class="right"><strong>{{ $d['totals']['consumption'] }}</strong></td></tr>
</table>
<p class="muted" style="margin:3mm 0 1mm 0;font-size:8.5pt">Lançamentos de consumo</p>
<table style="font-size:8.5pt">
  <tr><th>Data e hora</th><th>Produto</th><th class="right">Qtd.</th><th class="right">Unitário</th><th class="right">Total</th></tr>
  @foreach($d['consumptions'] as $c)
    <tr><td>{{ $c['at'] }}</td><td>{{ $c['product'] }}</td><td class="right">{{ $c['quantity'] }}</td><td class="right">{{ $c['unit_price'] }}</td><td class="right">{{ $c['total'] }}</td></tr>
  @endforeach
</table>
@endif

<h2>Valores</h2>
<table>
  <tr><td>{{ $d['share_label'] ?? 'Comissão' }} liberada no período</td><td class="right">{{ $d['totals']['commission'] }}</td></tr>
  @foreach($d['lines'] as $l)
    <tr><td>{{ $l['kind'] }}: {{ $l['description'] }}</td><td class="right">{{ $l['amount'] }}</td></tr>
  @endforeach
  @if(isset($d['totals']['consumption']) && $d['totals']['consumption'] !== 'R$ 0,00')
    <tr><td>Consumo de produtos</td><td class="right">− {{ $d['totals']['consumption'] }}</td></tr>
  @endif
  <tr class="total"><td>Valor líquido recebido</td><td class="right">{{ $d['totals']['net'] }}</td></tr>
</table>

@if(count($d['days']) > 0)
<h2>Serviços por dia</h2>
<table>
  <tr><th>Data</th><th class="right">Serviços</th><th class="right">Base</th><th class="right">{{ $d['share_label'] ?? 'Comissão' }}</th></tr>
  @foreach($d['days'] as $day)
    <tr><td>{{ $day['date'] }}</td><td class="right">{{ $day['services'] }}</td><td class="right">{{ $day['base'] }}</td><td class="right">{{ $day['commission'] }}</td></tr>
  @endforeach
</table>
@endif

<div class="box">
  <p style="margin-top:0">{{ $d['declaration'] }}</p>
  @if($signature)
    <table class="sig"><tr>
      <td style="border:0;width:55%"><img src="data:image/png;base64,{{ $signature['image'] }}" alt="Assinatura"><br>
        <strong>{{ $signature['name'] }}</strong><br><span class="muted">Assinado eletronicamente em {{ $signature['at'] }}</span></td>
      <td style="border:0" class="muted">Código de verificação<br><strong style="font-size:12pt;color:#1c1917">{{ $signature['code'] }}</strong><br>
        <span class="code">{{ $signature['evidence'] }}</span></td>
    </tr></table>
  @elseif($dispute)
    <p><strong>Contestado pelo profissional em {{ $dispute['at'] }}:</strong> {{ $dispute['reason'] }}</p>
  @else
    <p class="muted">Aguardando a assinatura do profissional no aplicativo.</p>
  @endif
</div>
</body>
</html>
