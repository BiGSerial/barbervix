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

## Revisão 1.33b–e (10/12/2026)
Implementado o adapter **Mercado Pago** atrás de chaves desligadas por padrão, testado só com respostas
simuladas no formato da documentação oficial — **não homologado**. Ver [1.33b](../etapa-1/1.33b-mercadopago.md).
- `CheckoutProviders` escolhe por barbearia: Mercado Pago (integração ligada + conta ativa), senão simulador
  (fora de produção), senão nenhum. A tentativa guarda a conta usada.
- Pedido de cobrança como `OrderRequest` (chave de idempotência e corpo idênticos em toda repetição).
- Estados `queued` (fila/reserva) e `unknown` (gravado antes da chamada remota).
- Webhook só como sinal: assinatura verificada, rota central decide a barbearia, consulta autenticada decide o estado.
- Baixa confirmada pela operadora usa `ManageCash::pay(..., confirmedByProvider: true)`, que dispensa apenas
  a checagem de operador logado (webhook e autoatendimento não têm operador); todo o resto do caixa vale.
