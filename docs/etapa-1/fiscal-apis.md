# Levantamento de APIs fiscais — 2026-12-09

Objetivo: emissão e consulta de documentos fiscais da barbearia, sem receber, custodiar, intermediar, processar ou movimentar dinheiro. Nenhum fornecedor contratado; pesquisa documental, sem homologação executada.

## Alternativas

- Emissor Nacional NFS-e (SEFIN/ADN): integração direta para serviços abrangidos. Desde 01/11/2026, ME/EPP do Simples Nacional devem usar emissor nacional (Resolução CGSN 191/2026). Credenciamento, certificado, assinatura e validação de DPS conforme documentação; validar requisitos por emitente. Sem gateway comercial obrigatório. Não cobre operações exclusivamente de ICMS.
- Focus NFe: REST, NFS-e nacional e municipal, NF-e, NFC-e, recebimento de documentos e tokens por emitente, A1, ambientes separados. Preços públicos consultados: Solo R$94,90/100 documentos/1 CNPJ; Start R$119,90/3 CNPJs/100 documentos por CNPJ, R$39,90 por CNPJ adicional e R$0,11 por documento adicional; Growth R$572/4000 documentos/CNPJs ilimitados, R$0,125 por excedente. Emitidos e recebidos contam. Confirmar tributos e condições comerciais SaaS, custos e SLA antes de contratar.
- PlugNotas/TecnoSpeed: REST com documentação de NFS-e nacional, NF-e e NFC-e; cotação comercial e confirmação de cobertura/NT009 necessárias.
- ACBr API: documentação pública de NFS-e, NF-e, NFC-e e distribuição NF-e; verificar oferta comercial, onboarding e compatibilidade atual com padrão nacional/NT009.
- eNotas: acesso à API nos planos Business/Enterprise segundo central de ajuda; confirmar modalidade multiemitente, tipos fiscais, custos e compatibilidade atual.

## Direção técnica proposta

Começar pela prova de conceito direta da NFS-e nacional em Produção Restrita; comparar Focus como alternativa comercial e PlugNotas/ACBr como candidatos adicionais. Em 09/12/2026 a documentação oficial registra versões 1.01 e 1.02 em paralelo; testar a 1.02/NT009 e manter estratégia de versão conforme cronograma oficial. Não hardcode endpoint definitivo, layout, alíquota ou regra tributária. Para venda de mercadoria, estudar NFC-e/NF-e e credenciamento SEFAZ-ES, sem usar NFS-e indevidamente.

Interface interna FiscalProvider: capabilities, validateConfiguration, issue, query, cancel, downloadXml, downloadPdf, syncReceived; eventos e substituição conforme capacidade. NationalNfseProvider e eventual FocusNfeProvider. Credenciais e configuração por entidade fiscal/CNPJ/tenant, ambiente e versão; segredos cifrados, mTLS/certificado conforme exigência, monitorar expiração; A1 jamais em log, repositório, cliente web ou exportação. Revisar proteção e rotação com arquitetura existente.

Fluxo: comanda/evento fiscal → revisão/classificação e tomador → DPS/payload versionado → job idempotente → autorização/rejeição/estado indeterminado → consulta por identificador antes de repetir → XML oficial e DANFSe renderizado localmente conforme NT008 → pacote contábil. Operação fiscal não depende de recebimento efetivo nem da conclusão de pagamento: data do fato gerador e exigibilidade conforme regra validada. Nunca emitir automaticamente em duplicidade após timeout, nem trocar de provedor em estado indeterminado. Webhooks, quando disponíveis, autenticados e idempotentes; polling de confirmação. Sem emissão real nos testes.

PoC: empresa habilitada e autorização do titular, ambiente restrito, CPF/tomador opcional quando permitido, CNPJ alfanumérico, caso serviço/cota-parte validado pelo contador, emissão, rejeição, consulta, cancelamento, XML/DANFSe, duplicidade, timeout, isolamento entre empresas, certificados expirados, IBS/CBS e versões de schema. Nenhuma credencial ou contrato foi obtido; antes de produção validar classificação, parceria, regras de emissão, retenção e segurança.

## Fontes primárias

- https://www.gov.br/receitafederal/pt-br/assuntos/noticias/2026/agosto/simples-nacional-nfs-e-nacional-sera-obrigatoria-para-me-e-epp-a-partir-de-1o-de-novembro-de-2026
- https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual
- https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/apis-prod-restrita-e-producao
- https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/producao-restrita
- https://www.gov.br/nfse/pt-br/noticias/releases-1-2-e-3-em-producao/
- https://www.gov.br/pt-br/servicos/emitir-nota-fiscal-de-servico-eletronica
- https://doc.focusnfe.com.br/reference/nfse-nacional
- https://focusnfe.com.br/precos/
- https://docs.plugnotas.com.br/
- https://dev.acbr.api.br/docs/
- https://atendimento.enotas.com.br/hc/pt-br/articles/35773756727565-Quais-s%C3%A3o-os-planos-e-as-funcionalidades-oferecidas-pela-eNotas

## Especificação técnica detalhada

[NFS-e Nacional — integração direta](nfse-nacional.md): endpoints, procuração, autenticação, DPS, estados e PoC. A API do DANFSe foi desativada em 03/08/2026; não depender dela.
