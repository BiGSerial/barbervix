# Handoff de desenvolvimento — BarberVix Contábil e Fiscal

Data de referência: 2026-12-09. Escopo aprovado: cadastro fiscal, rastreabilidade, módulo contábil e levantamento de integração direta NFS-e. Esta documentação é plano de implementação, não entrega funcional nem autorização para emitir documentos reais.

## Leitura obrigatória, em ordem

1. [AGENTS.md](../../AGENTS.md), [ADR-0006](../adr/0006-pagamentos-somente-registro.md), [ADR-0008](../adr/0008-banco-por-barbearia-e-subdominio.md), [ADR-0009](../adr/0009-credenciais-dos-bancos-e-exportacao.md).
2. [Roadmap](plano.md), [Financeiro existente](financeiro.md), [Fundação contábil](contabil.md).
3. [Comparação de APIs fiscais](fiscal-apis.md) e [NFS-e Nacional: especificação, fontes, endpoints, schemas, assinatura, credenciamento, eventos e PoC](nfse-nacional.md).
4. [Inventário LGPD](../lgpd/inventario.md), [Retenção](../lgpd/retencao.md), [Checklist de segurança](../seguranca/checklist.md).

Quando a especificação financeira antiga conflitar com a nova fundação contábil, documentar a resolução antes de codificar. Não marcar funcionalidades como concluídas sem testes. Não remover funcionalidades existentes nem reescrever a aplicação.

## Decisões de produto

- BarberVix é ERP vertical de barbearias, com módulos Gestão, Financeiro, Fiscal e Contábil; não é fintech.
- Nunca recebe, custodia, intermedeia, processa ou movimenta dinheiro dos clientes, profissionais ou estabelecimentos. Sem carteira, split financeiro, fee por venda, repasse automático ou antecipação. A comunicação de ordens de cobrança comercial externas foi autorizada no [Self-Checkout](self-checkout.md); o provedor processa e liquida diretamente ao estabelecimento. Recebimentos/baixas são registros de fatos externos. A assinatura do próprio software é uma relação comercial distinta.
- CPF/CNPJ disponíveis para contrapartes e documentos fiscais, protegidos por criptografia e índices cegos segregados. Distinguir cliente, pagador, tomador, fornecedor e beneficiário. Não exigir CPF de todo consumidor indistintamente; exigir conforme obrigação ou finalidade justificada. Documento não prova origem bancária.
- Todo movimento precisa de natureza, origem operacional e rastreabilidade; entradas não são necessariamente receita, saídas não são necessariamente despesa. Distinguir competência, vencimento e liquidação.
- Diferenciar salário/comissão de empregado, cotas-partes de parceria, aluguel de cadeira, aporte, empréstimo e outros vínculos; validar tratamento fiscal com contador. Preservar snapshots e estornos.
- Fechamento diário existente; acrescentar fechamento mensal por entidade fiscal/CNPJ, checklist, bloqueios, versão, exportação e trilha de auditoria. Portal do contador com convite revogável, escopo explícito, consulta e pedidos de correção, sem operar caixa. Acesso gratuito para contador é proposta comercial, não decisão de preço.
- Emissor direto NFS-e Nacional como primeira PoC; abstração FiscalProvider para eventual provedor comercial. Nenhuma contratação aprovada. NF-e/NFC-e de mercadorias é outra frente, sujeita a requisitos estaduais.

## Vixforge: formalização e autorização para emissão

Distinguir registro empresarial, credenciamento do contribuinte e autorização da software house.

- A programação e testes locais com fixtures e certificados de teste não dependem de abrir CNPJ da Vixforge. Não usar certificado sintético para tentar emitir no governo.
- Modelo certificado próprio: o cliente é emitente, utiliza certificado ICP-Brasil válido e atende ao credenciamento/autorizações aplicáveis. Não foi identificada, na documentação pesquisada do Emissor Nacional, exigência de cadastro especial da software house para essa modalidade. Confirmar requisitos vigentes antes do piloto.
- Modelo delegado: cliente permanece emitente; Vixforge, se formalizada e titular de certificado próprio autorizado, assina/transmite nos limites da procuração eletrônica NFS-e concedida individualmente pelo contribuinte no Portal de Serviços da Receita Federal (https://servicos.receitafederal.gov.br/). Confirmar tipo de certificado, poderes, vigência, revogação, titularidade e ambientes com FAQ/manual/Swagger atuais; não extrapolar a autorização a outros serviços. Sem poderes financeiros. Não presumir que a Vixforge já possui CNPJ, certificado, procuração ou credenciamento.
- Formalização comercial a tratar com contador: constituição/CNPJ, CNAE adequado ao desenvolvimento/licenciamento SaaS, inscrição municipal quando aplicável, regime tributário, contrato de licenciamento e tratamento de dados, emissão fiscal da própria Vixforge. Registro de marca INPI é medida de proteção distinta, não pré-requisito da API. Verificar requisitos próprios da SEFAZ-ES para NF-e/NFC-e; não presumir equivalência com NFS-e.
- Proposta técnica: abstrair ambos os modos de credencial, provar emissão em ambiente restrito com contribuinte autorizado e habilitar delegação somente após controles de segurança, autorização e revogação validados. Certificado central tem impacto entre clientes; usar cofre/serviço de assinatura restrito, allowlist, política por emitente, rotação, auditoria e bloqueio emergencial. Não coletar procuração ampla, não publicar credenciais, não registrar CPF ou chaves privadas em logs.

Referências: [documentação nacional vigente](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual), [FAQ oficial](https://www.gov.br/nfse/pt-br/perguntas-frequentes/teste-do-perguntas), [ambientes](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/apis-prod-restrita-e-producao), [serviço de emissão](https://www.gov.br/pt-br/servicos/emitir-nota-fiscal-de-servico-eletronica). Conferir atualização antes da homologação. A pesquisa de dezembro indica procuração eletrônica e layouts 1.01/1.02; não assumir que regras transitórias continuam válidas.

## Plano de execução

| Entrega | Resultado verificável |
|---|---|
| 1.24a | Inventário de schema e cadastros atuais, migração compatível, CPF/CNPJ e papéis, busca por documento, máscaras e autorização |
| 1.24b | ADR do ledger, plano de contas, contas externas, natureza, competência, origens/destinos e eventos idempotentes |
| 1.24c | Vínculos profissionais por vigência e separação de cotas-partes e comissões |
| 1.24 | Contas a receber, cartão/fiado e eventos sem receita duplicada |
| 1.25 | DRE gerencial e painel: movimento bruto, receita própria, cotas-partes e fluxo separado |
| 1.26 | Indicadores de atendimento (preservar escopo original) |
| 1.27 | Comprovantes e documentos privados, hash, autorização e retenção |
| 1.28 | Conciliação por importação de OFX/CSV, deduplicação e conferência humana |
| 1.29 | Encerramento mensal por CNPJ, bloqueio e versão preservada |
| 1.30 | Portal contábil com acesso multiempresa explicitamente concedido |
| 1.31 | ZIP versionado com PDF, CSV/XLSX, XML, extratos e manifesto; adaptadores contábeis após homologação de layouts |
| 1.32a | Obter e inspecionar XSD, anexos, OpenAPI e NT vigentes; mapa de campos, fixtures e perfil fiscal |
| 1.32b | Assinatura, mTLS, autorização, DPS, emissão e consulta em Produção Restrita |
| 1.32c | Estados indeterminados, recuperação, cancelamento/substituição e distribuição ADN |
| 1.32d | DANFSe local, segurança, integração com fechamento e piloto autorizado |
| 1.32e | Estudo separado NF-e/NFC-e e exigências SEFAZ-ES |

1.32a pode ser pesquisada em paralelo sem alterar os contratos financeiros; nenhuma integração real antes de cumprir os gates. Numeração proposta, ajustar ao estado atual do develop sem sobrescrever entregas de outros colaboradores.

## Critérios de aceite transversais

- API Laravel 13/PHP 8.4 e PostgreSQL 17, backend como única fonte de regras, UUID v7, centavos inteiros, UTC e datas locais por unidade, isolamento por banco e checagem de unidade/entidade fiscal; jobs reconstituem tenant com falha fechada.
- Migrações e backfill explícitos, dados desconhecidos continuam desconhecidos. Comanda paga e fechamento preservados; correções por estorno/revisão. Auditoria transacional sem dados pessoais ou segredos.
- Testar CPF/CNPJ inválidos, duplicados, CNPJ alfanumérico conforme norma vigente, consumidor sem identificação admissível, pagador distinto, aporte e transferência sem receita, pagamento dividido, fiado liquidado sem duplicação, cota-parte sem dupla dedução, permissão cruzada, reabertura concorrente, exportação e revogação.
- Fiscal: obter artefatos oficiais e hashes; validar contrato HTTP real da versão antes do adapter; assinatura XML conforme norma, validação XSD, TLS com verificação, sem XXE, limites gzip, série/número concorrentes, timeout com consulta antes de retransmitir, nenhuma troca de provedor em estado indeterminado, XML autorizado íntegro, PDF auxiliar conforme NT vigente e NSU deduplicado. Nunca usar produção em testes.
- Pest, Larastan/Pint, typecheck/lint/build React, revisão LGPD e segurança, manual com capturas de dados fictícios e atualização de API/ADRs/roadmap, conforme AGENTS.md.
- Nenhum código que transfira fundos pela Vixforge. Interface manual usa 'registrar recebimento externo', 'registrar baixa', 'registrar acerto'; canal integrado diferencia ordem pendente, aprovação e liquidação confirmada. Não sugerir liquidação bancária automática.

## Instrução de início

Usar o PR de documentação como referência. Conferir o estado atual de develop e reconciliar eventuais mudanças antes de iniciar nova branch feature. Começar pelo inventário e entrega 1.24a; registrar ADRs de decisões que afetem o modelo de dados e os contratos existentes. Implementar apenas escopo validado por entrega, sem merge ou deploy automático. Em paralelo, preparar a aquisição de documentação e PoC local da NFS-e. Relatar arquivos alterados, migrações, testes executados, pendências e riscos. Sem coautoria ou atribuição a agentes, conforme AGENTS.md.

## Gates pendentes (não resolvidos por este documento)

- Não foram inspecionados os binários XSD/XLSX nem o OpenAPI da v1.02 na pesquisa anterior. Obter diretamente do portal e validar versão e endpoints exatos; não copiar exemplos anteriores como contrato confirmado.
- Não há comprovação de certificado, CNPJ da Vixforge, contribuinte habilitado, procuração ou credencial de homologação. Sem esses itens, usar testes locais e mocks claramente identificados; não alegar homologação.
- Confirmar classificação, retenções, Simples/MEI, Salão-Parceiro, documentos obrigatórios, critérios de fechamento e layouts contábeis com contador antes de produção.
- Decidir política de cofre/assinatura, custos, preço do módulo, provedor comercial alternativo e requisitos de mercadorias. Nenhum fornecedor contratado, nenhum documento fiscal real emitido.

## Ampliação de escopo: Self-Checkout

Ler [Self-Checkout](self-checkout.md) e ADR-0006 revisada. Entregas 1.33a–f adicionadas ao roadmap: Point, QR presencial, Pix online e reconciliação; PoC isolada com mocks/sandbox, sem substituir o cadastro fiscal ou ledger. Nenhuma contratação nem integração real autorizada antes dos gates; caixa manual preservado.
