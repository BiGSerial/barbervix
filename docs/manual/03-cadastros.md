# 3. Cadastros: profissionais, serviços, folgas e clientes

[← Manual](README.md) · Entrega 1.2

Esses cadastros deixam a unidade pronta para a agenda. Proprietário e gerente cadastram. Os outros
perfis consultam.

## Profissionais

Quem atende, onde atende e que serviços faz. Abra **Expediente** para definir os dias, os horários de
trabalho e as pausas (ex.: almoço das 12h às 13h).

![Profissionais](img/03-profissionais.png)

- O **nome de exibição** ("João S.") aparece na agenda e na TV. Ele é único na barbearia.
- Para o profissional usar o app, ligue o cadastro a uma pessoa da equipe. Aparece a marca
  **Tem acesso**.
- Cada profissional pode ter uma duração própria por serviço (um barbeiro mais rápido, por exemplo).
- O mesmo profissional não pode ter expediente sobreposto, nem em unidades diferentes.

## Serviços

Nome, duração, intervalo de limpeza depois do serviço e preço. Cada unidade pode ter um preço próprio.

![Serviços](img/03-servicos.png)

Serviço não se apaga, só se desativa: o histórico das comandas depende dele. Mudar o preço não muda
agendamentos nem comandas já feitos.

No menu **⋯** de cada serviço fica a **Ficha técnica e margem** ([cap. 13](13-ficha-tecnica-e-margem.md)).

## Folgas e bloqueios

Folgas, férias, feriados e horários bloqueados. Durante um bloqueio a agenda não oferece horário.

![Folgas e bloqueios](img/03-folgas.png)

## Clientes

Nome é obrigatório. Telefone e e-mail são opcionais e ficam cifrados.

![Clientes](img/03-clientes.png)

- A busca aceita parte do nome, ou o telefone ou e-mail **completos**. Não há busca por parte do
  telefone, porque isso exigiria guardá-lo sem cifra.
- Se o telefone já for de outro cliente, o sistema avisa e oferece usar o cadastro existente, em vez
  de criar um repetido.
- O profissional vê só o nome do cliente, sem telefone.

### Foto do cliente no painel

No cadastro do cliente, a parte **Foto no painel da TV** permite colocar a foto dele, que aparece na
TV quando ele for chamado. Ela só pode ser enviada depois de marcar que **o cliente autorizou**. O
sistema guarda quem marcou e quando. **Remover foto** apaga a imagem na hora e retira a autorização.
Sem foto, a TV mostra as iniciais.

![Foto do cliente no painel](img/03-cliente-foto-tv.png)
