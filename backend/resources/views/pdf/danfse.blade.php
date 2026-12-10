{{-- DANFSe v2.0 conforme NT 008 v1.0 (Sistema Nacional NFS-e): página única A4 retrato. Fontes: Arial
     é substituída pela métrica equivalente Helvetica (dompdf); conteúdo só do XML autorizado. --}}
<!DOCTYPE html>
<html lang="pt-BR"><head><meta charset="utf-8"><title>DANFSe {{ $d['id']['number'] }}</title>
<style>
@page { margin: 0.18cm; }
body { font-family: Helvetica, Arial, sans-serif; font-size: 7pt; color: #000; margin: 0; }
.page { border: 1pt solid #000; position: relative; }
.block { border-top: 0.5pt solid #000; padding: 1.5pt 3pt; }
.title { background: #f2f2f2; font-weight: bold; font-size: 7pt; text-transform: uppercase; padding: 1pt 3pt; border-top: 0.5pt solid #000; }
.grey { background: #f2f2f2; }
table { width: 100%; border-collapse: collapse; }
td { vertical-align: top; padding: 0.8pt 2pt; }
.l { font-weight: bold; font-size: 6pt; display: block; }
.idl { font-weight: bold; font-size: 7pt; text-transform: uppercase; display: block; }
.c { font-size: 7pt; }
.head td { vertical-align: middle; }
.h1 { font-size: 9pt; font-weight: bold; text-align: center; }
.red { color: #c00000; font-size: 9pt; font-weight: bold; text-align: center; }
.mun { font-size: 8pt; text-align: right; }
.small { font-size: 6pt; text-align: right; }
.logo { font-size: 13pt; font-weight: bold; border: 0.5pt solid #000; padding: 3pt 6pt; display: inline-block; }
.qr { width: 1.6cm; height: 1.6cm; }
.qrtext { font-size: 6pt; width: 4.2cm; }
.empty { font-weight: bold; text-align: center; padding: 2pt; }
.wm { position: absolute; top: 11cm; left: 2.5cm; font-size: 80pt; color: #a6a6a6; transform: rotate(-35deg); font-weight: bold; opacity: 0.55; }
</style></head><body>
<div class="page">
@if ($watermark)<div class="wm">{{ $watermark }}</div>@endif
<table class="head"><tr>
  <td style="width:22%"><span class="logo">NFS-e</span></td>
  <td style="width:48%"><div class="h1">DANFSe v2.0</div><div class="h1">Documento Auxiliar da NFS-e</div>
    @if ($d['homologation'])<div class="red">NFS-e SEM VALIDADE JURÍDICA</div>@endif</td>
  <td style="width:30%"><div class="mun">{{ $d['header']['municipality'] }}</div><div class="small">{{ $d['header']['amb_ger'] }}</div><div class="small">{{ $d['header']['tp_amb'] }}</div></td>
</tr></table>

<div class="block"><table><tr>
  <td style="width:38%"><span class="idl">Chave de Acesso da NFS-e</span><span class="c">{{ $d['key'] }}</span></td>
  <td><span class="idl">Número da NFS-e</span>{{ $d['id']['number'] }}</td>
  <td><span class="idl">Competência</span>{{ $d['id']['competence'] }}</td>
  <td><span class="idl">Data e Hora da Emissão da NFS-e</span>{{ $d['id']['processed_at'] }}</td>
  <td rowspan="3" style="width:4.3cm; text-align:center"><img class="qr" src="{{ $qr }}" alt=""><div class="qrtext">A autenticidade desta NFS-e pode ser verificada<br>pela leitura deste código QR ou pela consulta da<br>chave de acesso no portal nacional da NFS-e</div></td>
</tr><tr>
  <td><span class="idl">Número da DPS</span>{{ $d['id']['dps_number'] }}</td>
  <td><span class="idl">Série da DPS</span>{{ $d['id']['series'] }}</td>
  <td><span class="idl">Data e Hora da Emissão da DPS</span>{{ $d['id']['issued_at'] }}</td>
  <td><span class="idl">Emitente da NFS-e</span>{{ $d['id']['emitter_type'] }}</td>
</tr><tr>
  <td colspan="2"><span class="idl">Situação</span>{{ $d['id']['status'] }}</td>
  <td colspan="2"><span class="idl">Finalidade</span>{{ $d['id']['purpose'] }}</td>
</tr></table></div>

<div class="title grey">Emitente da NFS-e</div>
<div class="block grey"><table><tr>
  <td style="width:22%"><span class="l">CNPJ / CPF / NIF</span>{{ $d['emitter']['document'] }}</td>
  <td style="width:18%"><span class="l">Inscrição Municipal</span>{{ $d['emitter']['municipal_registration'] }}</td>
  <td style="width:20%"><span class="l">Telefone</span>{{ $d['emitter']['phone'] }}</td>
  <td><span class="l">Simples Nacional na Data de Competência</span>{{ $d['emitter']['simples'] }}</td>
</tr><tr>
  <td colspan="2"><span class="l">Nome / Nome Empresarial</span>{{ $d['emitter']['name'] }}</td>
  <td colspan="2"><span class="l">E-mail</span>{{ $d['emitter']['email'] }}</td>
</tr><tr>
  <td colspan="2"><span class="l">Endereço</span>{{ $d['emitter']['address'] }}</td>
  <td><span class="l">Município (IBGE)</span>{{ $d['emitter']['city'] }}</td>
  <td><span class="l">CEP</span>{{ $d['emitter']['zip'] }}</td>
</tr></table></div>

<div class="title">Tomador / Adquirente</div>
@if ($d['taker'])
<div class="block"><table><tr>
  <td style="width:22%"><span class="l">CNPJ / CPF / NIF</span>{{ $d['taker']['document'] }}</td>
  <td style="width:18%"><span class="l">Inscrição Municipal</span>{{ $d['taker']['municipal_registration'] }}</td>
  <td style="width:20%"><span class="l">Telefone</span>{{ $d['taker']['phone'] }}</td>
  <td><span class="l">E-mail</span>{{ $d['taker']['email'] }}</td>
</tr><tr>
  <td colspan="2"><span class="l">Nome / Nome Empresarial</span>{{ $d['taker']['name'] }}</td>
  <td><span class="l">Município (IBGE)</span>{{ $d['taker']['city'] }}</td>
  <td><span class="l">CEP</span>{{ $d['taker']['zip'] }}</td>
</tr><tr><td colspan="4"><span class="l">Endereço</span>{{ $d['taker']['address'] }}</td></tr></table></div>
@else
<div class="block empty">TOMADOR/ADQUIRENTE DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e</div>
@endif

<div class="title">Destinatário da Operação</div>
@if ($d['recipient'])
<div class="block"><table><tr>
  <td style="width:22%"><span class="l">CNPJ / CPF / NIF</span>{{ $d['recipient']['document'] }}</td>
  <td colspan="2"><span class="l">Nome / Nome Empresarial</span>{{ $d['recipient']['name'] }}</td>
  <td><span class="l">Endereço</span>{{ $d['recipient']['address'] }}</td>
</tr></table></div>
@elseif ($d['recipient_is_taker'])
<div class="block empty">O DESTINATÁRIO É O PRÓPRIO TOMADOR/ADQUIRENTE DA OPERAÇÃO</div>
@else
<div class="block empty">-</div>
@endif

<div class="title">Intermediário da Operação</div>
@if ($d['intermediary'])
<div class="block"><table><tr>
  <td style="width:22%"><span class="l">CNPJ / CPF / NIF</span>{{ $d['intermediary']['document'] }}</td>
  <td colspan="2"><span class="l">Nome / Nome Empresarial</span>{{ $d['intermediary']['name'] }}</td>
  <td><span class="l">Endereço</span>{{ $d['intermediary']['address'] }}</td>
</tr></table></div>
@else
<div class="block empty">-</div>
@endif

<div class="title">Serviço Prestado</div>
<div class="block"><table><tr>
  <td style="width:40%"><span class="l">Código de Tributação Nacional</span>{{ $d['service']['national_code'] }}</td>
  <td style="width:25%"><span class="l">Código de Tributação Municipal</span>{{ $d['service']['municipal_code'] }}</td>
  <td style="width:15%"><span class="l">Código NBS</span>{{ $d['service']['nbs'] }}</td>
  <td><span class="l">Local da Prestação</span>{{ $d['service']['place'] }}</td>
</tr><tr><td colspan="4"><span class="l">Descrição do Serviço</span>{{ $d['service']['description'] }}</td></tr></table></div>

<div class="title">Tributação Municipal (ISSQN)</div>
@if ($d['issqn_applicable'])
<div class="block"><table><tr>
  <td><span class="l">Tributação do ISSQN</span>{{ $d['issqn']['taxation'] }}</td>
  <td><span class="l">Município de Incidência do ISSQN</span>{{ $d['issqn']['incidence'] }}</td>
  <td><span class="l">Retenção do ISSQN</span>{{ $d['issqn']['retention'] }}</td>
  <td><span class="l">Valor do Serviço</span>{{ $d['issqn']['service_value'] }}</td>
</tr><tr>
  <td><span class="l">BC ISSQN</span>{{ $d['issqn']['base'] }}</td>
  <td><span class="l">Alíquota Aplicada</span>{{ $d['issqn']['rate'] }}</td>
  <td colspan="2"><span class="l">ISSQN Apurado</span>{{ $d['issqn']['value'] }}</td>
</tr></table></div>
@else
<div class="block empty">TRIBUTAÇÃO MUNICIPAL (ISSQN) - OPERAÇÃO NÃO SUJEITA AO ISSQN</div>
@endif

<div class="title">Tributação Federal</div>
<div class="block"><table><tr>
  <td><span class="l">IRRF</span>{{ $d['federal']['irrf'] }}</td>
  <td><span class="l">Contribuição Previdenciária - Retida</span>{{ $d['federal']['cp'] }}</td>
  <td><span class="l">CSLL - Retida</span>{{ $d['federal']['csll'] }}</td>
  @if ($d['federal']['show_pis_cofins'])
  <td><span class="l">PIS</span>{{ $d['federal']['pis'] }}</td>
  <td><span class="l">COFINS</span>{{ $d['federal']['cofins'] }}</td>
  @endif
</tr></table></div>

<div class="title">Tributação IBS / CBS</div>
<div class="block"><table><tr>
  <td><span class="l">CST</span>{{ $d['ibscbs']['cst'] }}</td>
  <td><span class="l">Classificação Tributária</span>{{ $d['ibscbs']['class'] }}</td>
  <td><span class="l">Localidade de Incidência</span>{{ $d['ibscbs']['place'] }}</td>
  <td><span class="l">Base de Cálculo</span>{{ $d['ibscbs']['base'] }}</td>
  <td><span class="l">IBS</span>{{ $d['ibscbs']['ibs'] }}</td>
  <td><span class="l">CBS</span>{{ $d['ibscbs']['cbs'] }}</td>
</tr></table></div>

<div class="title">Valor Total da NFS-e</div>
<div class="block"><table><tr>
  <td><span class="l">Valor do Serviço</span>{{ $d['totals']['service'] }}</td>
  <td><span class="l">Desconto Incondicionado</span>{{ $d['totals']['unconditional'] }}</td>
  <td><span class="l">Desconto Condicionado</span>{{ $d['totals']['conditional'] }}</td>
  <td><span class="l">Total das Retenções</span>{{ $d['totals']['withheld'] }}</td>
  <td><span class="l">Valor Líquido da NFS-e</span>{{ $d['totals']['net'] }}</td>
  <td class="grey"><span class="l">Valor Líquido + IBS/CBS</span>{{ $d['totals']['net_with_ibscbs'] }}</td>
</tr></table></div>

<div class="title">Informações Complementares</div>
<div class="block" style="min-height: 1.5cm">{{ $d['info'] }}</div>
</div>
</body></html>
