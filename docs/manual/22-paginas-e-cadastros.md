# 22. Páginas, cadastros, área do cliente e e-mails

[← Manual](README.md) · Entrega 1.37 · Perfis: visitantes, clientes, profissionais, donos e a equipe BarberVix

## Cada um no seu endereço

O BarberVix é a empresa que cria e cuida da conta de cada barbearia. Por isso há dois tipos de
endereço:
- **o do BarberVix** (`barbervix.vixforge.com.br`): a apresentação do sistema e a entrada da equipe
  BarberVix, que cria as barbearias. Ninguém de barbearia entra por aqui; quem tentar vê o aviso
  "Entre pelo endereço da sua barbearia";
- **o de cada barbearia** (por exemplo, `barbearia-demo.vixforge.com.br`): a página dela para os
  clientes e a entrada do dono e da equipe. Por esse endereço só aparece essa barbearia.

## A página do BarberVix

Quem abre o endereço do BarberVix vê a apresentação do sistema, o botão **Quero o BarberVix na minha
barbearia** (abre um e-mail para a equipe BarberVix) e a explicação para quem já é cliente.

![Página do BarberVix](img/22-pagina-barbervix.png)

## Dono: primeiro acesso

A equipe BarberVix cria a barbearia (ou a rede) no painel dela (capítulo 15). O dono recebe o e-mail
**"Sua barbearia já está no BarberVix"**, com o endereço da barbearia e o botão **Criar minha senha**.
O link vale 72 horas e funciona uma vez só. Criada a senha, ele já entra no painel da barbearia.
Se o link vencer, peça à equipe BarberVix para reenviar.

Esqueceu a senha? Na tela de entrar da sua barbearia, toque em **Esqueci minha senha**. O link chega
por e-mail e vale por 60 minutos.

## Profissional: entrar numa barbearia

Uma conta serve para trabalhar em quantas barbearias você quiser. Há dois jeitos de entrar numa
equipe:
- **Você pede:** abra a página da barbearia (peça o endereço a ela) e, no rodapé, toque em
  **Trabalha aqui? Peça para entrar na equipe**. Preencha nome, e-mail e senha (mínimo de 10
  caracteres, com letras e números) e confirme pelo e-mail. A conta é criada nessa hora e o pedido
  já vai para a gerência. A resposta chega por e-mail.
- **A barbearia convida:** o convite chega por e-mail e também aparece ao entrar (capítulo 2).

Para pedir entrada em outra barbearia, entre pelo endereço dela com a mesma conta e toque em
**Enviar pedido**.

![Criar conta de profissional](img/22-criar-conta.png)

![Pedido enviado](img/22-pedido-entrada.png)

Até o pedido ser aceito, você não vê nada da barbearia.

## Gerência: aceitar quem pediu para entrar

Em **Equipe**, a seção **Pedidos para entrar** mostra o nome, o e-mail e o recado de quem pediu.

![Pedidos para entrar](img/22-pedidos-equipe.png)

Em **Aceitar**, escolha a função e as unidades. Se a pessoa atende, deixe ligado **Criar o perfil
de profissional**: assim ela já aparece na agenda e na fila. Os serviços que ela faz são escolhidos
depois, em Profissionais.

![Aceitar na equipe](img/22-aceitar-pedido.png)

**Recusar** pede confirmação. A pessoa recebe a resposta por e-mail.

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
- a barbearia, para boas-vindas do dono, conta de profissional, nova senha pedida no endereço dela,
  cadastro de cliente, entrada na área e respostas de pedidos;
- BarberVix, para o que é pedido no endereço do BarberVix.

Nenhum e-mail leva anexo, CPF ou valores.

Para quem instala o sistema:
- configure o SMTP do provedor transacional (`MAIL_*` no `backend/.env`, ver `.env.example`);
- mantenha o `queue:work` rodando;
- confira com `php artisan barbervix:email-teste voce@exemplo.com`.

No ambiente de teste, os e-mails ficam na caixa do Mailpit, em http://localhost:8025, e nada sai
para a internet.
