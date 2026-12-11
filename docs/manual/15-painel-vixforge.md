# 15. Painel BarberVix (equipe da plataforma)

[← Manual](README.md) · Base SaaS S3 e S4 · Perfil: administrador da plataforma (equipe Vixforge)

Este capítulo é para a **equipe da Vixforge**, não para a barbearia. O painel cadastra as
barbearias que usam o BarberVix e cuida do cadastro de cada uma. Ele **não mostra** clientes,
agenda, caixa nem qualquer dado da operação.

O painel fica **só no endereço do BarberVix** (`barbervix.vixforge.com.br`): entre por ele, em
**Equipe BarberVix**, e o painel abre direto. Por esse endereço só entra a equipe BarberVix; pelo
endereço de uma barbearia o painel não aparece. O acesso é dado no servidor, por comando, e nunca
pela tela.

![Painel Vixforge](img/15-painel-vixforge.png)

## Cadastrar uma barbearia
Toque em **Nova barbearia** e preencha:
- **Nome da barbearia**;
- **Endereço**: sugerido a partir do nome. A tela avisa se ele está livre;
- **Nome** e **e-mail do proprietário**.

![Nova barbearia](img/15-nova-barbearia.png)

Depois de **Cadastrar**:
- Se o e-mail ainda não tem conta, o proprietário recebe um e-mail com o link para **criar a
  senha** (vale 72 horas). Nenhuma senha aparece na tela. Se o link vencer, abra a barbearia e
  toque em **Reenviar convite ao dono**.
- Se o e-mail já tem conta, nada muda nela. O proprietário recebe o aviso e entra pelo endereço da
  barbearia com a senha de sempre.
- Em produção, a barbearia aparece como **Criando banco** por alguns instantes. O endereço passa a
  funcionar quando ela fica **Ativa**.

## Cuidar de uma barbearia
Toque na barbearia da lista.

![Barbearia no painel](img/15-barbearia.png)

- **Suspender** pede um motivo. Ninguém entra e o endereço mostra "indisponível", mas os dados ficam
  intactos. **Reativar** volta ao normal.
- **Tentar de novo** aparece quando a criação do banco falhou.
- **Endereço:** pode ser trocado. O endereço antigo continua levando ao novo por 90 dias, e só essa
  barbearia pode voltar a usá-lo.
- **Limite de unidades:** vazio é sem limite. Se a barbearia já tem mais unidades que o limite, o
  painel avisa. Nenhuma é apagada, só não dá para criar novas.
- **Recursos:** *Personalização (temas e cores)*. Desligado, a barbearia volta ao tema padrão, e a
  escolha dela reaparece se o recurso for religado.

Toda ação do painel fica registrada na auditoria da plataforma (quem, quando e o que mudou).

## Barbearia de demonstração
Para apresentar o BarberVix a um cliente, cadastre uma barbearia com a opção **Barbearia de
demonstração** ligada. Ela já nasce **viva**, com tudo no dia e na hora de hoje:
- três barbeiros e a recepção;
- clientes;
- duas semanas de atendimentos pagos;
- caixa aberto;
- gente aguardando na fila e alguém na cadeira;
- agenda do dia e de amanhã.

A opção só existe no cadastro. Uma barbearia real nunca vira demonstração.

![Barbearia de demonstração](img/15-demonstracao.png)

Dentro dela, um aviso lembra que os dados são fictícios. Depois da apresentação, toque em
**Restaurar demonstração**:
- **Quem pode:** o proprietário, confirmando a senha, ou a Vixforge, pelo painel.
- **O que acontece:** tudo o que foi feito é apagado, e a barbearia volta pronta para o próximo
  cliente, de novo com os dados de hoje. Leva alguns segundos.
- **Contas de equipe:** `recepcao@demo.barbervix.local` e `joao@demo.barbervix.local`, com senha
  `demo12345`.

Entre 21h e 8h a unidade está fechada. Por isso a fila aparece vazia, mas a agenda, o caixa e os
relatórios continuam lá.
