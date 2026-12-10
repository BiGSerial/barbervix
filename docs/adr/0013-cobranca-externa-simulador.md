# ADR-0013 — Cobrança externa: fluxo no servidor com simulador antes da operadora

Status: aceito (1.33a). Data: 10/12/2026. Evolui a [ADR-0006](0006-pagamentos-somente-registro.md)
nos limites da [especificação Self-Checkout](../etapa-1/self-checkout.md).

## Contexto
A especificação pede validar contrato, OAuth, termos ISV e respostas reais do Mercado Pago antes de
escrever o adapter. Não há conta de teste, aplicação registrada nem contrato validado neste ciclo.

## Decisão
- Interface `CheckoutProvider` (criar, consultar, cancelar ordem; mapear situação). Único provedor
  implementado: **`SimulatedCheckoutProvider`**, rotulado "SIMULADOR" na API e na tela, recusado em
  produção mesmo com `CHECKOUT_SIMULATOR=true`. Não fala com operadora, não gera Pix nem cobrança.
- O **servidor** calcula o valor (total da comanda), cria a tentativa (uma pendente por comanda),
  chama o provedor fora da transação com chave de idempotência, e só baixa a comanda após **consultar**
  a situação — pelo mesmo `ManageCash::pay`, com `request_id` fixo da tentativa (sem duplicar receita).
- Enquanto pendente: sem pagamento manual, sem reabrir/cancelar a comanda. Aprovada após pedido de
  cancelamento: vale a confirmação. Pago mas comanda mudou ou caixa fechou: `exception` para revisão.
- Sem split, sem taxa por venda, sem repasse, sem dado de cartão, sem token no navegador.

## Pendente (homologação)
Adapter Mercado Pago (Orders API, Point/QR/Pix), OAuth por estabelecimento com tokens cifrados,
webhooks com verificação de assinatura, terminais e fila, link de self-checkout para o cliente
(1.33b–e). Nada disso foi implementado nem testado contra a operadora.
