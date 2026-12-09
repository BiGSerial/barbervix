# 15. Painel Vixforge (equipe da plataforma)

[← Manual](README.md) · Base SaaS S3 · Perfil: administrador da plataforma (equipe Vixforge)

Este capítulo é para a **equipe da Vixforge**, não para a barbearia. O painel cadastra as
barbearias que usam o BarberVix e cuida do cadastro de cada uma. Ele **não mostra** clientes,
agenda, caixa nem qualquer dado da operação.

Quem tem acesso ao painel entra direto nele depois do login. Quem também trabalha numa barbearia vê
o atalho **Painel Vixforge** na tela de escolha de barbearia. O acesso é dado no servidor, por
comando, e nunca pela tela.

![Painel Vixforge](img/15-painel-vixforge.png)

## Cadastrar uma barbearia
Toque em **Nova barbearia** e preencha:
- **Nome da barbearia**;
- **Endereço**: sugerido a partir do nome. A tela avisa se ele está livre;
- **Nome** e **e-mail do proprietário**.

![Nova barbearia](img/15-nova-barbearia.png)

Depois de **Cadastrar**:
- Se o e-mail ainda não tem conta, aparece uma **senha provisória**. Ela é mostrada **só nessa hora**:
  copie e entregue ao proprietário. Ele troca a senha no primeiro acesso.
- Se o e-mail já tem conta, nada muda nela. O proprietário entra com a senha de sempre e vê a
  barbearia nova.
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
