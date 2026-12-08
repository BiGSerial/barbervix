# ADR-0007 — Contingência sem internet

**Status:** aceita (2026-12-07); implementada na entrega 1.9 (`docs/etapa-1/1.9-offline-e-pwa.md`).

## Princípios
1. Primeira linha: internet reserva 4G com troca automática no roteador (recomendação operacional).
2. Offline o dispositivo **registra fatos assinados**; o servidor **revalida tudo** ao sincronizar.
   Itens offline aparecem como "pendente de confirmação".

## Escopo offline
Permitido: check-in pela recepção, encaixe, fila/chamada **somente pelo dispositivo da recepção**
(autoridade única, evita chamada dupla), início/fim de atendimento, comanda com tabela de preços em cache
(versão registrada; servidor recalcula), registro de pagamento em qualquer forma (ADR-0006).
Bloqueado: desconto, cortesia, estorno, troca de forma de pagamento, alteração de preço, cancelamento de
comanda paga, fechamento de caixa, liberação de comissão, check-in pelo app do cliente.

## Antifraude
- **Autorização offline** emitida online por dispositivo cadastrado: operadores, operações, teto de valor,
  validade de poucas horas; assinada pelo servidor.
- **Diário de eventos** com UUID por evento, contador sequencial, hash encadeado e assinatura com chave
  não exportável do dispositivo (WebCrypto). Lacunas, reordenação ou edição são detectadas.
- Hora do dispositivo não é confiável: registrar hora do dispositivo, desvio em relação ao servidor e
  sequência; implausível → revisão.
- Divergências nunca corrigidas em silêncio: fila de revisão do gerente; auditoria marca "registrado offline".
- Caixa não fecha com eventos pendentes ou divergências.
- Operador identificado por PIN contido na autorização offline (controle mais fraco; limitação documentada).

## Limitações (PWA/iOS)
Sem Background Sync no iOS (sincroniza com app aberto); PWA precisa estar instalada na tela inicial; desinstalar
com pendências perde dados (bloquear saída e alertar). Cache local mínimo (fila do dia, sem telefone/e-mail),
apagado após sincronizar/fim do dia.
