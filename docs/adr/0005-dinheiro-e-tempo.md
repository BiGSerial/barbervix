# ADR-0005 — Dinheiro, datas e identificadores

**Status:** aceita (2026-12-07)

- **Dinheiro:** inteiro em centavos (`bigint`), moeda BRL. Arredondamento de rateios (ex.: desconto geral
  dividido entre itens) pelo método do maior resto, garantindo que a soma das partes = total.
- **Datas:** `timestamptz` gravado em UTC. Cada unidade tem fuso IANA (`units.timezone`); horários de
  expediente são definidos em hora local da unidade e convertidos no servidor.
- **Hora do servidor é a referência.** Hora do dispositivo só é guardada como informação (offline).
- **IDs:** UUID v7 (ordenáveis, geráveis no cliente para operações offline idempotentes, sem expor
  contagem/sequência).
- **Idempotência:** operações de fila, pagamento e fechamento aceitarão `Idempotency-Key` (a partir da 1.4).
