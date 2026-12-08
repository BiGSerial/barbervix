# Como contribuir com o BarberVix

Obrigado pelo interesse. O BarberVix é mantido pela **Vixforge Softwares** e é distribuído sob a
licença [AGPL-3.0](LICENSE).

## Como as mudanças entram

- Só o mantenedor publica diretamente nas branches `develop` e `main`.
- Quem é de fora contribui por **fork + pull request** para a `develop`. O PR só entra depois da
  aprovação do mantenedor (`CODEOWNERS`).
- As branches protegidas não aceitam force push nem exclusão, e o histórico é linear (squash ou rebase).
- Na primeira contribuição, as automações (GitHub Actions) só rodam depois que o mantenedor aprova.

## Antes de abrir um PR

1. Abra uma issue descrevendo o problema ou a proposta. Mudanças grandes sem conversa prévia podem
   ser recusadas.
2. Leia o [`AGENTS.md`](AGENTS.md). As regras dele são inegociáveis, principalmente:
   - **regra de negócio só no backend**: a interface apenas mostra e envia dados;
   - **nada financeiro, de pagamento ou de dado pessoal sem regras e estados de erro** escritos em `docs/`;
   - **pagamentos só registrados**: o projeto não integra Pix, cartão ou débito;
   - **sem atribuição de IA** em commits, PRs ou documentos (sem `Co-Authored-By` de ferramentas).
3. Escreva ou atualize a regra em `docs/` antes do código.
4. Rode as verificações:

```bash
cd backend && ./vendor/bin/pest && ./vendor/bin/phpstan analyse && ./vendor/bin/pint --test
cd web && npm run typecheck && npm run lint && npm run build
```

5. Revise o [checklist de segurança](docs/seguranca/checklist.md) e o [inventário LGPD](docs/lgpd/inventario.md).

## Dados pessoais

Nunca coloque dado real de cliente ou de funcionário (nome, telefone, e-mail, CPF) em issues, PRs,
testes, capturas de tela ou logs. Use dados fictícios.

## Vulnerabilidades

Não abra issue pública. Siga o [`SECURITY.md`](SECURITY.md).

## Licença das contribuições

Ao enviar uma contribuição, você concorda que ela seja distribuída sob a AGPL-3.0, a mesma licença do
projeto.
