# 2. Administração: unidades, equipe, marca e histórico

[← Manual](README.md) · Entregas 1.1, 1.1b, 1.1c e 1.21 · Perfis: proprietário e gerente

## Unidades

Cada endereço da barbearia é uma **unidade**, com nome, cidade, fuso horário e localização. A
localização (com o raio em metros) libera o **check-in pelo celular** do cliente
([cap. 5](05-presenca-e-fila.md)).

![Unidades](img/02-unidades.png)

Na mesma tela ficam o horário de funcionamento, as cadeiras (com setor, como "Salão" ou "Mezanino"),
as formas de pagamento e a tolerância de atraso. Em **Editar dados** ficam também:
- **Prazo do check-in do agendado:** até quando o agendado precisa chegar para manter a prioridade na
  fila. O padrão é até 15 min antes do horário.
- **Prioridade do agendado vale:** *desde o check-in* (padrão) ou *a partir do horário marcado*.

Veja como isso muda a fila no [cap. 5](05-presenca-e-fila.md).

## Equipe

Aqui ficam as pessoas que acessam o sistema, com o perfil e as unidades onde cada uma trabalha.

![Equipe](img/02-equipe.png)

Ninguém é colocado na equipe sem aceitar: a barbearia **convida** pelo e-mail.

**Convidar pessoa**
1. Toque em **Convidar pessoa** e informe o nome e o e-mail.
2. Escolha a função (perfil) e as unidades.
3. Toque em **Enviar convite**. A pessoa recebe um e-mail com o link, que vale **7 dias**.

![Convidar pessoa](img/02-equipe-convidar.png)

O convite aparece em **Convites** até ser respondido. No menu **⋯** dá para **Reenviar** (gera um
link novo; o anterior para de funcionar) ou **Cancelar convite**. Convite vencido pode ser reenviado.

**O que a pessoa convidada vê**

Ao abrir o link, ela vê a barbearia, a função e a validade do convite.
- **Quem ainda não usa o BarberVix** confirma o nome, cria a própria senha e toca em **Criar conta e
  entrar**. Não existe mais senha provisória para entregar.
- **Quem já tem conta** (por exemplo, trabalha em outra barbearia) toca em **Entrar para aceitar** e
  entra com a senha que já usa. O convite também aparece na tela **Escolher barbearia**, com
  **Aceitar** e **Recusar**.
- Também dá para **recusar**. Nesse caso nada é criado.

<img src="img/02-convite.png" alt="Convite aberto no celular" width="320">

Quem trabalha em mais de uma barbearia usa a mesma conta e escolhe onde vai trabalhar ao entrar. Cada
barbearia vê só os dados dela.

Regras do sistema:
- ninguém concede um perfil acima do próprio;
- ninguém altera o próprio acesso;
- a barbearia sempre mantém pelo menos um proprietário ativo;
- o sistema não conta à barbearia se o e-mail convidado já usa o BarberVix em outro lugar;
- convites encerrados são apagados depois de 30 dias (o histórico continua).

## Marca da barbearia

Logo, nome que aparece e cor principal. A prévia mostra o tema claro e o escuro. O sistema ajusta o
tom para manter o texto legível (contraste AA).

![Marca da barbearia](img/02-marca.png)

O logo aceita PNG, JPG ou WebP de até 2 MB. Fotos têm a localização e outros dados ocultos removidos.

### Tema
Em **Tema**, escolha os tons de fundo da barbearia: **Clássico** (creme), **Grafite**, **Azul noite**
ou **Madeira**.
- Ao tocar num tema, o app inteiro mostra a prévia. Para valer, toque em **Salvar marca**.
- Claro ou escuro continua sendo escolha de cada pessoa, em **Minhas preferências**.
- Todos os temas mantêm o texto legível (contraste AA), também com a cor da marca.
- **Painel da TV:** *Escuro* (padrão) ou *Claro*. A TV muda sozinha em alguns segundos.

![Tema da barbearia](img/02-tema.png)

## Histórico

Tudo o que foi feito no sistema, por quem e quando: acessos, mudanças de cadastro, caixa, comissão,
recibos e outros. **Nada aqui pode ser apagado ou alterado.** Use os filtros por assunto e toque num
registro para ver o antes e o depois.

![Histórico](img/02-historico.png)

Senhas, e-mails e telefones nunca entram no histórico.
