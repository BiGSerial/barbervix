# ADR-0006 — Pagamentos externos: registro e integração tecnológica opcional

**Status:** aceita originalmente em 2026-12-07; revisão de escopo em 2026-12-09 aprovada pelo dono do produto. Em 10/12/2026 o adapter Mercado Pago foi implementado atrás de chaves desligadas e testado só com mocks ([1.33b](../etapa-1/1.33b-mercadopago.md)); **não homologado**.

## Decisão vigente

- O BarberVix não recebe, custodia, processa como operadora, liquida, intermedeia recursos, antecipa, transfere ou repassa dinheiro de terceiros. Não atua como credenciador/subcredenciador. Sem carteira, split, fee por transação ou conta de pagamento. Licença SaaS é relação comercial distinta.
- Caixa manual permanece padrão e independente de operadora: formas configuráveis, referência NSU/Pix opcional, comanda paga imutável, estornos e correções auditados, conferência por forma, abertura/sangria/reforço, relatório de exceções. Nunca armazenar PAN/CVV/PIN.
- Evolução autorizada: comunicação tecnológica opcional com conta e terminal do estabelecimento via OAuth; enviar ordem de cobrança comercial e consultar/cancelar pedido pendente. Pagador autoriza o pagamento no terminal ou app bancário. Provedor processa e liquida diretamente ao estabelecimento. Não habilitar reembolso financeiro, transferência ou repasse por API no MVP. Validar enquadramento e contrato antes de produção.
- Diferenciar forma informada manualmente, aprovação confirmada via consulta autenticada e liquidação efetiva. Não prometer confirmação bancária quando não houver evidência. Não iniciar nova ordem enquanto anterior indeterminada.
- Primeiro provedor Mercado Pago (Point, QR presencial e Pix Checkout), sujeito à homologação de cada canal, OAuth sem split/fee, custos e compatibilidade. Feature flags desligadas por padrão. Ver [Self-Checkout](../etapa-1/self-checkout.md).
- Integração fiscal independente; emissão ou cancelamento fiscal não aciona pagamento/reembolso.

## Histórico

A decisão original de 07/12/2026 restringia a solução ao registro manual sem qualquer comunicação com Pix/cartão. Em 09/12/2026 o dono aprovou o planejamento de integração externa sem trânsito de recursos pela Vixforge. A restrição anterior continua válida para funcionalidades atualmente entregues e para operações financeiras de saída. Não considerar a integração implementada até passar pelos gates de homologação.
