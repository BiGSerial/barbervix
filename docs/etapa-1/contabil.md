# BarberVix Contábil — fundação funcional

Escopo aprovado pelo dono do produto em 2026-12-09. Especificação para implementação incremental; não representa funcionalidade entregue.

## Regra inegociável: somente gestão e registro

O BarberVix NÃO recebe, guarda, movimenta, intermedeia, cobra, liquida, antecipa ou repassa dinheiro de clientes, estabelecimentos ou profissionais. Não oferece carteira, conta de pagamento, adquirência, split financeiro ou fee por venda. O pagamento é processado pelo provedor externo e liquidado diretamente ao estabelecimento. A comunicação de ordens de cobrança autorizadas é prevista no [Self-Checkout](self-checkout.md), conforme revisão da ADR-0006. Comandas, recebíveis, comissões, cotas-partes, acertos e baixas são exclusivamente registros gerenciais de fatos externos; nenhum botão executa transferência de fundos pela Vixforge. A conciliação importa evidências externas e não movimenta dinheiro. Recibos internos não são comprovantes bancários nem documentos fiscais. Preservar ADR-0006. Eventual cobrança da licença do próprio software é relação comercial distinta, fora deste módulo.

## 1. Cadastro fiscal e contrapartes (1.24a)

- Reaproveitar clientes e profissionais existentes; identidade de contraparte por organização, com papéis múltiplos: cliente, pagador, tomador fiscal, fornecedor, colaborador, parceiro, sócio, credor/devedor. Não confundir cadastro com conta de login.
- Pessoa física: nome, CPF conforme finalidade. Pessoa jurídica: razão social, CNPJ, nome fantasia opcional. Endereço, município, inscrições e contatos quando necessários. CPF/CNPJ como texto, não PK; validar dígitos e formatos oficiais vigentes, inclusive CNPJ alfanumérico quando aplicável. Validação não comprova identidade.
- Distinguir beneficiário do serviço, pagador e tomador fiscal, inclusive pagamentos divididos. CPF não é prova de origem bancária. Comanda é origem operacional; extrato é evidência de liquidação. Consumidor não identificado permitido quando admissível; documento obrigatório apenas quando exigido pela operação, legislação ou política de crédito justificada. Nunca inventar documento.
- Cifrar documento e usar índice cego HMAC segregado por tenant/tipo, unicidade do documento não nulo; exibir mascarado, leitura integral com permissão específica e auditoria sem o valor. Não enviar a logs, TV, central, cache ou contingência offline. Resolver identificação necessária antes da emissão/fechamento aplicável.
- Migrar preservando IDs e histórico; não deduzir documentos ou mesclar homônimos. Manter snapshots fiscais históricos. Revisar retenção e inventário LGPD.

## 2. Registro financeiro e vínculos (1.24b–1.24c)

Cada movimento registra organização, unidade, entidade fiscal/CNPJ, natureza, valor em centavos, competência, data do fato, vencimento e liquidação quando aplicáveis, conta financeira, origem operacional, contraparte quando identificada, evidência, operador e vínculo com estorno original. Não registrar recebimento como confirmado pelo banco sem evidência. Reaproveitar comanda, caixa, contas a pagar/receber e acertos; projetar ledger idempotente sem duplicar reconhecimento. Plano de contas gerencial, centros de custo, contas caixa/banco/adquirente (representações de contas externas, não contas oferecidas pelo software). Transferências internas correlacionadas; aporte, empréstimo, sangria e recebimento de dívida não constituem automaticamente nova receita. Distinguir competência e liquidação. Preservar saldo inicial declarado e histórico, sem inventar dados.

Classificar vínculos por vigência: empregado, profissional-parceiro, locatário de cadeira, sócio, prestador ou pendente. Contratos, regras de cota-parte e snapshots por item. Separar comissões remuneratórias de cotas-partes de parceria, vales, retenções informadas, pró-labore e distribuição. Lei 13.352/2016: tratamento da receita própria condicionado à regularidade da parceria e validação contábil. Não aplicar exclusão tributária automaticamente. Não pagar profissional: registrar acerto efetuado externamente e recibo.

## 3. DRE e painel (1.25 revisada)

Movimento bruto do cliente, cota-parte dos parceiros, receita própria, venda de produtos e outras receitas reconhecidas por competência; custos de produtos/insumos, comissões de empregados, salários/encargos, despesas, tributos e taxas informados; resultado e margem. Não descontar cota-parte duas vezes. Não contabilizar compra de estoque e custo da venda em duplicidade. Relatório de caixa separado, por liquidação. Indicadores de pendências de custo e classificação; nunca inventar valores. Consolidar unidades autorizadas e separar pacotes por entidade fiscal.

## 4. Documentos e conciliação (1.27–1.28)

Anexar comprovantes, contratos, notas e extratos; armazenar privadamente, validar tipo/tamanho, hash, quarentena, autorização por tenant e download auditado. Não incluir CPF em nome de arquivo. Importar OFX/CSV com prévia, deduplicação, identificação de conta externa e período; XLSX e layouts de adquirentes após validação. Sugerir correspondências por data, valor e referência; confirmação humana, 1:N e N:1, tarifas, diferenças justificadas, reversão auditada. Sem acesso a credenciais bancárias; conciliação de ordens externas somente conforme Self-Checkout, sem transferências de fundos pela Vixforge. Revisar parcelamentos, recebimentos parciais e estornos.

## 5. Encerramento mensal (1.29)

Escopo por CNPJ, competência e unidades. Estados aberto, em conferência, encerrado, disponibilizado, validado pelo contador; devoluções registradas. Checklist de caixa, contingência offline, classificação, conciliação, documentos exigíveis, acertos e pendências. Separar bloqueios de avisos; contas a vencer corretamente registradas não impedem encerramento. Snapshot consistente e versionado, hash, trava concorrente; vedar alterações retroativas em API/jobs/offline. Liquidação atual de obrigação antiga continua permitida. Ajustes correntes ou reabertura excepcional pelo proprietário com motivo; preservar todas as versões.

## 6. Portal do contador e pacote (1.30–1.31)

Convite individual e revogável; contador pode atender múltiplos tenants, com vínculos, CNPJ/unidades e permissões explícitos. Somente consultar, exportar, validar e solicitar correções por padrão; não operar caixa nem alterar registros. Permissões granulares accounting.view/export/review/close/reopen e fiscal.document.view_full/manage, ajustadas ao RBAC existente. Acesso a documento completo apenas quando necessário, com auditoria. Notificar sem anexos pessoais por e-mail.

Pacote ZIP por CNPJ/competência/versão: resumo, DRE gerencial, receitas/despesas, caixa, contas, acertos, estoque, notas, extratos/conciliação e comprovantes pertinentes. PDF, CSVs individuais UTF-8 BOM e XLSX com abas; documento como texto, prevenção de formula injection; manifesto com versão, hashes e escopo. Sem dump integral, credenciais ou dados excedentes. Exportações por job isolado, armazenamento privado, links com validade, retenção definida e downloads auditados. Layouts Domínio/Alterdata/Fortes/Contmatic só após homologação com escritórios. Proposta comercial a avaliar: acesso do contador sem cobrança adicional.

## 7. Fiscal (1.32)

Cadastro fiscal por entidade, regime e vigência; serviços e produtos classificados, tomador, vínculo com comanda, documentos recebidos/emitidos, XML oficial e DANFSe renderizado conforme padrão vigente, cancelamento e substituição conforme aplicabilidade. NFS-e nacional conforme documentação vigente; NF-e/NFC-e em entrega própria. Integração fiscal não é integração de pagamentos. Homologação, credenciais isoladas, idempotência, consulta após timeout e estados pendente/autorizado/rejeitado/cancelado. Não presumir alíquotas nem emitir documento fictício. Sem apuração tributária oficial, escrituração, folha ou eSocial nesta fase.

## 8. Erros e critérios de aceitação

Erros de negócio via BusinessRuleException e API padrão:
- invalid_tax_identifier (422), duplicate_tax_identifier (409), counterparty_required (422), tax_identifier_required (422).
- financial_origin_required (422), invalid_financial_nature (422), duplicate_financial_event (409), invalid_contract_period (422).
- duplicate_statement_import (409), reconciliation_mismatch (422), period_has_blockers (409), period_closed (409), stale_closing_version (409), accounting_export_not_ready (409).
- Acesso negado entre tenants/unidades ou sem permissão: 403/404 conforme política existente. Não revelar documentos no erro.

Testar consumidor não identificado permitido, pagador distinto, CPF/CNPJ inválido/duplicado e isolamento, máscaras e ausência de PII em logs/cache, pagamento dividido, venda a prazo e liquidação sem receita duplicada, transferência própria/aporte sem DRE, estorno idempotente, parceria sem dupla dedução, fechamento concorrente, reabertura versionada, exportação mínima e revogação do contador. Nenhum teste dispara pagamento real; nenhuma operação do módulo contábil executa repasse ou transferência. Ordens externas seguem Self-Checkout. Regras no backend, centavos/UTC, auditoria transacional, documentação e manual atualizados conforme AGENTS.md.

## 9. Ordem de implementação

Preservar 1.23 concluída e contratos existentes. Executar 1.24a/b/c antes da finalização de 1.24 e 1.25, em entregas pequenas com testes; manter 1.26. Depois 1.27 documentos, 1.28 conciliação, 1.29 encerramento, 1.30 portal, 1.31 exportações, 1.32 fiscal. Antes de migrar, inventariar schema/actions, elaborar ADR de ledger e validar casos com contador. A numeração e detalhamento são propostas de execução, sem marcar código como concluído.

Especificação da integração direta: [NFS-e Nacional](nfse-nacional.md).
