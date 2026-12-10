# NFS-e Nacional — especificação técnica para PoC

Pesquisa de 09/12/2026. Escopo: integração direta do contribuinte com o governo, sem pagamentos, cobrança, custódia ou intermediação financeira. Não houve autenticação, download dos binários XSD/XLSX ou homologação real. Swagger não abriu nesta sessão; os paths do manual são confirmados documentalmente, mas o contrato HTTP exato da v1.02 deve ser verificado antes de programar o adapter.

## 1. Fontes e versões

- Portal produção (atualizado 09/12): https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual
- Homologação (08/12): https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/producao-restrita
- Endereços: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/apis-prod-restrita-e-producao
- NT009 1.02: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/rtc/nt-009-se-cgnfse-v1-02.pdf
- Implantação em 08/12 às 20h: https://www.gov.br/nfse/pt-br/noticias/releases-1-2-e-3-em-producao/
- Manual SEFIN: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/manual-contribuintes-emissor-publico-api-snnfse-v1.0-20250317.pdf
- Manual ADN contribuinte 1.1: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/manual-contribuintes-api-adn-snnfse-v1-1-20261103.pdf
- FAQ oficial, temas 17, 18, 19, 28: https://www.gov.br/nfse/pt-br/perguntas-frequentes/teste-do-perguntas
- Código de serviço: https://www.gov.br/nfse/pt-br/mei-e-demais-empresas/codigos-de-tributacao-nacional-nbs
- Simples Nacional: https://www.gov.br/nfse/pt-br/noticias/nfs-e-informa-diretrizes-sobre-a-obrigatoriedade-da-emissao-da-nfs-e-nacional-para-optantes-do-simples-nacional/
- DANFSe NT008: https://www.gov.br/nfse/pt-br/noticias/se-cgnfs-e-publica-nota-tecnica-no-008-2026-com-regras-para-emissao-do-danfse/
- Desativação DANFSe API em 03/08: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/atualizacoes-e-implantacoes?ambiente=producao&data=2026-07-01

Artefatos oficiais publicados (links identificados, binários ainda não inspecionados):
- XSD produção 1.02: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/esquemas-xsd-v1.02-20261208.zip
- Anexo I: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/anexo-i-sefin-adn-dps-nfse-snnfse-v1.02-20261208.xlsx
- Anexo II: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/anexo-ii-sefin-adn-pedregevt-evt-snnfse-v1.02-20261208.xlsx
- XSD homologação: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/producao-restrita/esquemas-xsd-producao-restrita-20261208.zip

Primeira tarefa: baixar arquivos oficiais, registrar URL/data/hash SHA256, inventariar schemas/ordem/namespace/algoritmos/constraints, obter OpenAPI do Swagger (network inspector se necessário), fixar versões para fixtures e mapear diferenças 1.01/1.02. Não publicar arquivos de terceiros sem verificar licença. Ambiente e schema configuráveis separadamente; preferir 1.02. CNPJ alfanumérico: tratar identificadores e chaves como strings, derivar regras do XSD atual em vez de regex numérica antiga. Não usar hostname arbitrário por tenant.

## 2. Catálogo de serviços

Swagger homologação / produção:
- SEFIN: https://sefin.producaorestrita.nfse.gov.br/API/SefinNacional/docs/index / https://sefin.nfse.gov.br/v2/docs/index
- SEFIN 1.01 transitória: https://sefin.nfse.gov.br/SefinNacional/docs/index
- ADN: https://adn.producaorestrita.nfse.gov.br/docs/index.html / https://adn.nfse.gov.br/v2/docs/index.html
- ADN contribuinte: https://adn.producaorestrita.nfse.gov.br/contribuintes/docs/index.html / https://adn.nfse.gov.br/contribuintes/docs/index.html (portal lista este último para 1.01; confirmar distribuição em 1.02).
- Parâmetros: https://adn.producaorestrita.nfse.gov.br/parametrizacao/docs/index.html / https://adn.nfse.gov.br/parametrizacao/docs/index.html

Rotas relativas documentadas no manual:
| Método | Rota | Uso |
|---|---|---|
| POST | /nfse | DPS síncrona |
| GET | /nfse/{chaveAcesso} | XML autorizado |
| GET | /dps/{id} | chave vinculada |
| HEAD | /dps/{id} | existência |
| POST | /nfse/{chaveAcesso}/eventos | evento assinado |
| GET | /nfse/{chaveAcesso}/eventos | lista |
| GET | /DFe/{NSU} | distribuição ADN contribuinte |

Consultar convênio, serviço, alíquotas, regimes, benefícios e retenções no Swagger de parâmetros: manual anterior contém rotas duplicadas/ambíguas, não assumir paths sem validar. Confirmar case, base path, query params, campos JSON, códigos HTTP, limites, namespaces e regras de assinatura no OpenAPI e XSD 1.02. Não utilizar API municipal como software contribuinte.

Contrato conhecido v1 (referência secundária: https://github.com/nfse-nacional/nfse-php/blob/main/references/api-specs/production/prod-API-NFS-e-Sefin-Nacional-%28v1%29.json): JSON dpsXmlGZipB64 = base64(gzip(XML DPS assinado)); retorno idDps, chaveAcesso, nfseXmlGZipB64, tipoAmbiente, versaoAplicativo, dataHoraProcessamento, alertas/erros. Evento usa pedidoRegistroEventoXmlGZipB64 e eventoXmlGZipB64. Validar tudo na v1.02, sem assumir equivalência. Decode estrito, limitar bytes de resposta e expansão gzip, parse XML sem DTD/entidades externas/rede, verificar ambiente, emitente, ID e consistência do XML retornado. Não reserializar bytes assinados.

## 3. Identidade e autorização

Emissor habilitado conforme regime/legislação. ME/EPP Simples: Emissor Nacional obrigatório para competências desde 01/11/2026; demais casos validar habilitação. API usa certificado ICP-Brasil para mTLS e XMLDSig. Não confundir certificado TLS com assinatura XML; ambos precisam ser válidos e autorizados. A1 PKCS#12 é opção operacional, não obrigatoriedade exclusiva.

FAQ 17.7 e 28: software house pode assinar e transmitir com certificado próprio se cada cliente conceder procuração eletrônica NFS-e vigente pelo https://servicos.receitafederal.gov.br/. Emitente na DPS permanece cliente. Também cobre eventos e distribuição, sujeito à validação do governo. Funciona em homologação; sem autorização, E0718. Não presumir que procuração permite outras APIs ou movimentação financeira.

Implementar interface FiscalCredentialResolver com modo own_certificate e delegated_certificate. Primeiro provar com emitente autorizado; depois procuração e revogação antes de liberar escala. Guardar vínculo/escopo/validade/status e evidência; validar autorização antes de cada emissão, bloquear em revogação/erro, não reutilizar certificado de outro tenant. Certificado central tem blast radius alto: separar serviço de assinatura com autorização por CNPJ, segredos em cofre/serviço restrito, rotação, trilha e kill switch. A1 individual cifrado com chave segregada; arquivo temporário 0600 em tmpfs, limpeza finally, não registrar caminho/senha/conteúdo. TLS verify=true, sem redirects; allowlist de destinos, CA e relógio corretos. Sem credencial em browser, logs, backups abertos ou exportações.

## 4. Domínio e persistência

Mapear tabelas atuais antes de criar: fiscal_profiles (CNPJ/unidade, regime, município IBGE, série, ambiente, versão e modo credencial), fiscal_service_codes (cTribNac/municipal, NBS quando exigido, vigência), fiscal_dps_sequences (emitente/ambiente/série, transação e índice único), fiscal_documents (origem, competência, status, snapshot, idDps, chave, nNFSe, versão, hashes e referências privadas), fiscal_events, fiscal_attempts (metadados sanitizados), fiscal_distribution_cursors (ator/ambiente/NSU).
- Código 060101, item 06.01, é referência oficial para barbearia e correlatos; validar outros serviços, NBS, código municipal, ISS, retenções, IBS/CBS e classificação com contador.
- DPS tem série própria, número, data/competência, emitente, tomador quando necessário, local, serviços, valores, tributos. Não confundir pagador, tomador e cliente. Não condicionar emissão exclusivamente ao recebimento. Produtos vendidos separadamente exigem análise NF-e/NFC-e (escopo separado).
- Série API 00001–49999 (FAQ 18.1). Alocar série que não colida com emissor anterior; número transacional. ID DPS conforme XSD vigente; manual indica município, tipo inscrição, inscrição, série e número. nNFSe/chave gerados pelo governo, não pelo ERP. Nunca reutilizar número de nota cancelada.
- Salão-parceiro: validar cenários e documento fiscal com contador; não subtrair cota-parte por regra genérica. Snapshots e valores em centavos, conversão decimal exata.
- Separar registro financeiro de documento fiscal: cancelamento fiscal não estorna pagamento automaticamente e vice-versa. Respeitar competência fechada e ajustes/eventos posteriores sem adulterar versões históricas.

## 5. Implementação Laravel 13/PHP 8.4

Ações de domínio conforme AGENTS: PrepareFiscalDps, AllocateDpsSequence, SignFiscalDps, SubmitFiscalDps, RecoverFiscalDps, RegisterFiscalEvent, SyncFiscalDocuments, RenderDanfse. DTOs imutáveis, NationalNfseProvider + client SEFIN/ADN/parametrização e versões. Usar ext-dom/libxml, ext-openssl, ext-zlib, ext-curl; avaliar robrichards/xmlseclibs (ver versão compatível, manutenção, licença e vulnerabilidades; não implementar canonicalização manual). Laravel HTTP/Guzzle com opções cert/ssl_key, verify=true, connect timeout 10s e timeout 30s como defaults ajustáveis; sem retry automático de POST. XMLDSig enveloped segundo XSD/regras atuais; validar algoritmos/canonicalização exatos, referência ao Id e certificado. XSD local com imports resolvidos localmente; rejeitar DTD e XXE; validar antes/depois da assinatura conforme schema.

Estados internos draft, ready, queued, submitting, authorized, rejected, unknown, cancel_pending, cancelled, replaced. Job por tenant/documento, outbox transacional; lock com expiração e recuperação. Evitar manter transação SQL durante rede. Em timeout/5xx ou retorno ilegível: unknown; GET/HEAD DPS, consultar chave e XML, não criar novo número. Se não encontrado, avaliar atraso/consistência e somente retransmitir mesma DPS segundo regra do provedor, com controle explícito. Erro fiscal definitivo: corrigir dados com nova revisão; tratar ID conforme regras oficiais. Eventos também reconciliar antes de retry. Não usar fallback comercial enquanto emissão indeterminada.

Erros internos: fiscal_profile_incomplete (422), fiscal_certificate_invalid (422), fiscal_delegation_invalid (403), fiscal_schema_invalid (422), fiscal_document_duplicate (409), fiscal_submission_unknown (409), fiscal_event_not_allowed (409), fiscal_provider_unavailable (503), fiscal_environment_mismatch (409). Preservar códigos do governo sanitizados, sem PII em logs. Ex.: E0718 titularidade/procuração, E0010 faixa série, E2245 procuração ausente na distribuição. Confirmar detalhes atuais.

## 6. DANFSe e distribuição

CORREÇÃO da pesquisa anterior: API governamental do DANFSe foi desativada em 03/08/2026 (FAQ 17.8 e cronograma). Gerar PDF localmente a partir do XML autorizado conforme NT008 e atualizações; nunca inventar informações ou substituir XML oficial. Renderizador versionado, QR/chave conforme especificação vigente, comparação com Portal; estados de cancelamento vinculados ao evento oficial. Permitir download privado e pacote contábil.

ADN: GET /DFe/{NSU}, cursor persistente por CNPJ/CPF autorizado e ambiente; cnpjConsulta OU cpfConsulta conforme manual, não ambos. Importar notas e eventos deduplicados, transação de persistência antes de avançar cursor; respeitar limites e backoff oficial. Consulta por procuração ou matriz/filial autorizada conforme manual. Não usar NSU municipal; não importar documentos de terceiros não autorizados. Permitir XML de fornecedor via upload privado e conciliar com despesa. Nunca assumir que nota recebida significa pagamento realizado.

## 7. Entregas e testes

- 1.32a: aquisição de specs, matriz de campos obrigatórios por cenário, configuração e fixtures sintéticas, perfil fiscal.
- 1.32b: certificados, delegação, validação XML/assinatura e emissão/consulta em homologação.
- 1.32c: recuperação de timeout, eventos e substituição, distribuição.
- 1.32d: DANFSe, integração ao fechamento e segurança, piloto autorizado.
- 1.32e: avaliar NF-e/NFC-e em projeto separado (SEFAZ-ES) e rollout.

Critérios: certificado válido/expirado/revogado; procuração válida/ausente/revogada; tenant cruzado bloqueado; schema válido/inválido, CPF omitido quando permitido, CNPJ alfanumérico, serviço 060101, parceria regularizada validada, descontos, IBS/CBS por vigência, concorrência de série, timeout depois de autorização, recuperação sem duplicação, rejeição, cancelamento/substituição, XML e PDF coerentes, NSU repetido e crash, XXE/gzip bomb, falta de credencial, tentativa de emissão de produção em teste bloqueada. Validar casos reais em Produção Restrita com emitente autorizado; nenhuma emissão real, pagamento ou repasse iniciado pela PoC. Segurança/LGPD, testes Pest, Larastan/Pint e build web conforme AGENTS.

Bloqueios para homologação: obter XSD/OpenAPI oficiais, certificado ICP-Brasil válido e emitente autorizado, definir procuração e política de segredos, confirmar parâmetros municipais/tributários com contador. Nenhum código ou credencial foi criado nesta pesquisa.
