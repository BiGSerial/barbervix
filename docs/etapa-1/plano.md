# Etapa 1 — Operação essencial: plano de entregas

Cada entrega é pequena, demonstrável, integrada e testada. Nenhuma avança sem a anterior validada.

| # | Entrega | Demonstração ao final |
|---|---|---|
| 1.1 | **Fundação** — login, organizações, unidades, perfis/permissões, auditoria, segurança/LGPD base | Dono entra, cadastra unidade e equipe; auditoria mostra quem fez o quê |
| 1.1b | **Experiência e marca**: identidade BarberVix padrão; marca da barbearia (logo, nome, cor com paleta AA calculada no servidor); preferências por pessoa (tema, texto, densidade, tela inicial); Início com passo a passo; menu e telas decididos pelo servidor; busca rápida Ctrl/⌘+K; painéis laterais, confirmação e desfazer; histórico legível | Dono personaliza a marca e vê o app inteiro mudar; cada pessoa ajusta a própria tela |
| 1.1c ✓ | **Convite de equipe** — a pessoa aceita ou recusa; quem não tem conta cria a senha pelo link; sem enumeração de e-mail entre barbearias; fim da senha provisória entregue pelo gestor | Dono convida a Carla; ela abre o link no celular, cria a senha e já entra na Barbearia Demo |
| 1.2 ✓ | Cadastros operacionais — profissionais, serviços (preço, duração), estações/cadeiras, expedientes, pausas, folgas, bloqueios | Unidade com equipe, serviços e horários configurados |
| 1.3 ✓ | Agenda — disponibilidade real calculada no servidor; agendamento pela recepção; dupla reserva barrada no banco | Recepção agenda; tentativa concorrente no mesmo horário falha |
| 1.4 ✓ | Presença e fila — situação do agendamento × presença; check-in recepção e por link assinado (raio validado no servidor, sem guardar coordenadas); encaixe; chamar próximo **apenas presentes** com trava; rechamar; ausente; regras de tolerância por unidade; idempotência | Cliente agendado sem check-in não bloqueia a fila; dois profissionais não chamam a mesma pessoa |
| 1.5 ✓ | Painel de chamadas — TV em tempo real (Reverb), identificação configurável (padrão "João S."), som, ocultar após tempo, contingência, várias telas/setores | Chamada aparece na TV com cadeira e profissional |
| 1.6 ✓ | Atendimento e comanda — tempos registrados pelas mudanças de estado; itens; desconto/acréscimo/cortesia com permissão e motivo | Comanda gerada do atendimento com totais do servidor |
| 1.7 ✓ | Caixa — abertura, pagamento dividido, troco, registro da forma informada (ADR-0006), fechamento idempotente, recibo, fechamento por forma | Comanda paga, caixa fechado com conferência por forma |
| 1.8 ✓ | Comissão básica — regras com vigência, snapshot da regra no item, base = valor líquido com rateio proporcional do desconto geral, previsto → liberado, demonstrativo | Profissional vê previsto × liberado |
| 1.9 ✓ | Contingência offline + PWA instalável (ADR-0007) | Operação durante queda e sincronização com revisão de divergências |
| 1.10 ✓ | Produtos e estoque — cadastro com código de barras/QR, estoque por unidade com histórico, venda na comanda com baixa, leitura pela câmera ou leitor USB/Bluetooth | Recepção bipa a pomada, lança na comanda e o estoque baixa |
| 1.11 ✓ | Painel da TV com cards dos profissionais — situação em cores, fila de cada um, card que se expande ao chamar | Pedro chama e o card dele ocupa a TV com o nome do cliente |
| 1.12 ✓ | Chamada no painel — nome de exibição, cadeira com setor, 2ª chamada, TV com indicadores e lista de chamados | Bruno escolhe "Brunão"; não aparece, volta como próximo; na 2ª chamada sai da fila |
| 1.13 ✓ | Cadeira do dia — o profissional confirma a cadeira ao abrir a agenda ou a fila, com a última já marcada | João abre a agenda, confirma a Cadeira 2 e a TV mostra "Cadeira 2" em toda chamada |
| 1.14 ✓ | Acerto da comissão com recibo assinado pelo profissional no app, PDF para os dois e "Meus ganhos" | Gerência paga R$ 26,00 (R$ 36,00 − vale de R$ 10,00); João assina no celular e os dois baixam o PDF |
| 1.15 ✓ | Conta do profissional: consumo de produtos com preço para a equipe, vales e bônus registrados com data e recibo discriminado | Recepção lança 2 refrigerantes (preço da equipe R$ 4,00) para o João; ele lança uma água; gerência registra vale de R$ 10,00; recibo mostra serviços, produtos e vale |
| 1.16 ✓ | Ficha técnica do serviço (kit de insumos com quantidade quebrada ou rendimento), custo do material congelado na comanda e relatório Margem dos serviços | Barba com meia lâmina (R$ 0,25), creme que rende 40 (R$ 18,00) e 0,05 de gel (R$ 32,00): material R$ 2,18, margem R$ 32,82 antes da comissão |
| 1.18 ✓ | **Fila inteligente** — encerrar a fila (unidade ou barbeiro; quem já está continua), cliente sem preferência na melhor fila com previsão, recalculada até ser chamado | Recepção encaixa Rafael sem preferência: "Vai com Pedro, ~10:25"; João termina antes e chama Rafael; Pedro encerra a fila dele às 17h |
| 1.18b ✓ | **Prioridade do agendamento** — check-in no prazo do salão (padrão 15 min antes) garante a prioridade, não o horário; fora do prazo vai para o fim; salão escolhe se vale desde o check-in ou a partir do horário; remanejar barbeiro e prioridade | Cliente das 10:00 chega 09:40 e passa à frente do encaixe; o das 10:30 chega 10:20 e vai para o fim; a recepção devolve a prioridade de quem sincronizou tarde |
| 1.19 ✓ | **Meus horários** — o barbeiro (inclusive o dono que atende) bloqueia horários, encerra o dia, abre horário extra e pede folga/férias pelo celular; gerência aprova (quem pode aprovar tem na hora) | João bloqueia 10–11h para o dentista, encerra o dia às 17h e pede folga no dia 18; o dono aprova |
| 1.19b ✓ | **Foto de perfil** pela própria conta: onde aparece (só equipe ou também na TV), remover a qualquer momento, regravada sem metadados (EXIF/GPS), link assinado com validade | João tira a foto pelo celular e escolhe "Equipe e TV"; aparece no cartão dele na fila e na TV |
| 1.20 ✓ | **Custo por reposição e preço pela margem** — reposição pelo valor total das unidades ou por caixa/pack (custo unitário calculado); custo atualizado a cada reposição, com histórico de variação; preço fixo com sugestão ou "pela margem" (atualiza com o custo); preço para a equipe por regra (venda, custo ou custo + margem mínima); reajuste em lote com prévia conferida | Bipa a pomada, 12 un. por R$ 199,90 → custo R$ 16,66 e variação −7,4%; reajuste de +10% com prévia |
| 1.20b ✓ | **Categorias, retirada pelo profissional e previsão de reposição** — categorias da barbearia (Bar, Loja, Insumo…); no produto, "quando o profissional retira": cobrar dele (consumo) ou material da barbearia (sem valor, fora do acerto); quanto o estoque dura no ritmo de 30 dias, filtro "Repor" e conferência retirado × previsto pelo kit por profissional | João retira 10 lâminas (material da barbearia) e um refrigerante (cobrado); a ficha da lâmina mostra quanto dura e retirado × previsto |
| 1.21 ✓ | **Temas e cores por barbearia** — temas de fundo prontos (Clássico, Grafite, Azul noite, Madeira) com contraste AA testado nos dois modos, tema claro ou escuro da TV, chave `customization` por barbearia (preparada para o plano "personalização") | Dono escolhe Azul noite e TV clara; o app e o painel mudam sem recarregar |
| S1 ✓ | **Base SaaS — banco por barbearia (infraestrutura)** — ADR-0008/0009; registro do banco e endereço no central; senhas dos bancos cifradas com chave própria (`TenantCredentials`); job que cria usuário e banco pelo UUID e roda as migrations; `tenants-migrate` e `tenants-rotate`; endereço `<nome>.vixforge.com.br` que só identifica (`/api/v1/site`) | Banco criado e migrado em segundos; o usuário de uma barbearia não abre o banco de outra |
| S2 | **Base SaaS — dados no banco da barbearia** — migrations `central/` × `tenant/`, conexão por requisição, espelho de perfil, índice de vínculos no central, `tenants-split` para mover as barbearias existentes | — |
| S3 | **Painel Vixforge** — cadastrar barbearia e endereço, acompanhar o provisionamento, suspender, chaves de recurso | — |
| S4 | **Barbearia de demonstração restaurável** — dados fictícios sempre no dia de hoje; "Restaurar demonstração" | — |
| S5 | **E-mail transacional** — convites, redefinição de senha, avisos | — |
| S6 | **Exportação do banco da barbearia** (ADR-0009) | — |
| 1.17 | Colaborador com remuneração fixa (custo da loja) e relatório contábil da loja (caixa, vendas, consumo da equipe, comissões, vales, bônus, salários, material) | — |

## Decisões confirmadas (2026-12-07)
- Produto: **BarberVix**. Etapa 1 em PWA; Android nativo (Kotlin/Compose) avaliado depois.
- Check-in do cliente na Etapa 1 por **link assinado do agendamento**, sem conta.
- Comissão sobre **valor líquido do item**, desconto geral rateado proporcionalmente; cortesia = 0 salvo regra.
- Painel: identificação configurável por unidade; padrão **primeiro nome + inicial** ("João S.").
- Pagamentos apenas registrados; offline conforme ADR-0007.
