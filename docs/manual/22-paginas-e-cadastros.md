# 22. Páginas, cadastros, área do cliente e e-mails

[← Manual](README.md) · Entrega 1.37 · Perfis: visitantes, clientes, profissionais, donos e a equipe da Vixforge

## A página do BarberVix

Quem abre o endereço principal do BarberVix sem estar logado vê a apresentação do sistema e dois
caminhos:
- **Cadastrar minha barbearia**;
- **Sou profissional**.

![Página do BarberVix](img/22-pagina-barbervix.png)

## Criar conta (profissional ou dono)

1. Toque em **Criar conta**, escolha **Profissional** ou **Dono de barbearia** e preencha nome,
   e-mail e senha (mínimo de 10 caracteres, com letras e números).
2. Abra o e-mail **Confirme seu e-mail** e toque no botão. A conta só é criada nessa hora, e você
   já entra.

![Criar conta](img/22-criar-conta.png)

Esqueceu a senha? Na tela de entrar, toque em **Esqueci minha senha**. O link chega por e-mail e
vale por 60 minutos.

## Profissional: entrar numa barbearia

Uma conta serve para trabalhar em quantas barbearias você quiser. Há dois jeitos de entrar numa
equipe:
- **Você pede:** depois de entrar, informe o endereço da barbearia (pode ser só o nome, como
  `barbearia-demo`) e toque em **Enviar pedido**. O pedido fica como "Aguardando a barbearia" até
  a gerência responder, e a resposta chega por e-mail.
- **A barbearia convida:** o convite chega por e-mail e também aparece ao entrar (capítulo 2).

![Pedido para entrar](img/22-pedido-entrada.png)

Até o pedido ser aceito, você não vê nada da barbearia.

## Gerência: aceitar quem pediu para entrar

Em **Equipe**, a seção **Pedidos para entrar** mostra o nome, o e-mail e o recado de quem pediu.

![Pedidos para entrar](img/22-pedidos-equipe.png)

Em **Aceitar**, escolha a função e as unidades. Se a pessoa atende, deixe ligado **Criar o perfil
de profissional**: assim ela já aparece na agenda e na fila. Os serviços que ela faz são escolhidos
depois, em Profissionais.

![Aceitar na equipe](img/22-aceitar-pedido.png)

**Recusar** pede confirmação. A pessoa recebe a resposta por e-mail.

## Dono: cadastrar a barbearia

Com a conta de dono, preencha o nome da barbearia, o endereço na internet (o sistema avisa se já
está em uso) e a cidade. Depois, toque em **Enviar pedido de cadastro**.
- A equipe da Vixforge confere e aprova. Você recebe o e-mail **Sua barbearia está pronta** e
  entra como proprietário.
- Não há cobrança nesta fase.
- Se o pedido não for aprovado, o motivo aparece no seu acesso e chega por e-mail.

No **Painel Vixforge**, a seção **Pedidos de cadastro** mostra cada pedido, com **Aprovar** (dá
para ajustar o endereço antes) e **Recusar** (com motivo).

## A página da barbearia

Cada barbearia tem uma página no próprio endereço (por exemplo, `barbearia-demo.vixforge.com.br`).
- O modelo é o mesmo para todas: mudam só a **cor**, o **logo** e o **tema** escolhidos em **Marca
  da barbearia**.
- A página mostra os serviços (com preço, se a barbearia quiser), quem atende, as unidades com
  endereço, telefone, WhatsApp e horários.
- A foto de um profissional só aparece se ele a liberou para a TV.

![Página da barbearia](img/22-pagina-barbearia.png)

No celular:

![Página da barbearia no celular](img/22-pagina-barbearia-celular.png)

Em **Marca da barbearia → Página da barbearia**, a gerência escolhe:
- se a página fica no ar;
- se mostra os preços;
- se aceita cadastro de clientes.

![Página da barbearia nas configurações](img/22-marca-pagina.png)

## Cliente: cadastro e Minha área

1. Na página da barbearia, toque em **Quero me cadastrar**. Informe nome, e-mail, celular
   (opcional) e marque a autorização. **Não pedimos CPF.**
2. Abra o e-mail **Confirme seu cadastro**: ele chega com a cor e o nome da barbearia.

![Cadastro do cliente](img/22-cadastro-cliente.png)

![E-mail de confirmação](img/22-email-cliente.png)

Ao confirmar, o cliente já cai na **Minha área**. Ela mostra:
- os próximos horários, com o botão de chegada;
- os atendimentos anteriores;
- os dados dele, que ele pode corrigir.

Para voltar depois, ele toca em **Ver meus horários** na página e recebe um link de entrada no
e-mail. É sem senha, e o link vale 15 minutos.

![Minha área](img/22-minha-area.png)

No celular, a Minha área pode ser **instalada na tela inicial** pelo menu do navegador ("Adicionar à
tela inicial"). Ela fica com o nome e a cor da barbearia.

**Pedir exclusão do meu cadastro** encerra o acesso e para os avisos. Na lista de Clientes, a
barbearia vê o selo **Pediu exclusão** e trata o pedido. Dados de atendimentos pagos podem precisar
ser guardados pelo prazo da lei fiscal. Clientes que vieram pela página aparecem com o selo **Veio
pela página**.

## E-mails

Todos os e-mails saem com o mesmo visual, com a marca de quem envia:
- BarberVix, para conta e senha;
- a barbearia, para cadastro de cliente, entrada na área e respostas de pedidos.

Nenhum e-mail leva anexo, CPF ou valores.

Para quem instala o sistema:
- configure o SMTP do provedor transacional (`MAIL_*` no `backend/.env`, ver `.env.example`);
- mantenha o `queue:work` rodando;
- confira com `php artisan barbervix:email-teste voce@exemplo.com`.

No ambiente de teste, os e-mails ficam na caixa do Mailpit, em http://localhost:8025, e nada sai
para a internet.
