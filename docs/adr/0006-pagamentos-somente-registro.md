# ADR-0006 — Pagamentos apenas registrados pelo caixa

**Status:** aceita (2026-12-07) — decisão de escopo do produto.

## Decisão
- Não há integração com Pix, cartão de crédito ou débito. O caixa **registra** a forma informada.
- Formas de pagamento configuráveis por unidade. Telas e recibos dizem "forma informada pelo caixa";
  nunca sugerem confirmação bancária.
- Campo opcional de referência (NSU da maquininha / final do identificador do Pix) para conferência manual.
  Nenhum dado de cartão é armazenado.
- Controle vem de: fechamento de caixa **por forma** (esperado × informado/contado, diferença com justificativa),
  abertura/sangria/reforço, comanda paga imutável (correção = estorno/ajuste com motivo), troca de forma de
  pagamento com permissão especial e auditoria, relatório de exceções por operador.
