# ConvertaX Automation Hub

Hub interno de automacoes para operacao Zendesk + WhatsApp, com autenticacao por sessao, multi-cliente e monitoramento operacional.

Ambiente atual: `automacao.convertax.com.br`.

## Visao geral

Este projeto centraliza:

- Automacao de **filho resolvido -> comentario interno + tag no pai** (BetVip e Ana Gaming).
- Automacao de **fechar em 45s** (somente BetVip).
- **Relatorio operacional WhatsApp** a cada 10 minutos via Z-API.
- Painel de monitoramento com logs, testes e reprocessamentos.
- Auditoria e recuperacao de pendencias do dia para cenarios em que o sistema ficou fora do ar.

## Estrutura

- `public/`: endpoints web, dashboard, monitor e runners.
- `private/`: `.env`, seeds e arquivos internos.
- `private/queue/`: fila de jobs.
- `log/` e/ou `private/logs/`: logs operacionais (depende do `LOG_DIR` configurado).

## Principais endpoints

### Login e painel

- `public/login.php`
- `public/hub_automacoes.php`
- `public/automation_monitor.php`

### Webhooks

- Fechar em 45s (BetVip): `public/webhook_close_after_solved.php`
- Filho resolvido (BetVip): `public/webhook_child_solved_notify_parent.php`
- Filho resolvido (Ana Gaming): `public/webhook_child_solved_notify_parent_anagaming.php`

### Execucao / manutencao

- Runner de fila: `public/run_jobs.php`
- Runner de relatorio WhatsApp: `public/run_flash_report.php`
- Reprocessar 1 ticket filho manualmente: `public/retry_child_solved_parent.php`
- Auditoria do dia (consulta): `public/audit_child_solved_today.php`
- Recuperacao do dia (simulacao/real): `public/reprocess_child_solved_today.php`

## Regras de negocio ativas

### 1) Filho resolvido -> atualizar pai

- Recebe webhook de ticket filho resolvido.
- Enfileira job `child_solved_notify_parent`.
- Runner busca `child_of:ID` no Linked Data.
- Se pai estiver aberto/hold/solved: adiciona comentario interno + tag `filho_resolvido_n2`.
- Se pai estiver `closed`: cria follow-up e aplica a tag no follow-up.

### 2) Fechar em 45 segundos (somente BetVip)

- Recebe webhook quando status muda para `solved`.
- Aguarda 45s via fila.
- Fecha apenas se o ticket continuar `solved`.

### 3) WhatsApp relatorio 10 min

- Cron dispara `run_flash_report.php`.
- Gera resumo operacional.
- Envia para `WHATSAPP_GROUP_IDS` via Z-API.

## Auditoria e recuperacao (quando ficou fora do ar)

No monitor da automacao `child_solved_notify_parent`:

- **Auditar BetVip + Ana Gaming**: lista filhos resolvidos do dia e verifica se o pai recebeu update.
- **Simular reprocessamento**: calcula o que seria aplicado sem alterar tickets.
- **Reprocessar pendentes (REAL)**: aplica atualizacao em lote.

Regra de seguranca aplicada no reprocessamento:

- So processa quando o **filho esta `solved`** no momento da execucao.
- Se o filho nao estiver `solved`, o item e pulado com motivo `child_not_solved`.

## Configuracao de ambiente (`private/.env`)

### Zendesk BetVip

- `ZENDESK_SUBDOMAIN`
- `ZENDESK_EMAIL`
- `ZENDESK_API_TOKEN`
- `CHILD_SOLVED_WEBHOOK_SECRET`
- `CHILD_PARENT_LINKED_DATA_FIELD_ID`

### Zendesk Ana Gaming

- `ANAGAMING_ZENDESK_SUBDOMAIN`
- `ANAGAMING_ZENDESK_EMAIL`
- `ANAGAMING_ZENDESK_API_TOKEN`
- `ANAGAMING_CHILD_SOLVED_WEBHOOK_SECRET`
- `ANAGAMING_CHILD_PARENT_LINKED_DATA_FIELD_ID`

### Seguranca e sistema

- `WEBHOOK_SHARED_SECRET`
- `CRON_SHARED_SECRET`
- `FLASH_REPORT_TIMEZONE=America/Sao_Paulo`
- `MYSQL_*`

### WhatsApp (Z-API)

- `WHATSAPP_PROVIDER=z_api`
- `WHATSAPP_ZAPI_BASE_URL`
- `WHATSAPP_ZAPI_INSTANCE_ID`
- `WHATSAPP_ZAPI_INSTANCE_TOKEN`
- `WHATSAPP_ZAPI_CLIENT_TOKEN`
- `WHATSAPP_GROUP_IDS`
- `WHATSAPP_DRY_RUN=0` (producao)

## Cron recomendado

```cron
* * * * * /usr/local/bin/php /home/convertax/automacao.convertax.com.br/public/run_jobs.php >> /home/convertax/automacao.convertax.com.br/log/cron_run_jobs.log 2>&1
*/10 * * * * /usr/local/bin/php /home/convertax/automacao.convertax.com.br/public/run_flash_report.php >> /home/convertax/automacao.convertax.com.br/log/cron_flash_report.log 2>&1
```

## Seguranca aplicada

- Bloqueio de acesso web a arquivos sensiveis e scripts de setup.
- Libera explicitamente apenas endpoints de webhook necessarios.
- Autenticacao por sessao no painel.
- Fallback por token apenas para operacoes administrativas/cron.

## Logs

- `webhook.log`: recebimento/rejeicao de webhook.
- `runner.log`: execucao de jobs e erros.
- `flash_report.log`: geracao de relatorio.
- `whatsapp_group.log`: envio para grupo.

## Recomendacoes operacionais

- Garantir permissao de escrita do Apache/PHP em `private/queue`.
- Manter timezone Brasil (`America/Sao_Paulo`) para correlacao de incidentes.
- Antes de executar recuperacao REAL, rodar simulacao para validar volume.

