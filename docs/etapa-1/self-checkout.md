# BarberVix Self-Checkout — integração externa de pagamentos

Decisão de produto de 2026-12-09: permitir comunicação tecnológica com provedores externos, sem que a Vixforge receba, custodie, liquide, intermedeie recursos ou atue como credenciador/subcredenciador. Evolução da ADR-0006: caixa manual preservado; integração opcional após validação contratual e homologação. Documento de planejamento. Implementação: [1.33a](1.33-cobranca-externa.md) (simulador) e [1.33b–e](1.33b-mercadopago.md) (Mercado Pago, só mocks, não homologado).

## 1. Escopo e limites

Cada estabelecimento mantém contrato e conta próprios na operadora. Todo valor é liquidado pela operadora ao estabelecimento, não à Vixforge. Sem split, marketplace_fee/application_fee, comissão por transação, conta de pagamento, carteira, antecipação, saque, transferência bancária, acesso a PIN/CVV/PAN ou repasse a profissionais. A assinatura SaaS é separada. A aplicação envia solicitações de cobrança comercial em nome do estabelecimento autorizado; isso é mais que mera leitura e requer validação jurídica/contratual, não presumir dispensa regulatória só por não custodiar dinheiro. Reembolso financeiro por API fica fora do MVP; operador realiza na operadora e BarberVix registra/consulta o evento. Cancelamento de pedido ainda não pago é permitido. Não executar pagamentos de despesas, salários ou parceiros.

Primeiro provedor Mercado Pago, sem exclusividade. Oferecer configuração por CNPJ/organização/unidade/caixa; nenhum token da Vixforge utilizado como recebedor. Cliente pode manter maquininha compatível existente; modelos Point Smart/Pro e modo PDV conforme documentação e teste real. Sem prometer suporte universal. Caixa manual funciona independentemente do provedor. Sem cobrança adicional por integração como proposta comercial a validar; taxas normais da operadora variam por canal, produto, prazo e contrato. Confirmar gratuidade da API, condições ISV, custos de homologação, Pix/Point/Checkout e eventuais tarifas específicas com Mercado Pago antes do lançamento; não impor taxa estimada como fato.

## 2. Canais de pagamento

- Point Orders: crédito/débito e Pix/QR no terminal quando modelo/configuração oferecer. Enviar valor de comanda e terminal autorizado; cliente paga fisicamente. Não coletar dados de cartão no PWA. Confirmar tipo de pagamento e parcelas conforme capacidades.
- QR Code Orders: modelo dinâmico, QR único por transação, presencial, usar qr_data retornado; validar interoperabilidade com apps bancários/arranjos do produto. Não assumir que todo QR Mercado Pago é Pix copia e cola. Caixa/loja da conta comercial corretos.
- Checkout Transparente Orders: Pix no celular, usando código Pix copia e cola e QR retornados pelo provedor; não gerar código de cobrança por conta própria. Não exigir terminal. Validar que OAuth de terceiros sem split/fee é aceito para esse produto/conta e país; se não, manter desabilitado até alternativa homologada. Não habilitar cartões online no MVP. Campos do pagador conforme exigidos pelo provedor, distintos do CPF fiscal opcional quando admissível.
- Manual: dinheiro, cartão, Pix externo e demais formas atuais. Não marcar Pix como confirmado pelo provedor a partir de screenshot, declaração do cliente ou retorno do browser.

## 3. Referências técnicas oficiais consultadas em 09/12/2026

Base https://api.mercadopago.com; utilizar Orders API e não Payment Intents/QR legado.
- Point: https://www.mercadopago.com.br/developers/pt/docs/mp-point/overview
- Point processamento: https://www.mercadopago.com.br/developers/pt/docs/mp-point/payment-processing
- Point terminais: https://www.mercadopago.com.br/developers/pt/docs/mp-point/configure-terminal
- Referência Point: https://www.mercadopago.com.br/developers/pt/reference/in-person-payments/point/overview
- Criação Point: https://www.mercadopago.com.br/developers/pt/reference/in-person-payments/point/orders/create-order/post
- Webhooks Point: https://www.mercadopago.com.br/developers/pt/docs/mp-point/notifications
- QR dinâmico: https://www.mercadopago.com.br/developers/pt/docs/qr-code/payment-processing
- Referência QR: https://www.mercadopago.com.br/developers/pt/reference/in-person-payments/qr-code/overview
- Pix Checkout Orders: https://www.mercadopago.com.br/developers/pt/docs/checkout-api-orders/payment-integration/websites/pix
- Teste Pix: https://www.mercadopago.com.br/developers/pt/docs/checkout-api-orders/integration-test/pix
- OAuth: https://www.mercadopago.com.br/developers/pt/docs/security/oauth/creation
- Token: https://www.mercadopago.com.br/developers/pt/reference/authentication/oauth/_oauth_token/post
- Qualidade integração: https://www.mercadopago.com.br/developers/pt/docs/mp-point/integration-quality

Rotas a validar por canal e versão:
GET /terminals/v1/list; PATCH /terminals/v1/setup (modo PDV/STANDALONE, conforme docs); POST /v1/orders (type point, qr ou online conforme contrato); GET /v1/orders/{id}; POST /v1/orders/{id}/cancel; POST /v1/orders/{id}/events somente em simulação autorizada; POST /oauth/token. Obter catálogo de lojas/caixas, relatórios de liquidação/taxas e detalhes de transação conforme API do produto. Não presumir campos NSU, tarifa, parcela, liquidação ou Pix disponíveis em toda resposta. X-Idempotency-Key em operações exigidas, persistir chave por tentativa e payload. Validar contrato real e respostas de teste antes do adapter. Não utilizar refund/capture manual/transferências no MVP. Sem fee/split no payload. Não usar QR estático para afirmar associação automática à comanda.

## 4. Onboarding e segurança

Registrar aplicação de integração no portal Developers, validar necessidade de apps distintos por produto, programa ISV e termos. Proprietário com permissão específica escolhe conectar, OAuth authorization code + state aleatório único vinculado ao tenant/usuário/ambiente e PKCE quando suportado, HTTPS redirect exato, troca server-side, tokens cifrados com chave segregada, refresh concorrente e revogação. Nunca solicitar senha Mercado Pago nem expor token no browser, log, central em claro, exportação, PWA/offline. Verificar identidade da conta comercial autorizada, titular e relação com entidade fiscal; não permitir que callback escolha tenant arbitrariamente. Listar lojas/caixas/terminais e vincular somente recursos pertencentes à conta; evitar associação de terminal compartilhado entre tenants. Conectar/desconectar auditado, suspender novas ordens se autorização expirar; preservar conciliações e pendências. Confirmar transações em andamento antes de alterar modo ou desconectar.

Webhook: validar assinatura conforme documentação específica do tópico (x-signature/HMAC quando suportado), timestamps e replay; sempre buscar status pelo backend com credencial do comerciante correspondente e conferir conta, moeda BRL, valor, referência e ID da tentativa; não confiar no payload ou em callback do cliente como prova. Processar eventos duplicados e fora de ordem, persistir inbox sanitizada antes de ACK, jobs com tenant explícito, polling de contingência e alerta. Rate limit, timeouts, sem logs PII/tokens/QR válido, allowlist de hosts, proteção contra SSRF. Caso produto não ofereça assinatura verificável, usar notificação somente como sinal para consulta autenticada, sem confiar no corpo.

## 5. Jornada e fila de terminal

Profissional finaliza atendimento, recepção revisa/libera comanda, servidor congela itens/versão/total e verifica caixa aberto. Cliente acessa link assinado individual, curto, revogável e limitado à comanda (sem revelar outros clientes); autenticação adicional conforme risco, rate limit, proteção CSRF/replay, sem ID enumerável ou CPF em URL. Para self-checkout presencial exigir prova de presença/check-in recente ou token presencial rotativo autorizado pela unidade; não reutilizar geolocalização sem necessidade. Escolhe modalidade habilitada; servidor calcula saldo não pago, reserva tentativa. Para Point, selecionar terminal livre por unidade/caixa e mostrar nome/local, fila FIFO com expiração e cancelamento, reserva única em banco, sem duas ordens concorrentes por terminal. Estado terminal: available, reserved, busy, offline, unknown, disabled. Confirmar estado externo antes de liberar após timeout ou cancelamento pendente. Não enviar ordem automaticamente a cliente ausente; confirmar chamada/presença. Pix online não usa terminal; mostrar valor, recebedor, validade, copia e cola e status. Link ou código expirado não gera nova cobrança automaticamente.

Tentativa: requested, queued, reserved, submitting, pending, authorized/approved (mapeamento por canal a validar), rejected, cancel_requested, cancelled, expired, unknown; estados de devolução/chargeback registrados separadamente. Após ordem aceita, esperar confirmação autoritativa; não confundir created/at_terminal/pending com pago, aprovado com liquidado, cancelamento solicitado com cancelado. Em timeout após envio, manter unknown, recuperar por ID/referência e mesma chave de idempotência conforme contrato; não recriar em canal distinto nem permitir pagamento manual até verificar terminalidade ou resolução gerencial auditada. Não tratar expiração local como prova de ausência de pagamento. Fila e locks concorrentes; pagamentos tardios ou duplicados entram em exceção, não duplicam receita.

Somente backend cria recebimento único (índice por provedor/conta/ambiente/transação), baixa saldo e encerra comanda se integral, aplicando caixa e comissões existentes. Aprovação parcial ou valor divergente exige tratamento explícito; no MVP self-checkout solicita saldo integral, sem pagamento dividido simultâneo. Preservar caixa manual e pagamento dividido atual fora da tentativa ativa. Não baixar recebível antes de liquidação; registrar taxas e prazos previstos versus reais. Documento fiscal segue fato gerador/regras próprias, não depende de pagamento. Recibo de pagamento distingue manual de confirmado pela operadora. Não usar CPF fiscal para confirmar titular do cartão.

## 6. Implementação incremental

Interface ExternalCheckoutProvider com capabilities, connect/refresh/disconnect, listTerminals, configureTerminal, createOrder, getOrder, cancelPendingOrder, mapEvent e consulta de relatórios quando suportada. Adapters por canal Point/QR/Checkout Pix. Separar ProviderAccount e TerminalBinding, CheckoutAttempt, WebhookInbox, ExternalPaymentReference e ReconciliationEvent; mapear modelos existentes antes de migrar. IDs externos strings; centavos bigint, moeda BRL, UTC e data local, UUIDv7, isolamento por tenant e unidade, outbox transacional, nenhuma transação SQL aberta durante I/O remoto. Definir permissões manage_integrations, request_checkout, cancel_pending_checkout e review_payment_exception no RBAC existente. Feature flags por organização/canal, desativadas por padrão. Sem credencial real no repositório.

- 1.33a: ADR, prova de conceito OAuth, configuração de conta/loja/terminal, mock/sandbox e confirmação de modelo contratual e ausência de fee/split.
- 1.33b: Point Orders, integração com caixa e painel de terminais, recuperação e conciliação de aprovação.
- 1.33c: PWA self-checkout com link, presença, fila e reservas, expiração, manual preservado.
- 1.33d: QR dinâmico e Checkout Pix copia e cola como canais separados, validar OAuth/compatibilidade/fees; nenhum cartão online.
- 1.33e: relatórios de taxas, recebíveis e liquidação, conciliação com ledger/fechamento e portal contábil; eventos de estorno/chargeback externos.
- 1.33f: homologação e piloto autorizado, qualidade da integração, manual, LGPD/segurança, rollback para manual após drenar ordens, monitoramento.

Dependências: cadastro/ledger/recebíveis, regras de caixa e idempotência; pesquisa e PoC mock podem avançar sem modificar contratos atuais. Numeração proposta. Não realizar merge/deploy automático.

## 7. Erros e critérios de aceitação

BusinessRuleException: checkout_not_available (409), checkout_link_invalid (403/404), checkout_not_ready (409), checkout_amount_changed (409), provider_account_mismatch (403), provider_disconnected (409), terminal_busy (409), terminal_unavailable (409), checkout_already_pending (409), checkout_unknown (409), checkout_cancel_pending (409), checkout_amount_mismatch (409), provider_unavailable (503). Não revelar segredos nem dados de outros clientes.

Testar OAuth state/PKCE/replay e refresh concorrente, conta/terminal de outro tenant, link vencido ou de outra comanda, terminal offline, dois clientes concorrentes, duplo clique, chave idempotente, alteração de valor, webhook falso/duplicado/fora de ordem, confirmação via GET, timeout antes/depois de autorização, cancelamento pendente, Pix expirado e aprovação tardia, pagamento manual durante ordem ativa bloqueado, aprovação não liquidada, taxa real diferente, estorno/chargeback externo, fechamento com pendências e ausência de dados de cartão. Asserção de recebedor externo correto e ausência de fee/split, nenhuma operação de transferência ou reembolso financeiro. Pest, Larastan/Pint, React typecheck/lint/build, manual e segurança conforme AGENTS.md.

Bloqueios: credenciais de teste, conta comercial autorizada e terminal compatível (ou simulação oficial), contrato/ISV, tarifas e condições de cada produto, disponibilidade de OAuth sem split para Pix online, documentação atual de conciliação. Nenhum cadastro externo, contratação, pagamento, emissão ou teste real realizado neste levantamento.
