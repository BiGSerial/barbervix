# ADR-0012 — NFS-e Nacional: integração direta, em fases, a partir do XSD oficial

Status: aceito (1.32a); revisado em 11/12/2026 (1.32b–d). Data: 10/12/2026.

## Contexto
ME/EPP do Simples devem emitir pelo padrão nacional desde 01/11/2026. A integração direta (SEFIN/ADN)
exige certificado ICP-Brasil (mTLS e XMLDSig), autorização do emitente (ou procuração eletrônica) e
homologação na Produção Restrita. Nada disso está disponível neste ciclo, e o contrato HTTP da v1.02
não foi conferido no Swagger oficial. Ver [nfse-nacional.md](../etapa-1/nfse-nacional.md).

## Decisão
1. **1.32a (feita):** perfil fiscal por CNPJ, sequência própria da DPS, montagem da DPS na ordem do
   XSD 1.02 e **validação local contra o XSD oficial** (pacote do gov.br com SHA-256 fixado). O
   resultado é um **rascunho**: sem assinatura, sem transmissão, rotulado "não é nota fiscal".
2. Os XSD **não** ficam no repositório (licença de redistribuição não verificada): o comando
   `barbervix:nfse-schemas` baixa e confere o hash.
3. Ambiente só **homologação** (`tpAmb=2`); produção recusada (`fiscal_environment_mismatch`).
4. Sem rateio inventado: comanda com produto e desconto/acréscimo geral fica bloqueada até o contador
   definir a regra; produtos não entram na NFS-e (NF-e/NFC-e é escopo separado, ver 1.32e).
5. Assinatura (1.32b), transmissão/recuperação/eventos (1.32c) e DANFSe local (1.32d) só depois de
   certificado, emitente autorizado e conferência do OpenAPI v1.02. Sem provedor comercial contratado.

## Consequências
- O ERP já produz DPS estruturalmente válidas e numeradas sem colisão; a parte que depende do governo
  fica isolada e explícita. Nenhuma nota é emitida; nenhum pagamento envolvido.
- Valores fixos usados (a confirmar na homologação): `tpEmit=1`, `finNFSe=0`, `indDest=0`,
  `indTotTrib=0`, local da prestação = município da empresa, tomador só quando identificado.

## Revisão de 11/12/2026 (1.32b–d)
- Construída a integração completa **atrás de chave desligada** (`NFSE_TRANSMISSION_ENABLED=false`;
  produção exige `NFSE_PRODUCTION_ENABLED`): certificado A1 cifrado com chave própria, XMLDSig no perfil
  do Manual Integrado (configurável), mTLS, transmissão em fila sem retry de POST, recuperação por
  consulta, cancelamento por evento, substituição por `subst`, distribuição por NSU e DANFSe local (NT 008).
- Testada só com certificados locais e `Http::fake` no formato dos contratos; **não homologada**.
- A regra "só comanda paga" virou "comanda concluída" (fato gerador do ISS é a prestação), com a
  comanda presa enquanto houver nota viva. IBS/CBS configurável pelo contador e exigido a partir de 01/2027.
- Detalhes, estados e pendências: [1.32b-nfse-transmissao.md](../etapa-1/1.32b-nfse-transmissao.md).
