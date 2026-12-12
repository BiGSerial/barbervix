# S3 — Painel Vixforge (cadastro e gestão das barbearias)

[← Plano](plano.md) · ADR-0008 · ADR-0009

## Objetivo
A equipe da Vixforge cadastra as barbearias que vão usar o BarberVix, acompanha a criação do banco
de cada uma e cuida do dia a dia da plataforma: suspender, reativar, trocar o endereço, ligar e
desligar recursos e limitar o número de unidades. Não há cobrança nem planos nesta entrega. As
chaves e o limite deixam a plataforma pronta para eles.

## Quem usa
- **Administrador da plataforma:** uma conta do BarberVix marcada no banco central
  (`platform_admins`).
  - Só é concedido ou retirado por comando no servidor (`barbervix:platform-admin {email}
    [--revoke]`). Não há tela para isso, de propósito: quem invade uma conta não consegue se promover.
  - Não dá acesso aos dados de nenhuma barbearia. O painel mostra só o registro central (nome,
    endereço, situação, banco, chaves, limite, quantidade de pessoas na equipe), nunca clientes,
    agenda ou caixa.
- Quem não é administrador recebe **404** em todas as rotas do painel, sem revelar que elas existem.

## Regras
| # | Regra |
|---|---|
| P1 | **Cadastrar barbearia:** nome (2–120), nome e e-mail do proprietário e endereço (`<endereco>.barbervix.com.br`, regras da ADR-0008). Endereço inválido, reservado ou em uso: erro no campo, com o motivo. Com banco por barbearia, ela nasce em **Criando banco** e o endereço só responde quando fica **Pronta**. |
| P2 | **Mudou na 1.37:** se o e-mail do proprietário ainda não tem conta, o servidor cria uma e manda por e-mail o link para ele **criar a senha** (72 h, uso único, no endereço da barbearia). Nenhuma senha aparece no painel. **Reenviar convite ao dono** gera um link novo enquanto ele não entrou. Se o e-mail já tem conta, nada muda nela; ele recebe o aviso e o link para entrar. O painel fica só no endereço do BarberVix (1.37, H4). |
| P3 | **Criação do banco falhou:** a barbearia mostra **Falhou** e o motivo técnico resumido, sem senha nem endereço do banco. **Tentar de novo** repete o job, que só refaz os passos que faltam. |
| P4 | **Suspender** pede um motivo (até 200 caracteres). Ninguém entra, o endereço mostra "indisponível" e os dados ficam intactos. **Reativar** volta ao normal. Não se suspende barbearia já suspensa nem se reativa uma ativa (409). |
| P5 | **Trocar o endereço:** o anterior fica reservado para a mesma barbearia por **90 dias** e redireciona para o novo. Voltar para um endereço que já foi dela é permitido. |
| P6 | **Recursos** (chaves por barbearia): hoje só **Personalização** (temas, 1.21). Desligar não apaga a escolha da barbearia: ela volta ao padrão e reaparece se a chave for religada. |
| P7 | **Limite de unidades:** vazio = sem limite; senão de 1 a 500. A barbearia não cria unidade além do limite (`unit_limit_reached`, 422). Baixar o limite abaixo do número atual é permitido, mas não apaga nem desativa unidades: só impede novas, e o painel avisa. |
| P8 | Toda ação do painel vai para a **auditoria da plataforma** (`platform_audit_logs`, no central): quem, quando, qual barbearia e o que mudou. Sem e-mail, senha ou motivo pessoal. A barbearia não vê essa auditoria. |
| P9 | Lista: busca por nome ou endereço, com filtro por situação. As ações possíveis de cada barbearia (`allowed_actions`) vêm do servidor. |

## Estados de erro
| Código | Quando |
|---|---|
| `validation_failed` (422) | campos inválidos, endereço com problema (em `fields.subdomain`), limite fora da faixa |
| `organization_not_suspended` / `organization_already_suspended` (409) | reativar o que não está suspenso, suspender o que já está |
| `provision_not_failed` (409) | tentar de novo uma barbearia cuja criação não falhou |
| `unit_limit_reached` (422) | a barbearia tenta criar unidade além do limite |
| `not_found` (404) | quem não é administrador, ou barbearia inexistente |

## Limitações e pendências
- Sem 2FA para administradores da plataforma. Ela é obrigatória antes da produção (anotado no
  checklist de segurança).
- Sem encerramento de barbearia (exportação e apagar o banco depois de 30 dias): entra com a
  exportação (S6).
- Sem métricas de uso por barbearia (só a quantidade de pessoas na equipe, do índice central).
