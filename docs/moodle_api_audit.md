# Auditoria de Compatibilidade de APIs do `mod_iassign`

Auditoria feita no código do plugin (`v3.0.17`), com foco em compatibilidade com o **Moodle 4.5 LTS (PHP 8.3)**, o **Moodle 5.3 LTS (PHP 8.3/8.4)** e os critérios do **Moodle Plugins Directory / Marketplace**.

Cada item abaixo registra o status atual na branch `eduardo-testes-moodle-legado` (PR `#10`) ou a issue correspondente no milestone **Release 3.1**.

## Resumo Geral

O código não usa funções PHP removidas no PHP 8.x (`strftime`, `utf8_encode`, `mysql_*`, `create_function`) nem parâmetros nullable implícitos do PHP 8.4. Também não há chamadas a `get_context_instance()`, `->pix_url()`, `get_extra_user_fields()` ou classes `\external_*`.

As quebras críticas para o Moodle 4.3, 4.4, 4.5 LTS e 5.2 foram resolvidas com correções mínimas e atômicas. Os itens pendentes estão organizados em issues específicas para validação no Moodle 5.2 e 5.3 LTS (`#4`) e para os bloqueadores obrigatórios do Moodle Marketplace (`#5` a `#9`).

## 1. Crítico (quebra no Moodle 4.5 LTS e no Moodle 5.3 LTS)

1. **`print_error()` removido no Moodle 4.5 (MDL-74484):** `[Resolvido em 1581486 e 9e6d969]` 56 chamadas em 9 arquivos (`locallib.php`, `view.php`, `grade.php`, `ilm_handlers/java.php`, `ilm_handlers/html5.php`, `backup/moodle2/restore_iassign_stepslib.php`, `index.php`, `mod_form.php` e `ilm_security.php`). No Moodle 4.5+ lança erro fatal `Call to undefined function print_error()`. Substituído por `throw new \moodle_exception(...)` e adicionado `global $CFG` em `iassign::action()`.
2. **`iassign_log::add_log()` falha em CLI, upgrade e PHPUnit (`locallib.php`):** `[Resolvido em 3ffc2f2]` acessava `$_SERVER['REMOTE_ADDR']` e `$_SERVER['HTTP_USER_AGENT']` diretamente, inserindo `null` em colunas `NOT NULL` de `{iassign_log}` (`dml_write_exception`). Passou a usar `getremoteaddr()` e string vazia como fallback.
3. **Backup e restore quebrados por debug ativo e `exit(0)`:** `[Resolvido em e205454 e d571012]` `backup/moodle2/restore_iassign_stepslib.php` chamava `ilm_debug/escreva.php` (que imprimia HTML e chamava `exit(0)`) e `backup_iassign_stepslib.php` chamava `echo` e `writeContentBIS()`. Também havia checagem de permissão de calendário bloqueando o restore. As chamadas de debug foram removidas, `table_exists('iassign')` passou a usar o gerenciador do banco e `add_calendar()`/`update_calendar()` passaram `false` em `$checkcapability`.
4. **`settings.php` com `exit()`, erro de SQL e `array_key_exists()` em objeto:** `[Resolvido em 5cd4322 e 8342c98]` `if (!is_siteadmin()) exit()` quebrava CLI, cron e perfis gerentes, o SQL omitia `:parent` e `array_key_exists()` em `SimpleXMLElement` lançava `TypeError` no PHP 8. Substituído por retorno antecipado fora de `fulltree`/web/admin, timeout de 2 s nas consultas XML remotas, placeholder `:parent` e `isset($upgrade_xml->description->$lang)`.
5. **Elemento `htmleditor` removido no Moodle 3.10 (`params_form.php`):** `[Resolvido em c40c610]` gerava erro fatal ao abrir o formulário de parâmetros do iLM. Substituído por `'editor'` com adaptação do campo `description` em `locallib.php`.
6. **`index.php` bloqueia acesso direto e chama `add_to_log()`:** `[Resolvido em 9e6d969]` checava `MOODLE_INTERNAL` antes de `config.php` e chamava `add_to_log()`. Removida a checagem indevida e substituído por `\mod_iassign\event\course_module_instance_list_viewed`.
7. **Função global `record_exists()` removida no Moodle 2.0 (`lib.php`):** `[Resolvido em 27313e9]` erro fatal em `iassign_scale_used_anywhere()`. Corrigido para usar `global $DB` e `$DB->record_exists()`.
8. **Concatenação de string com `+` em `db/install.php`:** `[Resolvido em 8d73ba5]` lançava `TypeError` no PHP 8.0+ em caso de erro na instalação. Trocado `+` por `.`.
9. **String vazia em filtro inteiro (`locallib.php`):** `[Resolvido em 458bb5e]` passava `""` para a coluna inteira `iassign_statementid` em `delete_records()`. Protegido para executar apenas quando `(int)$iassign_statementid > 0`.
10. **`document.forms['mform1']` (`iassign_form.php`, `settings_form.php`, `locallib.php`):** `[Mantido sem alteração após validação]` verificado em execução real no Moodle 4.5.17 LTS e no Moodle 5.2.6 (o formulário continua renderizando `id="mform1"` e o popup `ilm_manager.php` selecionou o arquivo normalmente no teste E2E). Reavaliar nos testes do Moodle 5.3 LTS (issue `#4`).
11. **`echo` de debug antes de `header()` e `redirect()` (`settings_ilm.php`):** `[Resolvido em 6a5d8ef]` quebrava redirecionamentos na importação e exclusão de iLMs. Removido.
12. **SQL específico de MySQL (`db/upgrade.php`, `iassign_form.php`, `restore_iassign_stepslib.php`):** `[Parcial]` `iassign_form.php` passou a usar `get_records_sql(..., 0, 1)` em `54c1ede` e `restore_iassign_stepslib.php` passou a usar `$DB->get_manager()->table_exists('iassign')` em `e205454`. Comandos antigos `ALTER TABLE ... CHANGE` e `DROP INDEX` em `db/upgrade.php` ficam pendentes para revisão de portabilidade (issue `#9`).
13. **Outros bugs críticos de API:**
    - `lib.php`: `[Resolvido em 2fe778e e 3330e3c]` corrigidos os typos `gradiLMx` e `rawgradiLMx` para `grademax` e `rawgrademax`, removido o espaço extra em `"iassign_submission "` e corrigido `$one_file->filename` para `$one_file->get_filename()`.
    - `locallib.php`: `$message->courseid` `[Resolvido em d8d03df]` em `send_alert_new_comment()`. A passagem de string em `$from` para `email_to_user()` foi `[Mantida sem alteração]` por ser suportada diretamente pelo core do Moodle 4.5+ (`is_string($from)` em `lib/moodlelib.php`).
    - `locallib.php` e `ilm_handlers/html5.php` (uso de jQuery `$()` sem `$PAGE->requires->jquery()`), `renderer.php` (classe inexistente `iassign_files`) e `settings_form.php` (`tinyMCE.activeEditor`, removido no Moodle 4.2): `[Pendente na issue #4]`.

### Bugs extras encontrados nos testes E2E

- **`action=auto_evaluate` com JavaScript corrompido (`locallib.php`):** `[Resolvido em 2150966]` um commit antigo (`cff987e`) havia substituído 31 linhas de JavaScript por um trecho inválido, causando `SyntaxError` no navegador. Código restaurado.
- **Erro fatal em `ilm_security.php` quando o arquivo não existe:** `[Resolvido em 839b3f6]` `$fs->get_file_by_id()` retornava `false` e o código chamava `get_content()` sobre booleano. Adicionado retorno HTTP 404 limpo.

## 2. Crítico (quebra específica no Moodle 5.3 LTS e PHP 8.3/8.4)

1. **`FEATURE_GROUPMEMBERSONLY` removido no Moodle 5.3 (MDL-83231, `lib.php`):** `[Resolvido em 13c3e47]` causaria erro fatal `Undefined constant "FEATURE_GROUPMEMBERSONLY"` ao carregar o plugin no Moodle 5.3. Removido de `iassign_supports()`.
2. **Bootstrap 5.3 no Moodle 5.0 a 5.3 (`locallib.php`):** `[Pendente na issue #4]` o tema Boost migrou para Bootstrap 5.3 e o tema Classic foi removido no 5.3. No Moodle 5.2 o `bs4-compat.js` ainda cobre parte dos atributos legados, mas atributos `data-toggle`, `data-dismiss`, `data-target`, classes `.close`, `.badge-primary`, `.badge-pill` e chamadas jQuery `$(...).modal()` e `$(...).tooltip()` precisam ser validados e atualizados para o Moodle 5.3 LTS.
3. **Diretório `/public` no Moodle 5.1+ (MDL-83424):** `[Parcial]` o ambiente containerizado já detecta `/public` (`c3b54c0`) e o plugin foi validado no Moodle 5.2.6. Escritas em `$CFG->dirroot/mod/iassign/ilm/` ou `ilm_debug/` e dependências de `$_SERVER['DOCUMENT_ROOT']` ou caminhos relativos precisam ser revistas para instalações com `/public` somente leitura (issues `#4` e `#9`).
4. **Remoção de `editor_atto` (Moodle 5.0) e `editor_tinymce` (Moodle 4.2):** `[Pendente na issue #4]` referências em `settings.php`, `ilm_manager.php` e `settings_form.php`.
5. **Avisos e erros no PHP 8.3/8.4:**
   - Conversão implícita de float para chave int em `SUM(grade)` (`locallib.php`): `[Resolvido em 6c7ba1f]` passou a usar `$DB->get_field_sql()`.
   - `json_decode(null)` em `iassign_language` (`locallib.php`): `[Resolvido em 063df71]` adicionado cast para string antes de `json_decode()`.
   - Variáveis e índices indefinidos: `[Parcial]` corrigidos em `restore_iassign_stepslib.php` (`e205454`), `settings_activities.php` (`d005b40`) e `iassign_form.php` (`54c1ede`). Permanece `ilm_manager.php:167` para verificação na issue `#4`.
   - 19 atribuições por referência de retorno de método (`= &`) em `mod_form.php`, `ilm_manager_form.php`, `iassign_form.php` e `params_form.php`: `[Adiado / revisar com PHP 8.4 na issue #4]`.

## 3. Avisos e Depreciações

- **Legacy cron removido no Moodle 4.3 (MDL-61165):** `[Resolvido em ec5ec7f]` removidos `$plugin->cron = 60;` (`version.php`) e `iassign_cron()` (`lib.php`).
- **Chave `'legacy'` em `db/access.php`:** `[Resolvido em 3ef07a9]` substituída por `'archetypes'` nas 9 capabilities antigas.
- **Eventos e log legado:** `[Parcial]` `get_legacy_logdata()` removido e precedência de `if ($this->contextlevel != CONTEXT_MODULE)` corrigida nos 9 eventos em `classes/event/` (`c220656`). Remoção de `db/log.php` e adição de `get_objectid_mapping()` ficam `[Adiados]` para etapa pós-release.
- **`iassign_supports()` (`lib.php`):** `[Resolvido em fe9c085 e 13c3e47]` removido `case FEATURE_GRADE_HAS_GRADE` duplicado e adicionado `FEATURE_MOD_PURPOSE => MOD_PURPOSE_ASSESSMENT`.
- **`$PAGE->set_url()` e `set_context()` em `settings_activities.php`:** `[Resolvido em d005b40]`.
- **`XMLDB_UNSIGNED` e schema de `db/install.xml`:** `[Adiado]` `db/upgrade.php` possui 23 usos de `XMLDB_UNSIGNED` e blocos fora de ordem cronológica. `db/install.xml` possui typo `xsi:noNamespaceScheiaLocation` e atributos legados (`UNSIGNED`, `ENUM`, `PREVIOUS`, `NEXT`).
- **Outros itens de baixa prioridade:** `[Adiado]` ícones Font Awesome 4 (`fa-*-o`), `$PAGE->requires->jquery()`, `?` extra em `new moodle_url('/admin/settings.php?', ...)` e mapeamento de `IASSIGNINDEX` em `restore_iassign_activity_task.class.php`.

## 4. Requisitos para o Moodle Marketplace (Plugins Directory)

1. **Privacy API (GDPR) ausente:** `[Pendente na issue #5]` criar `classes/privacy/provider.php` cobrindo as 8 tabelas com dados de usuários, a preferência `iassign_group_autosync` e as áreas de arquivo.
2. **Vulnerabilidades de segurança (bloqueiam aprovação):** `[Parcial, restante na issue #6]`
   - `upgrade_files.php` (script público sem autenticação que apagava `id=8` de `{iassign_ilm}`): `[Resolvido em 880aac7]` arquivo removido.
   - `settings_ilm.php` e `settings_params.php` sem `require_capability('moodle/site:config', ...)`: `[Resolvido em 3bc1269]` checagem adicionada.
   - Pendências na issue `#6`: controle de acesso em `ilm_security.php` (hoje sem `require_login()`), `require_sesskey()` em `settings_ilm.php` e `settings_params.php`, remoção de `eval()` em `locallib.php` e `settings_form.php`, parametrização de SQL concatenado, substituição do acesso direto a `$_GET`/`$_POST`/`$_REQUEST`/`$_SESSION` e validação do carregamento XML remoto em `settings.php`.
3. **Arquivos residuais para remover antes da release:** `[Pendente na issue #7]` `ilm_debug/`, `view.html`, `db/upgrade_202*.php`, `backup/moodle2/restore_iassign_stepslib_funciona_simplificado.php` e `ilm_handlers/html5.php_tentativa` (`upgrade_files.php` já removido em `880aac7`).
4. **Metadados em `version.php`:** `[Pendente na issue #8]` definir `$plugin->supported = [405, 503];` e atualizar `$plugin->requires` e `$plugin->version` (`$plugin->cron` já removido em `ec5ec7f`).
5. **Padrões Moodle:** `[Pendente na issue #9]` adicionar `defined('MOODLE_INTERNAL') || die();` nos 11 arquivos de biblioteca faltantes, ajustar prefixos Frankenstyle, parar de atualizar `{files}` diretamente via `$DB->update_record()`, criar ícone `pix/monologo.svg` vetorial puro, implementar `iassign_reset_userdata()` e incluir o arquivo `LICENSE` (GPL v3).
