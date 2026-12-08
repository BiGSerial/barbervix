# Inventário de tratamentos de dados pessoais

> Documento de apoio ao **controlador** (cada barbearia/organização). Bases legais aqui são **sugestões
> técnicas** e precisam ser validadas pelo encarregado (DPO) ou assessoria jurídica da organização.
> O BarberVix atua como **operador** para os dados que as organizações inserem. Funcionalidades do sistema,
> sozinhas, não tornam ninguém "compatível com a LGPD": conformidade depende também de contratos,
> processos, treinamento e configuração.

| # | Dado | Titular | Finalidade | Base legal sugerida (art. 7º) | Onde/como | Quem acessa | Retenção |
|---|---|---|---|---|---|---|---|
| T1 | Nome | Equipe | Identificar o usuário no sistema e na auditoria | Execução de contrato (V) / legítimo interesse (IX) | `users.name` | Gestores da organização | Enquanto houver vínculo + prazo de auditoria |
| T2 | E-mail | Equipe | Login e comunicação operacional | Execução de contrato (V) | `users.email` **cifrado**, `email_hash` (HMAC) | Próprio usuário; quem tem `members.manage` | Idem T1 |
| T3 | Senha (hash) | Equipe | Autenticação | Execução de contrato (V) | Argon2id | Ninguém (não reversível) | Até exclusão da conta |
| T4 | IP e identificador de requisição | Equipe | Segurança, prevenção a fraude, investigação de incidentes | Legítimo interesse (IX) / art. 37 (registro das operações) | `audit_logs.ip_address`, `sessions` | Não exposto na API; suporte em incidente | A definir (`retencao.md`) |
| T5 | Ações realizadas (auditoria) | Equipe | Rastreabilidade e controle (financeiro, acessos) | Legítimo interesse (IX); cumprimento de obrigação legal (II) para registros financeiros | `audit_logs` (sem e-mail/telefone/senha) | `audit.view` | A definir (`retencao.md`) |
| T6 | Coordenadas da **unidade** | — (não é dado pessoal) | Check-in por proximidade | — | `units.latitude/longitude` | `units.view` | — |

## Tratamentos previstos nas próximas entregas (registrar antes de implementar)
- Cliente: nome, telefone, e-mail (cifrados), preferências, histórico de atendimentos, recibos.
- Localização do cliente no check-in: **não armazenada** — usada uma vez para checar o raio e descartada;
  guarda-se só método, horário e "dentro do raio".
- Consentimento de marketing: separado do operacional, com data, versão do texto e canal.
- Foto do profissional no painel: somente com autorização registrada.

## Medidas técnicas já adotadas (1.1)
Cifragem de e-mail em repouso; índice cego com chave separada; Argon2id; sessão cifrada; CSRF;
isolamento por organização com falha fechada; minimização na API (e-mail da equipe só para gestores;
IP não exposto); auditoria imutável sem dados pessoais desnecessários; redação de dados pessoais em logs;
`Cache-Control: no-store`.

## Pendências do controlador
- Nomear encarregado e canal de atendimento ao titular.
- Validar bases legais e prazos de retenção.
- Contratos com operadores/suboperadores (hospedagem, e-mail, SMS/WhatsApp quando houver).
- Plano de resposta a incidentes e comunicação à ANPD/titulares conforme regulamentação vigente.
