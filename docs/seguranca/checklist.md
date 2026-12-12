# Checklist de segurança e LGPD — por entrega

Marque cada item ao concluir uma entrega. Item não aplicável: escreva o porquê.

## Acesso e isolamento
- [ ] Todo endpoint novo está sob `auth:sanctum` + `ResolveOrganization` (ou justificativa por escrito).
- [ ] Permissão checada no servidor (FormRequest `authorize()` e/ou controller).
- [ ] Acesso à **unidade** checado (`canAccessUnit`) quando o recurso é da unidade.
- [ ] Teste de isolamento: recurso de outra organização/unidade → 404 e inalterado.
- [ ] Sem mass assignment: apenas campos explícitos; `organization_id`/`unit_id` nunca vêm do cliente.
- [ ] Rotas com `whereUuid` em parâmetros de ID.

## Regras e dados
- [ ] Regra de negócio somente em Actions; resposta traz valores calculados e `allowed_actions`.
- [ ] Operações que mexem em vários registros usam transação; concorrência tratada (trava/constraint).
- [ ] Operações repetíveis (fila, pagamento, fechamento) são idempotentes.
- [ ] Erros de regra com código estável (`BusinessRuleException`).

## Abuso e segredos
- [ ] Arquivos privados usam o disco central configurado; falha de gravação é explícita; bucket S3, quando ativado, não é público e seus segredos ficam fora do repositório.
- [ ] Limite de requisições em endpoints públicos/sensíveis.
- [ ] Nenhum segredo no repositório; novas variáveis documentadas em `.env.example`.
- [ ] `composer audit` e `npm audit` sem vulnerabilidades conhecidas (ou justificadas).

## Auditoria e logs
- [ ] Ações críticas auditadas na mesma transação, com antes/depois.
- [ ] Nenhum dado pessoal em logs, auditoria, notificações públicas ou painel.

## LGPD
- [ ] Novo dado pessoal registrado em `docs/lgpd/inventario.md` (finalidade, base sugerida, retenção, acesso).
- [ ] Coleta mínima; dado sensível cifrado quando cabível.
- [ ] Exposição mínima na API por perfil.
- [ ] Comunicação operacional separada de marketing (quando aplicável).

## Entrega 1.1 — revisão
Todos os itens acima revisados. Pendências registradas em `docs/etapa-1/1.1-fundacao.md` §9.

## Entrega 1.1b — revisão
- Upload de logo: tipo e tamanho validados, SVG recusado, dimensões checadas antes de decodificar,
  imagem regravada (sem metadados nem conteúdo oculto), nome de arquivo gerado no servidor, disco
  privado, servido com `Content-Type` fixo e `nosniff`, limite 5/min, só para membros da organização.
- Prévia de paleta e alteração de marca exigem `organization.manage` (testado).
- Preferências: lista fechada de valores, gravadas só para a própria pessoa (sem ID na rota, sem IDOR).
- Busca na equipe: curingas escapados; e-mail só por índice cego e só para quem vê e-mails.
- Cache: JSON da API continua `no-store`; exceção apenas para o logo versionado (`private, immutable`).
- Implantação: o host da SPA precisa permitir `geolocation=(self)` na `Permissions-Policy` para o botão
  "Usar minha localização atual" (a API mantém `geolocation=()`).
- `composer audit` e `npm audit` sem vulnerabilidades.

## Entrega 1.2 — revisão
- Todo recurso novo usa `BelongsToOrganization`. Unidade, profissional, serviço e cadeira de outra
  organização ou fora do acesso dão "não encontrado" (testado).
- Gerente com acesso restrito só altera preço e expediente das próprias unidades. O sync preserva as
  demais unidades, o que impede apagar dados de unidades que a pessoa não vê.
- Permissões separadas: recepção bloqueia horário, mas não lança férias nem mexe em expediente (testado).
- Sobreposição de expediente barrada na aplicação **e** no banco (`EXCLUDE USING gist`). Concorrência
  vira `schedule_overlap` 409.
- Limites: duração, intervalo, preço máximo, período de bloqueio (366 dias), tamanho da observação.
- Auditoria de preço, expediente, horário da unidade e folgas na mesma transação. Observação livre
  **não** vai para a auditoria.
- `composer audit` e `npm audit` sem vulnerabilidades.

## Entrega 1.3 — revisão
- Disponibilidade só no servidor. Criar e remarcar recalculam o horário dentro da transação; a
  dupla reserva é barrada no banco (`EXCLUDE USING gist` com `tstzrange`), testado também pulando a
  aplicação.
- Idempotência por `id` do cliente da API. Um id de outra pessoa dá `duplicate_id` e não revela o
  agendamento.
- Profissional vê só os próprios agendamentos (os demais dão 404) e nunca recebe telefone/e-mail.
  Horário em outra unidade aparece sem dados do cliente.
- Cliente: contato cifrado e índice cego com domínio próprio (`phone`). Busca parcial de telefone
  não existe de propósito. Contatos redigidos na auditoria.
- Limites: 5 serviços, 180 dias à frente, observação ≤200, paginação de clientes.
- Mensagens de validação em pt-BR (`lang/pt_BR/validation.php`). Antes apareciam as chaves internas.
- `composer audit` e `npm audit` sem vulnerabilidades.

## Entrega 1.4 — revisão
- "Chamar próximo" com `FOR UPDATE SKIP LOCKED` e índice único parcial (um chamado/atendimento por
  profissional). A dupla chamada é barrada no banco (testado).
- Idempotência: check-in repetido devolve a mesma passagem; chamada com o mesmo `request_id` devolve a
  mesma pessoa.
- Link público: token HMAC (chave do app, domínio `checkin|`), com validade. Não carrega dado pessoal
  e só dá acesso ao "Cheguei" daquele agendamento. A página mostra só o primeiro nome. Limite por link
  e por IP. Token adulterado ou vencido dá 404 sem revelar nada.
- Coordenadas: validadas, usadas no cálculo e descartadas. Não vão para banco, auditoria nem log.
- Profissional chama só para si; recepção não chama; transições conferidas no servidor por
  `allowed_actions`.
- Limitação registrada: localização do navegador pode ser falsificada. O raio é conveniência, e a
  recepção é a fonte confiável.
- `composer audit` e `npm audit` sem vulnerabilidades.

## Entrega 1.5 — revisão
- Pareamento da TV: código de 6 dígitos, 10 min, uso único, guardado como HMAC (chave do app). Limite
  de 5 tentativas/min por IP. O token do aparelho (64 caracteres aleatórios) é mostrado uma vez e
  guardado só como SHA-256. Novo código, desconectar ou desativar a tela revogam o token na hora.
- O token da TV só lê o estado do painel daquela tela (e o logo), sem acesso à API da equipe.
  Resposta mínima: nome reduzido, cadeira e profissional (configurável).
- Canais privados assinados pelo servidor: a equipe só na unidade a que tem acesso, a TV só no canal
  da própria unidade (testado). Eventos sem dado pessoal. O estado sempre vem da API, com as regras.
- Falha do servidor de tempo real é registrada em log sem dados pessoais e não desfaz nem bloqueia a
  operação (testado). O evento sai depois do commit.
- Segredos do Reverb no `.env` (fora do git). Em produção: chaves próprias, TLS (`wss`) e
  `allowed_origins` restrito ao domínio.
- `composer audit` e `npm audit` sem vulnerabilidades.

## Manual de uso (`docs/manual/`) — revisão
- As fotos vão para o repositório **público**. O roteiro `web/scripts/manual-capturas.mjs`:
  - só aceita endereço local (`localhost`/`127.0.0.1`);
  - entra só com os acessos de demonstração;
  - deve rodar sobre o banco recriado pelo seed (`migrate:fresh --seed`), com pessoas, telefones,
    códigos e valores fictícios.
- Nenhum segredo nas fotos:
  - a senha de demonstração (`demo12345`) já é pública no seed e no README;
  - o código de pareamento da TV não aparece (a foto é tirada antes de ele ser digitado);
  - o código de verificação do recibo é de um recibo de demonstração.
- Avisos passageiros (toasts) ficam fora das fotos.
- `playwright` entrou só como dependência de desenvolvimento do web (não vai para o build).
  `npm audit` sem vulnerabilidades.
- Bug encontrado ao fotografar e corrigido: a agenda do dia dava erro 500 quando um profissional
  tinha dois ou mais horários no dia, porque o profissional do agendamento era carregado sob demanda
  (`ProfessionalDay`). Coberto por teste de regressão em `AppointmentsTest`.

## Entrega 1.33a — revisão (cobrança externa com simulador)
- Simulador recusado em produção; rótulo SIMULADOR na API e na tela; sem chamada externa.
- Valor calculado no servidor; baixa só após consulta do backend (simular não paga — testado).
- Idempotência: uma tentativa pendente por comanda (índice parcial); baixa com `request_id` fixo; consulta repetida não duplica (testado).
- Pagamento manual, reabrir e cancelar bloqueados durante cobrança pendente (testado).
- Sem dado de cartão, token ou credencial; sem split/taxa/repasse. Auditoria de pedido, aprovação e encerramento.

## Entrega 1.33b–e — revisão (Mercado Pago: OAuth, Orders, webhook, fila, autoatendimento)
- Tudo desligado por padrão; produção exige segunda chave (testado); hosts oficiais em lista fechada, HTTPS, TLS verificado, sem redirecionamento, ids externos validados antes de ir para a URL.
- OAuth: `state` aleatório de uso único (hash no banco), preso a pessoa, barbearia e ambiente, 10 min; PKCE S256; troca no servidor; `live_mode` conferido; conta ligada a uma só barbearia (rota central). Testado: state reaproveitado → 403.
- Tokens cifrados com `CHECKOUT_TOKEN_KEY` (≠ APP_KEY), ocultos na serialização; renovação sob trava com rotação do refresh; recusa grava `expired` fora do rollback (testado).
- Sem `marketplace_fee`/`application_fee`/split no corpo (testado); sem chamada de reembolso/transferência no cliente HTTP.
- Webhook: HMAC-SHA256 do manifesto com `hash_equals`; inválido → 401 e registrado; duplicado ignorado (único por ordem+requisição); corpo nunca usado como verdade (testado: corpo "pago" não paga); barbearia vem da rota central, não do corpo; limite de 600/min por IP.
- Baixa só após consulta autenticada conferindo conta, BRL, referência e valor (divergência → `exception`, testado); `request_id` fixo da tentativa (sem duplicar receita).
- Nenhuma transação SQL aberta durante I/O remoto; `unknown` gravado antes da chamada; repetição com a mesma chave e o mesmo corpo (testado); maquininha reservada com `FOR UPDATE SKIP LOCKED` e `current_attempt_id` único.
- Autoatendimento: token de 43 caracteres, só o hash no banco, 15 min, revogado ao gerar outro e ao mudar a comanda; sem nome/telefone/e-mail do cliente na página (testado); ordem na maquininha só com confirmação de presença; limite por link e IP.
- QR e e-mail do Pix cifrados e apagados ao terminar; e-mail fora da auditoria (testado); `/api/` nunca no service worker.
- Permissão `checkout.integrations` separada (caixa sem acesso, testado).

## Entrega 1.32b–d — revisão (NFS-e: certificado, transmissão, eventos, distribuição, DANFSe)
- Transmissão desligada por padrão; produção exige segunda chave; hosts oficiais em lista fechada, HTTPS, TLS verificado, sem redirecionamento, tempo-limite e tamanho de resposta limitados (testado: host fora da lista não sai).
- Certificado A1 cifrado com chave própria (AES-256-GCM, `FISCAL_CERT_KEY` ≠ APP_KEY; testado que a APP_KEY não abre); senha nunca em log/auditoria (testado); PEM do mTLS em arquivo 0600, sobrescrito e apagado no `finally`; desativar apaga o conteúdo.
- Regras do Anexo I conferidas no upload (AC, KeyUsage, OID ICP-Brasil, validade, raiz do CNPJ) — testado.
- XMLDSig por canonicalização da libxml; assinatura conferida por verificador próprio e, à parte, pelo JDK (adulteração detectada).
- XML de resposta: base64 estrito, gzip com limite de descompressão (bomba testada), DTD/ENTITY recusados, sem rede.
- POST sem resposta nunca é repetido às cegas: consulta `GET /dps/{id}` antes (testado); fila `tries=1`, despacho depois do commit; transições com `lockForUpdate` e estado esperado.
- XML assinado, autorizado, eventos e distribuídos cifrados em repouso; downloads `no-store`; `nfse_attempts` sem XML nem documento; `complemento` das mensagens descartado (testado).
- Permissão `nfse.transmit` separada (contador e caixa sem acesso, testado). Comanda com nota viva não reabre nem cancela (testado).

## Entrega 1.32a — revisão (NFS-e: rascunho da DPS)
- XSD oficial baixado com SHA-256 fixado; extração só por nome-base de uma lista fechada; tamanho limitado.
- Validação sem rede (carregador de entidades restrito à pasta), DTD/ENTITY recusados (testado).
- Sem certificado, sem segredo, sem chamada ao governo nesta entrega; produção recusada.
- XML cifrado em repouso; download `no-store`; auditoria sem CPF/CNPJ do tomador (testado).
- Numeração atômica; um rascunho ativo por comanda (índice único parcial); permissões testadas
  (caixa sem acesso, contador só leitura, gerente não altera perfil).

## Entrega 1.31 — revisão (pacote do contador)
- Só de versão encerrada; conteúdo mínimo (sem dump, credenciais ou CPF/CNPJ de terceiros).
- CSV com proteção contra fórmula (testado `'=CMD`); XLSX sem fórmulas (só `inlineStr`/números).
- Job isolado por barbearia, contexto limpo no `finally`; falha registra só a classe do erro.
- Link assinado de 15 min (adulterado/vencido → 403, testado) + permissão + escopo da empresa;
  download auditado; arquivo privado removido após 30 dias (testado).
- Manifesto com SHA-256 de cada arquivo (testado contra o conteúdo do ZIP).

## Entrega 1.30 — revisão (portal do contador)
- Perfil Contador só leitura + exportar + validar/devolver; testado 403 em encerrar, disponibilizar,
  reabrir, lançar e abrir caixa. CPF/CNPJ mascarado (sem `fiscal.document.view_full`).
- Delegação de `accounting.review` restrita a `organization.manage` (gerente recebe `role_escalation`).
- Escopo por empresa inteira; contador com unidades parciais não vê o encerramento (testado).
- E-mail sem anexos e sem dados pessoais (testado), enviado após o commit; log sem endereço.
- Revogação imediata pelo fluxo de equipe (sessão perde a organização no próximo pedido).

## Entrega 1.29 — revisão (encerramento mensal)
- Permissões separadas: `accounting.close` (proprietário e gerente), `accounting.reopen` (só
  proprietário), `accounting.review` (contador; o proprietário **não** recebe). Encerrar exige acesso
  a todas as unidades da empresa; senão 404.
- Trava no `FinancialRecorder` (ponto único) com advisory lock compartilhado × exclusivo: sem
  lançamento retroativo por API, rotina ou sincronização offline; evento offline atrasado é
  rejeitado para revisão. Testado lançamento bloqueado, estorno indo para o mês atual e reabertura.
- Versões somente inclusão (gatilho no banco), SHA-256 de JSON canônico reproduzível (testado).
- Download da versão auditado, `no-store`, `nosniff`; sem dado pessoal na fotografia (só nomes de
  unidades, empresa e CNPJ formatado da própria barbearia).

## Entrega 1.28 — revisão (conciliação)
- Sem acesso a banco, sem credencial, sem movimentação: só evidência importada pela barbearia.
- Arquivo passa pela quarentena da 1.27 antes de ser lido; OFX por expressões sobre texto (sem
  parser com DTD/entidades); XLSX com `LIBXML_NONET`, só valores (fórmulas não são avaliadas),
  limites de entradas/descompressão herdados; até 5000 linhas.
- Conta de outra unidade/organização → 404; conta sem unidade só para acesso a todas as unidades.
- Concorrência: `lockForUpdate` nas linhas e lançamentos; índices únicos parciais impedem
  conferência dupla e importação duplicada mesmo em corrida.
- Diferença só com justificativa, como lançamento auditado; desfazer estorna (nunca apaga).
- Auditoria sem descrição de transações (só contagens, valores agregados e motivo).

## Entrega 1.27 — revisão (comprovantes e documentos)
- Tipo decidido pelo **conteúdo** (assinatura), não pela extensão nem pelo `Content-Type` do navegador;
  extensão divergente recusada (`file_type_mismatch`). Lista fechada: PDF, JPG, PNG, WebP, XML, OFX, CSV, TXT, XLSX.
- PDF com `/JavaScript`, `/JS`, `/Launch`, `/OpenAction`, `/EmbeddedFile` ou `/RichMedia` recusado; XML/OFX
  com `DOCTYPE`/`ENTITY` recusado (XXE); XLSX com macro (`vbaProject`) recusado, até 2000 entradas e 100 MB
  descompactados (zip bomb); limite 10 MB. **Sem antivírus** nesta entrega (limitação registrada).
- Disco privado, nome gerado (UUID v7), sem dado pessoal no caminho; título sem CPF/CNPJ (mascarado para
  "documento"), sem caminho nem caracteres de controle.
- Download só pela API: `attachment`, `nosniff`, `Content-Security-Policy: sandbox`, `no-store`; auditado.
  Documento de outra organização, de unidade não acessível ou sem a permissão do registro (contrato,
  contraparte) responde **404**, sem revelar que existe. Testado.
- Limite próprio `throttle:documents` (30/min por pessoa) para envio e download.
- Auditoria sem título nem conteúdo (tipo, tamanho, hash). Service worker nunca guarda `/api/`.
- Deduplicação por hash no mesmo registro (índice único parcial).

## Entrega 1.26 — revisão (relatório de atendimento)
- Só agregados; nenhum nome de cliente. Unidade checada com `accessibleUnit` (404 fora do escopo);
  `reports.view`; período limitado a 92 dias. Meta de espera exige `units.manage` e é auditada.

## Entrega 1.25 — revisão (painel, DRE, fluxo de caixa)
- `finance.view` + unidades acessíveis (F33); `unit_id` de outra organização → 404.
- CSV: BOM, `;`, células iniciadas por `=`, `+`, `@`, tab/CR ou `-` não numérico prefixadas com `'`
  (injeção de fórmula, testado). PDF via dompdf sem rede, sem PHP/JS, `chroot` na pasta das views.
- Exportações auditadas (`finance.dre_exported`), `no-store`, limite `throttle:sensitive`.

## Entregas 1.24a–1.24c e 1.24 — revisão (cadastro fiscal, registro financeiro, vínculos, a receber)
- CPF/CNPJ cifrados com índice cego por organização; exibição mascarada; leitura integral com
  `fiscal.document.view_full`, auditada sem o valor.
- Registro financeiro imutável por gatilho do banco; correção só por estorno; `event_key` único
  impede lançamento em dobro em reprocessamento. Recebimento de fiado não vira receita duas vezes.
- Vínculos: sobreposição barrada no banco (exclusão GiST); vínculo novo não pode retroagir sobre acerto emitido.
- Nada movimenta dinheiro: só registro de fatos externos (ADR-0006).

## Entrega 1.23 — revisão (contas a pagar, gastos fixos e salário)
- Permissões novas `finance.view`/`finance.manage` só para proprietário e gerente (migration atualiza
  os perfis do sistema existentes). Recepção, profissional e consulta: 403 na lista e 404 no detalhe
  (testado); outra barbearia: 404 (testado). Menu decidido no servidor.
- Unidade checada em toda leitura e escrita (`FinanceAccess`, falha fechada).
- Estados e valores no servidor: atraso, totais, líquido do salário, `allowed_actions`. CHECKs no banco
  amarram status ⇔ dados de baixa, faixas de valor, competência no dia 1 e salário só em Pessoal.
- Vale/consumo acertado por recibo **ou** por salário, nunca pelos dois (CHECK no banco); descontos
  validados contra pessoa, unidade e status com trava de linha.
- Dinheiro do caixa reaproveita a sangria (permissão de caixa, caixa aberto, limite da gaveta).
- Geração de contas idempotente (índice único gasto fixo + mês); comando diário sem contexto grava a
  organização explicitamente.
- Nada é apagado: cancelar e desfazer baixa pedem motivo; auditoria na mesma transação.

## Entrega 1.22 — revisão (detalhe do pagamento)
- Nenhum dado novo: o caixa só aponta para a comanda; quem abre passa pela mesma checagem de
  `GET /tabs/{id}` (unidade e permissão de ver comandas). `can_open` é calculado no servidor.
- LGPD: nenhum dado pessoal novo exposto; o nome do cliente já aparecia no movimento.

## Base SaaS S4 — revisão (demonstração restaurável)
- Restaurar só em barbearia marcada **no cadastro** como demonstração; a marca não é editável depois
  (testado: `PATCH demo` ignorado e restaurar barbearia real → 404). Proprietário com senha (limite
  de tentativas) ou administrador da plataforma; outros perfis 403 (testado).
- Tudo numa transação (falha mantém a demonstração como estava); trava por barbearia contra
  restaurações simultâneas.
- Auditoria e acertos de comissão continuam imutáveis: o gatilho só libera DELETE das linhas da
  barbearia declarada na própria transação (`barbervix.audit_purge_org`); UPDATE e TRUNCATE seguem
  recusados (testado, incluindo outra barbearia). Só a restauração da demonstração declara.
- Isolamento: restaurar não toca outra barbearia (testado). Cenário com dados fictícios só (D9).
- Contas `@demo.barbervix.local` recebem a senha de demonstração a cada restauração: nunca usar esse
  domínio para pessoas reais.

## Base SaaS S3 — revisão (painel Vixforge)
- Acesso só para `platform_admins`, concedido e retirado **só por comando** no servidor (nenhuma
  tela promove ninguém); os demais recebem 404 em todas as rotas `/platform` (testado). `/me` só
  indica o atalho; cada rota confere de novo.
- O painel lê só o registro central e o índice (quantidade de pessoas); nenhum dado da operação
  (testado: a linha não traz unidades nem clientes). A contagem de unidades para o aviso de limite
  é só um número.
- Senha provisória: gerada no servidor, mostrada uma vez, não guardada em claro nem na auditoria;
  troca obrigatória no primeiro acesso (testado).
- Auditoria da plataforma sem e-mail (testado) nem senha; motivo de suspensão é texto da operação.
- Limite de unidades conferido no servidor, com trava para criações simultâneas (testado).
- Limitador próprio (`platform`, 60/min por conta).
- **Pendente antes da produção:** 2FA obrigatório para administradores da plataforma.

## Base SaaS S2 — revisão (dados no banco da barbearia)
- Em requisição de barbearia, a conexão padrão vira a do banco dela; só contas e registro (`User`,
  `Organization`, índices, credenciais) ficam fixos no central. Testado: serviços, unidades e
  auditoria não aparecem no central.
- O índice central só evita abrir bancos: o vínculo é conferido de novo no banco da barbearia
  (testado com índice adulterado → 404). Barbearia suspensa ou sem banco pronto → 404.
- Rotas públicas (TV, check-in, convite) acham o banco pelo endereço; endereço desconhecido → 404
  genérico; o token continua sendo a credencial (testado).
- Espelho de perfil sem e-mail e sem senha (CHECK no banco); no central, conta sem e-mail ou senha é
  recusada (testado). Busca de equipe por e-mail consulta o central pelo índice cego.
- Gravações no registro central (marca, logo, preços) em transação do central envolvendo a da
  barbearia; o índice é gravado depois da confirmação, e `tenants-reindex` corrige divergência.
- Comandos agendados passam por cada barbearia (`Tenancy::each`), um banco por vez.

## Base SaaS S1 — revisão (banco por barbearia: infraestrutura)
- Nome do banco e do usuário só a partir do UUID (regex `^bv_t_[0-9a-f]{32}$` antes de qualquer SQL
  com identificador); a senha vai ao Postgres por `PDO::quote`.
- Um usuário Postgres por barbearia, dono só do próprio banco; `REVOKE CONNECT … FROM PUBLIC`.
  Testado: o usuário de A não conecta no banco de B.
- Senhas cifradas (AES-256-GCM) com `TENANT_CREDENTIALS_KEY`; recusa chave ausente, inválida ou
  igual à `APP_KEY` (falha fechada, testado); não decifra com a `APP_KEY` (testado). Senha e DSN fora
  de logs e da mensagem de falha gravada.
- Rotação de senha (testada) e de chave (`--rekey`). O usuário administrativo (`TENANT_ADMIN_*`) é
  usado só no provisionamento e no encerramento.
- `/site`: só marca pública; desconhecido, outro domínio, em provisionamento ou com falha respondem
  igual (`found:false`); limitado por `throttle`. O endereço não autoriza nada (o vínculo continua
  obrigatório).
- Implantação: `TENANT_CREDENTIALS_KEY` com backup separado do banco central (ADR-0009).

## Entrega 1.21 — revisão (temas e cores)
- Tema e tema da TV são chaves de listas fechadas (validação + CHECK no banco): nenhuma cor ou CSS
  livre chega a outras telas (sem injeção de estilo). Testado com valor fora da lista.
- Contraste AA de todos os temas, nos dois modos, com cores da marca extremas (testado).
- Só `organization.manage` troca (testado); chave `customization` desligada recusa e volta ao padrão
  sem apagar a escolha (testado); auditoria na mesma transação.
- LGPD: nenhum dado pessoal.

## Entrega 1.20b — revisão (categorias e retirada pelo profissional)
- Categorias: criar/alterar só `products.manage`; nome único por barbearia (índice no banco),
  limite de 50 com trava; isolamento por barbearia (`BelongsToOrganization`). Testado.
- Retirada: quem lança e cancela segue a 1.15; cobrança decidida pelo produto **no servidor**
  (a tela não envia valor). Material da barbearia tem valor zero garantido por CHECK e fica fora do
  acerto e dos ganhos (testado).
- Previsão e conferência por profissional: só `products.manage` e unidade acessível (testado);
  dado de desempenho da equipe, sem expor ao colega.
- LGPD: T24 atualizado; nenhum dado pessoal novo.

## Entrega 1.20 — revisão (custo por reposição e preço pela margem)
- Custo, margem, histórico de custo, regras e reajuste exigem `products.manage` (testado). Valor de
  custo na entrada enviado por quem não vê custo é descartado no servidor.
- Reajuste em lote: o servidor recalcula na aplicação, com trava dos produtos, e confere o código da
  prévia (hash dos preços mostrados); diferença → `preview_outdated` (testado). Nenhum preço enviado
  pela tela é aplicado. Limite de 1.000 produtos.
- Dinheiro só em inteiros (centavos); arredondamento para cima documentado; limites no banco (CHECK).
- Auditoria na mesma transação: `product.cost_updated`, `product.price_recalculated`,
  `product.prices_adjusted`, `pricing.updated`.
- LGPD: nenhum dado pessoal novo.

## Entrega 1.19b — revisão (foto de perfil)
- Upload: tipos fechados (sem SVG), limite de tamanho e dimensões, `throttle:sensitive`; arquivo
  decodificado e regravado como JPEG (EXIF/GPS/conteúdo escondido descartados; testado com bloco
  EXIF falso).
- Disco privado; servida só por link assinado com validade de 24 h, `nosniff` e tipo fixo; o caminho
  interno nunca sai na API (testado). Link adulterado ou sem assinatura: 403 (testado).
- Só a própria pessoa troca, remove ou muda a visibilidade. A TV só recebe a foto com
  `team_and_tv` (testado).
- LGPD: inventário T27; remover apaga o arquivo na hora (testado).

## Entrega 1.19 — revisão (meus horários)
- Rotas `me/schedule/*` não recebem id de profissional: vem do vínculo do acesso. Outra pessoa não
  remove o bloqueio de ninguém (404, testado); outra organização recebe 404.
- Decidir pedido exige `schedules.manage` e alcance do profissional (unidades). Barbeiro recebe 403
  (testado). Aprovação, bloqueio e remoção de extra recusados se houver cliente agendado: nunca
  cancelam cliente em silêncio.
- Horários extras sem sobreposição garantidos no banco (`EXCLUDE`). Datas checadas no servidor
  (passado, limite de dias, horário de funcionamento).
- **Correção encontrada nesta entrega:** datas com fuso iam ao PostgreSQL sem conversão, e a janela
  do dia da agenda ficava deslocada 3 horas (agendamentos após 21h podiam sumir da checagem de
  conflito). Agora toda data enviada ao banco vai em UTC (`UtcPostgresConnection`) e a conexão fixa
  `timezone=UTC` (teste de regressão).
- LGPD: a observação do pedido de folga pode trazer motivo de saúde. Fica **cifrada**, só para o
  próprio barbeiro e quem aprova; não vai para a agenda, a TV nem a auditoria (testado). Inventário
  T26.

## Entrega 1.18b — revisão (prioridade do agendamento e remanejar)
- Prioridade decidida no servidor no check-in, pela hora do servidor (nunca pela do aparelho de
  contingência). A configuração da unidade é validada na API e no banco (`CHECK`).
- Remanejar só com `queue.manage`, só para quem aguarda, com trava da linha; barbeiro de destino
  validado na unidade e com fila aberta. Barbeiro sem `queue.manage` recebe 409; outra organização
  recebe 404 (testados).
- Auditoria `visit.reassigned` (barbeiro e prioridade antes/depois) na mesma transação.
- LGPD: nenhum dado pessoal novo. A página pública de check-in mostra só o prazo do próprio horário.

## Entrega 1.18 — revisão (fila inteligente)
- Plano da fila calculado só no servidor (`QueuePlanner`); a tela recebe rótulos prontos. Não é gravado,
  então não há estado para adulterar; a chamada refaz o plano dentro da transação e trava o cliente
  com `FOR UPDATE SKIP LOCKED` (dois barbeiros nunca pegam o mesmo; testado com recálculo).
- Encerrar/reabrir: unidade só com `queue.manage`; barbeiro só o próprio (vínculo) ou `queue.manage`;
  profissional não encerra a fila de outro nem a da unidade (403, testado). Rotas sob
  `ResolveOrganization`, unidade checada, `professional_id` validado na unidade.
- Um encerramento em vigor por unidade/barbeiro/dia garantido no banco (índice único parcial);
  corrida tratada (devolve o existente). Auditoria `queue.closed`/`queue.reopened` na transação.
- Encaixe e agendamento para hoje recusados com a fila encerrada (testado); agendados continuam
  fazendo check-in (testado). Encaixe da contingência com fila encerrada cai na revisão (regra da 1.9).
- Previsão (`queue/preview`) só para `queue.manage`; não expõe nomes de clientes.
- LGPD: nenhum dado pessoal novo (o encerramento guarda quem fez e quando). A TV continua sem nomes de
  quem espera (testado); o card conta clientes planejados.

## Entrega 1.1c — revisão (convite de equipe)
- **Corrigido:** incluir pessoa ligava uma conta existente sem consentimento e a resposta
  (`existing_user`, `temporary_password`) revelava se o e-mail tinha conta em outra barbearia. Agora o
  convite responde igual nos dois casos (testado) e o vínculo só nasce com o aceite da própria pessoa.
- Código do link: 48 caracteres aleatórios, só o hash SHA-256 no banco, novo a cada reenvio, validade de
  7 dias; vencido → 410, encerrado → 409 (testado). Aceite com trava do convite (`lockForUpdate`).
- Rotas públicas fora do `ResolveOrganization` por desenho (o link é a credencial, como no check-in):
  limite 10/min por código e 30/min por IP; código inválido → 404 genérico; organização inativa = não
  encontrado. Convidar e reenviar: 5/min.
- Aceitar logado exige a conta do e-mail convidado (índice cego, `invite_other_account`, testado);
  aceitar por id em `/me/invitations` só acha convites do próprio e-mail (testado).
- Criar conta pelo link: só com sessão da SPA (mesma regra do login), política de senha da troca de
  senha, e-mail marcado como verificado, sessão regenerada.
- Travas de concessão mantidas (perfil e unidades, `GrantCheck`); gerente não reenvia nem cancela convite
  de perfil maior (testado). Convite de outra barbearia → 404 (testado).
- E-mail do convite: só barbearia, perfil, validade e link. Falha de envio registrada sem endereço.
- Auditoria sem e-mail nem código (testado).
- LGPD: e-mail do convite cifrado + índice cego; convites encerrados apagados após 30 dias
  (`barbervix:prune-invitations`, testado; precisa do agendador em produção).

## Entrega 1.16 — revisão
- Custo do material, margem e relatório calculados só no servidor, em inteiros (milésimos de unidade e
  de centavo, sem ponto flutuante gravado); a tela recebe valores prontos (`*_label`).
- Quantidade aceita só no formato `0.000` (até 3 casas, 0,001–100) e rendimento inteiro 1–10.000;
  CHECK no banco repete os limites. Ficha substituída inteira numa transação com trava do serviço.
- Custo e margem só para `products.manage` (quem já vê o custo dos produtos); quem só vê serviços recebe
  o kit sem valores (testado). Relatório com permissão nova `reports.view` (proprietário e gerente) e
  acesso à unidade; recepção recebe 403 (testado). Período limitado a 92 dias.
- Insumo não pode ser vendido nem lançado como consumo (`product_not_for_sale`, testado); a busca da
  comanda e a do consumo não listam insumos.
- Custo do material congelado no item da comanda no lançamento (o histórico não muda se o kit mudar).
- Auditoria `service.supplies_updated` com o kit antes e depois; sem dado pessoal.

## Entrega 1.15 — revisão
- Consumo: o profissional só lança para si (o servidor usa o profissional do acesso e recusa outro, 403);
  recepção/gerência (`tabs.manage`) para qualquer um da unidade; só `tabs.manage` cancela (testado).
- Preço, data e hora vêm do servidor; preço de venda e custo ficam copiados. Estoque baixa e volta na
  mesma transação (`staff_use`/`staff_return`), com trava da linha do saldo. Repetir o lançamento com o
  mesmo `id` não duplica (testado).
- Vales e bônus: só `commissions.manage`, data limitada (hoje até 31 dias atrás), forma só registrada
  (ADR-0006). Acerto não aceita mais valores digitados (`lines` proibido): soma só o que está na conta.
- Acerto trava comissão, consumo, vales e bônus (`FOR UPDATE`) e confere as contagens da prévia; CHECK no
  banco liga `settled` a `payout_id`. Lançamento já num recibo não é cancelado (testado).
- Custo do produto não aparece para o profissional (lista do consumo mostra só o preço cobrado).
- Auditoria de consumo, vale e bônus sem dado pessoal além do nome de exibição do profissional.

## Entrega 1.14 — revisão
- Acerto, cancelamento e listagem geral só com `commissions.manage`/`commissions.view` e acesso à
  unidade; o profissional vê só os próprios e é o único que assina ou contesta (testado). Recibo de
  outra pessoa responde 404 (não revela que existe).
- Assinatura exige a **senha** do próprio usuário (5 tentativas a cada 15 min, depois 429) e a
  declaração aceita. A imagem é conferida no servidor (PNG real, até 200 KB, tamanho razoável, com
  traço) e reencodada; nada além do PNG decodificado é guardado.
- Documento congelado com SHA-256 em JSON canônico; o hash é conferido antes de assinar. A evidência
  liga documento, momento, usuário e imagem. Gatilhos no banco recusam alterar recibo assinado e apagar
  qualquer recibo (testado).
- IP e navegador ficam só no banco, como prova: fora da API, da auditoria e do PDF.
- PDF gerado no servidor sem acesso à internet (dompdf com remoto, PHP e JavaScript desligados e chroot
  na pasta do modelo); entregue com `no-store` e `nosniff`.
- Totais, prévia e líquido calculados só no servidor; a tela só coleta. Pagamento é só registro
  (ADR-0006).
- Dependência nova: `dompdf/dompdf` 3.1 (`composer audit` sem alertas).

## Entrega 1.13 — revisão
- Cadeira do dia: o profissional só define a própria; com `queue.manage`, a de qualquer um da unidade
  (testado). Cadeira validada no servidor (mesma unidade e em uso). Mudança auditada.
- Nenhum dado de cliente novo. O registro diz em que cadeira o profissional trabalhou no dia (dado
  operacional da equipe, já coberto pelo T-registro de agenda/fila da equipe).

## Entrega 1.12 — revisão
- Nome de exibição validado no servidor por lista fechada de caracteres (2–20; letras, números, espaço,
  ponto, hífen, apóstrofo): impede HTML/marcação e textos longos na TV. React escapa o texto de toda forma.
- No link público, o cliente só altera o próprio nome de exibição, junto com um check-in válido (token
  assinado + distância); a mudança é auditada como "Link do cliente". Continua sem guardar coordenadas.
- A TV recebe só o nome de exibição ou o nome reduzido (T2), profissional, cadeira/setor e situação da
  chamada; nunca nomes de quem espera (testado na 1.11).
- Regra da 2ª chamada e cadeira padrão calculadas no servidor; a tela só envia "ausente".

## Entrega 1.11 — revisão
- O estado da TV continua só pelo token do aparelho (T4); os cards acrescentam apenas nome de
  exibição do profissional, situação, horários do expediente e **contagens** da fila. Nomes de quem
  espera nunca vão para a TV (testado); o cliente chamado segue o formato reduzido da unidade (T2).
- Situação calculada no servidor a partir da fila, expediente, pausas e bloqueios; a TV só desenha.
- `layout` validado por lista fechada; só `displays.manage` altera (testado) e a mudança é auditada.

## Entrega 1.10 — revisão
- Rotas novas sob `auth:sanctum` + organização, com `whereUuid`. Produto de outra barbearia → 404
  (testado); unidade checada com `canAccessUnit` nas movimentações e na busca da comanda.
- Permissões no servidor: `products.manage` (cadastro, custo), `stock.manage` (entrada, contagem,
  perda, mínimo); a venda segue a permissão de lançar item na comanda (testado). Custo nunca vai para
  quem não tem `products.manage` (testado).
- Saldo só muda por `StockLedger`, com trava da linha (`FOR UPDATE`) na mesma transação da comanda;
  saldo negativo barrado no código e por `CHECK` no banco; movimentações não são editadas nem apagadas.
- Repetição do lançamento (mesmo `id`) não baixa o estoque duas vezes (testado).
- Código de barras: texto ASCII visível de 3 a 64, dígito verificador GS1 conferido, busca exata e
  parametrizada (sem `LIKE` no código). Busca por nome escapa `%` e `_`.
- Leitor de código: roda no navegador e o `.wasm` do leitor é servido pelo próprio app (sem CDN
  externo); a câmera exige HTTPS e permissão explícita; nada da imagem sai do aparelho.
- Implantação: o host da SPA precisa permitir `camera=(self)` na `Permissions-Policy` para a leitura
  de código (a API mantém `camera=()`).

## Entrega 1.9 — revisão
- Aparelho: chave ECDSA P-256 gerada no navegador como **não exportável**; o servidor guarda só a
  pública e valida a curva. Cada evento é encadeado (hash do anterior + `seq`) e assinado; lacuna,
  reordenação, edição ou outra chave bloqueiam o aparelho (testado).
- O servidor **reaplica** cada evento pelas mesmas Actions online, como o operador do evento e com as
  permissões dele: nada vindo do aparelho é aceito como decisão (preço, total, fila e caixa são
  recalculados). Recusas e alertas vão para revisão; o caixa não fecha com revisão pendente (testado).
- Autorização curta (8 h), teto por pagamento (R$ 500), operações por operador; evento fora disso é
  recusado (testado). Relógio do aparelho corrigido pelo desvio medido na emissão; hora implausível
  gera alerta (testado).
- PIN: PBKDF2-SHA256 (100 mil iterações, sal próprio), PINs óbvios recusados, `throttle:sensitive`.
  **Controle fraco por desenho** (o hash vai no aparelho): serve para identificar o operador; a
  garantia é a assinatura + revalidação + revisão.
- Reaplicação na hora estimada usa relógio fixado durante o evento e restaurado em `finally`; trava
  por aparelho (advisory lock) impede duas sincronizações simultâneas.
- Service worker guarda só arquivos estáticos do app (nunca `/api`, `/sanctum`, `/storage`); cache
  versionado por build, antigos apagados na ativação.
- WebCrypto exige contexto seguro: produção somente em HTTPS.

## Entrega 1.8 — revisão
- Cálculo, escolha da regra, rateio e arredondamento só no servidor, na mesma transação do
  pagamento, do estorno e do fechamento do caixa. A tela recebe valores prontos.
- Regras imutáveis com vigência; sobreposição barrada sob trava (advisory lock por organização);
  `CHECK` no banco para tipo/valor e período; lançamento negativo só como estorno, um por original.
- Remuneração é dado pessoal do profissional: quem tem só `commissions.own` recebe apenas os próprios
  lançamentos (filtro no servidor, ignorando `professional_id` enviado; testado). Recepção não tem
  acesso (403, testado).
- Período do demonstrativo limitado a 62 dias.

## Entrega 1.7 — revisão
- Sem integração de pagamento: nenhum dado de cartão trafega ou é guardado. A referência aceita só
  letras/números (≤ 20) e recusa sequências de 12+ dígitos (`reference_looks_like_card`, testado).
- Somas, troco, esperado e diferença calculados no servidor; a tela pede a prévia e não calcula.
- Um caixa aberto por unidade garantido por índice único parcial; uma forma Dinheiro por unidade
  idem. `CHECK` no banco: valor positivo no pagamento e negativo no estorno, recebido = valor + troco,
  um estorno por linha.
- Idempotência: pagamento pelo `paid_request_id` (único) e fechamento pelo `close_request_id` (único).
  Repetição não duplica (testado).
- Conferência cega: quem só opera não recebe o esperado do caixa aberto, nem pela mensagem de erro do
  fechamento (testado). Estorno e fechamento do caixa de outra pessoa só pela gerência (testado).
- Trava de linha no caixa e na comanda; `version` da comanda em pagamento e estorno.
- Estorno com `throttle:sensitive`; tudo auditado na mesma transação, sem dado pessoal.

## Entrega 1.6 — revisão
- Totais, rateio e limites calculados só no servidor. A tela recebe valores prontos (`*_label`) e as
  ações possíveis (`allowed_actions`, inclusive por item).
- Concorrência: trava de linha (`FOR UPDATE`) + `version` em toda alteração. Mudança concorrente é
  recusada (`tab_changed`), nunca sobrescrita em silêncio (testado).
- Desconto, cortesia e acréscimo exigem `tabs.discount` e motivo; cancelamento exige `tabs.cancel` e
  motivo. Tudo auditado com antes/depois. Limites no banco (`CHECK`): desconto do item ≤ bruto,
  acréscimo ≤ R$ 10.000, quantidade 1–10.
- Profissional vê e lança só nas próprias comandas (404 nas demais, testado).
- Número da comanda serializado por trava na unidade; único por unidade e dia no banco.
- Corrigido: cache do profissional vinculado (`AgendaAccess`) agora é amarrado ao acesso atual, para
  não vazar entre requisições em processo longo.

## Auditoria 1.31 — pacote do contador fiel à versão encerrada
- Achado: o pacote era montado com consultas aos dados atuais (conta paga depois aparecia como paga;
  unidade renomeada ou movida de CNPJ mudava o pacote). Corrigido: tudo o que o pacote mostra é
  congelado no ato de encerrar (`period_closing_datasets`, cifrado, somente inclusão por gatilho) e
  o SHA-256 desses dados entra na fotografia da versão. Regerar a mesma versão dá os mesmos arquivos (testado).
- Reabertura x geração: reabrir marca pacotes na fila como `closing_changed`; o job confere de novo,
  com a linha do mês travada, antes de liberar, e apaga o arquivo se a versão mudou (testado).
- Comprovantes: só os listados no encerramento, e só se o arquivo ainda tiver o SHA-256 registrado;
  alterado ou descartado sai como omitido com o motivo (testado).
- ZIP relido e conferido contra o manifesto antes de liberar (`zip_manifest_mismatch`).
- Escopo histórico: baixar exige acesso às unidades congeladas em todas as versões do mês (testado).
- CPF/CNPJ de contrapartes: fora por padrão; com a permissão `accounting.export_documents` e pedido
  expresso, auditado no pedido e no download (testado). Contador não tem a permissão por padrão.
- Encerramentos anteriores (sem dados congelados) não geram pacote: pedem reabrir e encerrar de novo.


## 1.34 — Experiência simples e fluxos guiados
- Receber mercadoria: `stock.manage` + acesso à unidade; conta da compra exige `finance.manage`; custo
  só com `products.manage` (testado: recepção e profissional recebem 403, nada gravado).
- Tudo ou nada numa transação: estoque, conta e baixa (testado com baixa recusada por caixa fechado).
- Produto repetido, inexistente ou de outra barbearia e data no futuro recusados (testado).
- Número da nota restrito a letras, números, `.`, `/` e `-` (até 30); sem nome do fornecedor na
  auditoria nem na observação do estoque (pode ser pessoa física).
- Menu e "Rotina" do Início decididos no servidor por permissão (testado por perfil). Atalhos
  `?receber=1` e `?pagar=1` só abrem o fluxo; o servidor confere de novo ao gravar.
- Contagem do caixa segue às cegas; o somador de notas não envia nada além do total.
- Dependências: `laravel/framework` 13.45 → 13.46 (avisos de segurança de 09/12/2026: injeção de
  operador em `whereRelation`/`wherePivot`/`whereNot`, `X-Forwarded-Prefix` no TrustProxies e outros);
  `composer audit` e `npm audit` sem pendências.

## 1.35 — Painel da TV animado
- Promoções: só `displays.manage`; unidade fora do acesso = 404; "todas as unidades" só com acesso a todas;
  limite de 12 ativas com trava contra corrida (testado).
- Imagens (promoção e foto do cliente) regravadas em JPEG pelo GD: sem EXIF/GPS, sem SVG, tipo fixo
  `image/jpeg` + `nosniff` na entrega (testado: começa com o marcador JPEG).
- Rotas da TV para imagens: token do aparelho + regra de alcance (promoção que ela mostraria; cliente
  chamado hoje na unidade dela); outra organização ou visita fora da regra = 404 (testado). Limite próprio
  `tv-media`.
- Foto do cliente exige consentimento no pedido e no banco (`CHECK`); remover apaga arquivo e consentimento
  (testado). Auditoria sem nome nem caminho do arquivo (testado).
- Na TV, imagens ficam só em URL de objeto na memória (até 60, descartadas ao desconectar); nada em
  `localStorage`, cache HTTP persistente controlado pelo app ou service worker.
- Restaurar a demonstração apaga também os arquivos de promoções e fotos de clientes.

## 1.36 — Telas por perfil
- Separação no servidor: profissional sem `queue.manage` recebe só os próprios clientes na fila; os
  demais viram um número, sem nomes (testado: o JSON não contém o nome de outro cliente).
- Perfil Profissional sem `professionals.view` (migração com `down`): `/professionals`, `/time-blocks`
  e `/reports/overview` = 403 (testado).
- `/me/day` e `/me/professional` resolvem o profissional pelo vínculo do acesso, sem id na URL (sem IDOR).
- Apresentação do profissional: limites de tamanho, normalização no servidor; auditoria só com os
  nomes dos campos (testado: o texto não aparece no histórico).
- Link do cliente: mostra a foto do profissional só se liberada para a TV; situação na fila só em
  números; nenhum dado de outros clientes (testado).
- Resumo do caixa sem totais por forma de pagamento para a recepção (contagem às cegas preservada; testado).
- Gráficos: dados agregados por unidade acessível; `days` restrito a 7/30/90.
- Confirmação antes das ações sem volta (encerrar atendimento, ausente, não veio, remover item, baixa de estoque, transmitir NFS-e, entre outras).


## 1.37 — E-mail, páginas e cadastros
- Nenhuma enumeração de contas ou clientes:
  - criar conta, esqueci a senha, cadastro de cliente e entrada do cliente respondem igual para e-mail existente ou não (testado);
  - só o dono do e-mail recebe o aviso.
- Fichas de e-mail com código de 48 caracteres, só o hash no banco, uso único e validade curta:
  - nova senha 60 min, entrada do cliente 15 min;
  - o conteúdo digitado fica cifrado e é apagado no uso ou ao vencer (testado).
- Conta criada só depois da confirmação do e-mail; senha com política mínima (10+, letras e números).
- Nova senha revoga os tokens de API e os outros links. As sessões web de outros aparelhos expiram pelo tempo normal (limitação registrada).
- Cadastro de cliente:
  - só o e-mail confirmado identifica um cliente existente;
  - o telefone digitado não dá acesso a cadastro alheio (testado).
- Área do cliente:
  - sessão própria, separada da equipe, em cookie `HttpOnly`, `SameSite=Strict`, path `/api/v1/client`, 30 dias, revogável;
  - nada no `localStorage` nem no service worker (que nunca guarda `/api/`).
- Pedido para entrar na equipe:
  - aceito só por quem tem `members.manage`, com as mesmas travas de concessão do convite (perfil e unidades);
  - criar o perfil de profissional exige `professionals.manage` (testado).
- O endereço decide o lugar (H1–H7, testado):
  - no endereço do BarberVix só entra a equipe BarberVix, conferido depois da senha (sem revelar nada a quem não a sabe);
  - rotas de uma barbearia só no endereço dela, painel de clientes só no do BarberVix, rotas públicas só em endereço de barbearia (404 nos outros);
  - `/me` lista só a barbearia do endereço; cookie de sessão por endereço.
- Barbearia nova só pela BarberVix; o dono cria a senha por link de 72 h, uso único, no endereço da barbearia. Nenhuma senha na tela nem no e-mail; reenviar invalida o link anterior (testado).
- Página pública:
  - só dados públicos (unidades, horários, serviços, nome de quem atende; foto só com autorização para a TV);
  - nenhum cliente, número ou CPF (testado);
  - a barbearia pode tirar a página do ar.
- E-mails:
  - pela fila, cifrados (`ShouldBeEncrypted`), depois do commit;
  - sem anexos, CPF ou valores;
  - logo embutido, sem imagem externa rastreável.
- Limites de tentativas:
  - `signup`: 5/min por IP e 5/h por e-mail;
  - `site`: 60/min;
  - `client-area`: 60/min;
  - confirmações pelo limite `invite`.

## 1.38 — Painel de clientes, planos e cobrança
- Planos, cobranças, consumo e senha da demo:
  - só administradores da plataforma, no endereço do BarberVix;
  - 404 para os demais (testado).
- Nenhum pagamento real e nenhuma credencial de gateway:
  - o pagamento é só registrado à mão;
  - os campos de gateway existem vazios (F8).
- Toda mudança de plano, assinatura e cobrança entra na auditoria da plataforma, com valores e motivo e sem dado pessoal (testado).
- Situação de pagamento e bloqueio são calculados só no servidor:
  - em só leitura, toda escrita na barbearia recebe 423 (testado);
  - a sincronização offline continua, para não perder o que foi registrado no balcão;
  - o cliente final, a página e a TV seguem no ar.
- O aviso na barbearia não mostra valores, e só o dono vê o aviso antes do bloqueio (testado).
- Consumo só em contagens:
  - "pessoa ativa" usa um hash temporário no cache;
  - nenhum id, nome ou e-mail é gravado (testado).
- Senha do dono da demonstração:
  - só para conta exclusiva de demonstração; contas também usadas fora da demo ou da equipe BarberVix recebem 409 (testado);
  - revoga os tokens de API;
  - a senha não vai para a auditoria;
  - limite de taxa `sensitive`.
- Limites do plano (unidades e profissionais) conferidos no servidor (testado).

## 1.39 — Excluir cliente
- A exclusão definitiva:
  - só de barbearia suspensa;
  - confirmada digitando o endereço;
  - com 7 dias para cancelar;
  - executada só pelo comando agendado, nunca direto pela tela (testado).
- Apaga a operação (o banco próprio ou as linhas no banco único), os arquivos da barbearia, os vínculos, as fichas, a assinatura e o consumo. Os arquivos de outras barbearias continuam intactos (testado).
- Contas exclusivas são apagadas, ou anonimizadas e desativadas se ainda forem referenciadas. Contas em outra barbearia ou da equipe BarberVix continuam (testado).
- A auditoria registra quem pediu, quem cancelou e a exclusão, só com contagens e sem dado pessoal (testado).
- A barbearia excluída não aceita mais ações e não abre para ninguém (testado).

## 1.40 — Monitoramento
- A tela de monitoramento é só da equipe BarberVix (404 para os demais, testado), com o limite de requisições do painel.
- O aviso de devolução da KingHost não tem assinatura. Por isso:
  - o segredo fica no endereço e é comparado em tempo constante;
  - token vazio desliga o aviso (404);
  - id desconhecido não revela nada (200 sem efeito);
  - há limite `throttle:webhook`.

  O token e o id desconhecido foram testados.
- O token do aviso não é gravado em log. O endereço com o token só aparece no painel da KingHost e no ambiente do servidor.
- Medir nunca derruba a requisição nem o envio: as falhas de medição são engolidas e reportadas.
- Na tela, só números e situações: nenhuma rota, IP, pessoa ou endereço de e-mail.
