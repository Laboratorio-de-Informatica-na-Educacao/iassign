# Relatório de Testes e Compatibilidade do iAssign no Moodle

Resumo das atividades realizadas na branch `eduardo-testes-moodle-legado` para validar o `mod_iassign` (`v3.0.17`) no **Moodle 4.4.3**, **Moodle 4.5.17 LTS** e **Moodle 5.2 (`v5.2.6`)** com **PHP 8.3**, testar a importação de cursos exportados, aplicar correções mínimas e estruturar os próximos passos rumo à **Release 3.1** no Moodle Marketplace.

## 1. Ambiente Containerizado (Podman)

Foi criado um ambiente isolado em `docker/` utilizando apenas projetos FOSS/OSS, sem instalar pacotes extras no sistema hospedeiro:

- **Imagem base (`docker/Dockerfile`):** `docker.io/moodlehq/moodle-php-apache:8.3` (imagem oficial do MoodleHQ com **PHP 8.3.37**, corrigida contra as vulnerabilidades **PHP2Shell** `CVE-2026-109618` e `CVE-2026-109619` sanadas a partir do PHP 8.3.36, e com `session.upload_progress.enabled = Off`).
- **Banco de dados:** `docker.io/library/mariadb:11.4` (`utf8mb4_unicode_ci`).
- **Versões do Moodle suportadas:** `4.4.3` (`v4.4.3`), `4.5` (`v4.5.17`, padrão) e `5.2` (`v5.2.6`), com detecção automática do diretório `/public` introduzido no Moodle 5.1 (MDL-83424).
- **Scripts auxiliares:** `docker/entrypoint.sh` (espera pelo MariaDB, persistência de `config.php`, instalação/upgrade via CLI com debug de desenvolvedor ativo e encadeamento com o entrypoint oficial do MoodleHQ) e `docker/moodle-env.sh` (comandos `build`, `up`, `sync`, `down`, `reset`, `logs` e `cli`, com volumes separados por versão e fallback automático para volume Podman em sistemas de arquivos `ntfs3` com ACLs).
- **Controle de versão:** a pasta local `curso-exportado/` foi adicionada ao `.gitignore` para nunca ser enviada ao Git.

## 2. Importação dos Cursos Exportados (`curso-exportado/`)

Os dois arquivos `.mbz` locais foram inspecionados e testados via `admin/cli/restore_backup.php`:

- **`backup-moodle2_4_4_3-course-519-2026_mac110_1-2026_12_08-nu.mbz`:** falhou no Moodle 4.4.3 e no Moodle 4.5.17 LTS com `error/restore_unknown_restore_type`. A inspeção direta do arquivo mostrou que todos os valores de tags e atributos nos XMLs internos (`moodle_backup.xml`, `course/course.xml`, `iassign.xml`) estão vazios, caracterizando um backup corrompido na exportação de origem. O sintoma corresponde ao bug conhecido do core do Moodle **MDL-84907** (incompatibilidade do Moodle 4.4.3 com **PCRE2 10.45+** no arquivo `backup/util/xml/xml_writer.class.php` do próprio Moodle — fora de `mod/iassign/` — cuja regex com `\x-` falha no `preg_replace()`, retorna `null` e grava todas as tags e atributos vazios sem abortar o backup; isso também explica por que o backup de setembro/2024 gerado no mesmo Moodle 4.4.3, antes do PCRE2 10.45, saiu com XMLs íntegros).
- **`backup-moodle2-course-503-com-vpl-sem-dados-alunos-2024_mac110_1-em-2024_09_21-moodle443p.mbz`:** após corrigir os bloqueadores do restore no plugin, foi restaurado com sucesso no **Moodle 4.4.3**, no **Moodle 4.5.17 LTS** e no **Moodle 5.2.6**, recuperando os **11 blocos iAssign** e os **45 enunciados** vinculados ao `iVProg`. Entretanto, o próprio `.mbz` de origem não contém os binários dos 124 arquivos `.ivph` listados no `files.xml` (0 de 124 presentes em `files/` dentro do arquivo), além de omitir outros anexos do curso.

## 3. Correções Mínimas Aplicadas

Seguindo uma abordagem conservadora (alterando o mínimo necessário do código, com um commit atômico por correção e validação prévia na documentação e no core do Moodle), foram aplicadas as correções abaixo. O detalhamento completo item a item, incluindo o que foi resolvido, o que foi mantido sem alteração e o que ficou pendente, está em [moodle_api_audit.md](moodle_api_audit.md).

### Instalação CLI, Configurações e Backup/Restore
- Fallback de `REMOTE_ADDR` (`getremoteaddr()`) e `HTTP_USER_AGENT` (`''`) em `iassign_log::add_log()` no `locallib.php`, evitando `dml_write_exception` por coluna `NOT NULL` em execuções CLI.
- Troca de `exit()` por retorno antecipado em `settings.php` fora de `fulltree`/web/admin, timeout de 2 s nas consultas de XML remoto de atualização dos iLMs (eliminando travamentos de minutos), correção de `array_key_exists()` em `SimpleXMLElement` (PHP 8) e correção do placeholder SQL `:parent`.
- Remoção de chamadas de debug ativas (`ilm_debug/escreva.php`, `writeContentBIS()` e `print`/`echo`) em `backup/moodle2/restore_iassign_stepslib.php` e `backup_iassign_stepslib.php`, correção de variáveis indefinidas e uso de `$DB->get_manager()->table_exists('iassign')`.
- Desativação da checagem de permissão de calendário (`$checkcapability = false`) em `activity::add_calendar()` e `update_calendar()` no `locallib.php`, permitindo restaurar cursos sem erro de permissão.

### APIs Removidas e Bugs no Moodle 4.3 a 5.3 / PHP 8.3
- Substituição de todas as chamadas ativas de `print_error()` (removida no Moodle 4.5, MDL-74484) por `throw new \moodle_exception(...)` em 8 arquivos e adição de `global $CFG` em `iassign::action()`.
- Remoção do bloqueio indevido de `MOODLE_INTERNAL` antes de `config.php` e substituição de `add_to_log()` pelo evento `\mod_iassign\event\course_module_instance_list_viewed` em `index.php`.
- Remoção de `get_legacy_logdata()` (que disparava `Invalid event functions defined` em `lib/classes/event/base.php:275`) e correção de precedência na checagem de `contextlevel` nas 9 classes legadas em `classes/event/`.
- Remoção do cron legado (`$plugin->cron` em `version.php` e função vazia `iassign_cron()` em `lib.php`, MDL-61165).
- Substituição de `record_exists()` global por `$DB->record_exists()`, correção de `gradiLMx`/`rawgradiLMx` para `grademax`/`rawgrademax`, remoção do espaço extra em `"iassign_submission "` e troca de `$one_file->filename` por `$one_file->get_filename()` em `lib.php`.
- Substituição do elemento removido `htmleditor` (MDL-62982) por `editor` em `params_form.php` com adaptação do campo `description` em `locallib.php`.
- Correção de concatenação de strings com `+` em `db/install.php` (evita `TypeError` no PHP 8).
- Proteção contra filtro vazio em coluna inteira ao limpar `iassign_security` em `iassign::view()`.
- Remoção de `echo` de debug antes de `header()` e `redirect()` em `settings_ilm.php`.
- Adição de `$message->courseid = $this->course->id` em `send_alert_new_comment()` no `locallib.php` (MDL-47162).
- Troca de `'legacy'` por `'archetypes'` nas 9 capabilities restantes em `db/access.php`.
- Uso de `$DB->get_field_sql()` no lugar de `get_records_sql()` + `key()` para `SUM(grade)` (evita truncamento de nota decimal no PHP 8) e cast para string em `json_decode()` na classe `iassign_language`.
- Configuração de `$PAGE->set_context()` e `$PAGE->set_url()`, correção do laço `< $sizeList` e propriedades em `settings_activities.php`.
- Uso de DML portável (`get_records_sql(..., 0, 1)`) no lugar de `LIMIT 1` e inicialização de `$idigeom = 0` em `iassign_form.php`.
- Restauração de 31 linhas de JavaScript corrompidas pelo commit antigo `cff987e` em `action=auto_evaluate` no `locallib.php` (descoberto nos testes E2E no Chromium).
- Retorno HTTP 404 limpo em `ilm_security.php` quando `$fs->get_file_by_id()` retorna `false` (evita erro fatal ao abrir atividade sem arquivo associado).
- Declaração de `FEATURE_MOD_PURPOSE => MOD_PURPOSE_ASSESSMENT` e remoção de `FEATURE_GROUPMEMBERSONLY` (MDL-83231, fatal no Moodle 5.3) e do case duplicado `FEATURE_GRADE_HAS_GRADE` em `lib.php`.

### Correções Críticas de Segurança
- Adição de `require_capability('moodle/site:config', context_system::instance())` em `settings_ilm.php` e `settings_params.php`.
- Remoção do script público obsoleto `upgrade_files.php`, que apagava o registro `id=8` de `{iassign_ilm}` sem autenticação.

## 4. Testes Realizados

- **Verificação sintática (`php -l`):** todos os arquivos PHP ativos do plugin aprovados sem erros.
- **Moodle 4.4.3 (`v4.4.3`, PHP 8.3.37):** instalação limpa com 6 iLMs registrados, restauração do curso 503 e 14/14 rotas HTTP autenticadas com debug ativo (`debug=32767`) sem erros.
- **Moodle 4.5.17 LTS (`v4.5.17`, PHP 8.3.37):** instalação limpa, restauração do curso 503, `backup.php`, `cron.php --keep-alive=0`, 14/14 rotas HTTP autenticadas limpas e testes E2E completos com **Playwright** usando `/usr/bin/chromium-browser`:
  - Fluxo completo professor e estudante: abertura do formulário `action=add`, troca de iLMs, popup `ilm_manager.php`, autoria online de `iQuestion`, seleção de arquivo para o formulário pai, criação de atividade, carregamento via `ilm_security.php` (HTTP 200), marcação de resposta e verificação no iframe, clique em **Save current state** (`iassign_submission_state`), clique em **Submit solution** (`iassign_submission` e `iassign_allsubmissions` com avaliação automática `grade=10`), e validação de `report`, `all_submissions` e `auto_evaluate` com zero erros de console, página ou rede.
  - Carregamento standalone dos 4 iLMs HTML5 (`iQuestion`, `iVProg`, `iHanoi` e `iFractions`) sem erros.
- **Moodle 5.2 (`v5.2.6`, PHP 8.3.37, `/public`):** instalação limpa em 0,19 s, restauração do curso 503, `backup.php`, `cron.php` e 16/16 rotas HTTP autenticadas limpas (confirmando também a presença do `bs4-compat` no tema Boost do 5.2).

## 5. Rastreamento no GitHub (Milestone `Release 3.1`)

Todo o trabalho concluído e os itens pendentes para a publicação no Moodle Marketplace (deixando avisos e depreciações para etapa posterior) foram registrados no repositório:

- **Milestone:** [Release 3.1](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/milestone/1)
- **Pull Request aberta:** [#10](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/pull/10) (`eduardo-testes-moodle-legado` → `main`, fechando `#2` e `#3`)
- **Issues já resolvidas nesta branch:**
  - [#2](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/2) Configurar ambiente containerizado de testes para Moodle 4.4.3, 4.5 LTS e 5.2
  - [#3](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/3) Corrigir incompatibilidades críticas de API para Moodle 4.3, 4.4, 4.5 LTS e 5.2
- **Issues pendentes:**
  - [#4](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/4) Testar funcionamento do iAssign no Moodle 5.2 e no Moodle 5.3 LTS (`@FelipeRochaBR`)
  - [#5](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/5) Marketplace: implementar Privacy API (GDPR)
  - [#6](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/6) Marketplace: corrigir vulnerabilidades de segurança pendentes
  - [#7](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/7) Marketplace: remover arquivos residuais e de debug do repositório
  - [#8](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/8) Marketplace: atualizar metadados de versão em `version.php`
  - [#9](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/9) Marketplace: adequar plugin aos padrões de conformidade do Moodle

## 6. Revisão e Verificação Final

Antes de encerrar esta etapa, todo o conjunto de entregas foi revisado de forma autônoma:

- **Sintaxe e scripts:** todos os 62 arquivos PHP ativos do plugin passaram em `php -l` dentro do container sem erros, e os scripts `docker/entrypoint.sh` e `docker/moodle-env.sh` passaram em `bash -n`.
- **Segurança e saúde do container:** o ambiente ativo (`iassign-moodle` com Moodle 4.5.17 LTS e MariaDB 11.4) responde com HTTP 200 em `http://localhost:8080`, rodando PHP `8.3.37` (corrigido contra PHP2Shell) com `session.upload_progress.enabled` desativado e código sincronizado com a branch.
- **Integridade do repositório:** histórico organizado em commits atômicos seguindo *Conventional Commits*, árvore de trabalho limpa e zero arquivos rastreados dentro de `curso-exportado/`.
- **Alinhamento no GitHub:** a PR [#10](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/pull/10) está aberta, sem conflitos com `main` (`MERGEABLE` / `CLEAN`), vinculada ao milestone `Release 3.1` e fechando `#2` e `#3`, enquanto todas as pendências restantes estão registradas nas issues `#4` a `#9` e refletidas em [moodle_api_audit.md](moodle_api_audit.md).

## 7. Próximos Passos

Em ordem de prioridade para avançar até a publicação da **Release 3.1** no Moodle Marketplace:

1. **Testes manuais no Moodle 4.5 LTS e merge da PR `#10`:** validar os fluxos manuais desejados no ambiente já em execução (`http://localhost:8080`), revisar a PR [#10](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/pull/10) e realizar o merge na `main` (fechando `#2` e `#3`).
2. **Reexportação dos cursos de MAC110 na origem:** no servidor Moodle de origem, atualizar o Moodle 4.4.3 para uma versão com a correção do **MDL-84907** (ou corrigir pontualmente a regex `\x-` em `backup/util/xml/xml_writer.class.php` no core do Moodle e limpar os caches) e gerar novos arquivos `.mbz` com os XMLs íntegros e os binários `.ivph` incluídos para testar a restauração completa das atividades com seus arquivos originais de exercício.
3. **Validação e ajustes no Moodle 5.2 e Moodle 5.3 LTS (issue [#4](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/4), `@FelipeRochaBR`):** testar o plugin no Moodle 5.2 e no Moodle 5.3 LTS com PHP 8.3 e 8.4, cobrindo a migração nativa para Bootstrap 5.3 (atributos `data-*`, modais e tooltips), compatibilidade com `/public` somente leitura, referências antigas de `editor_atto`/`editor_tinymce` e eventuais avisos do PHP 8.4.
4. **Bloqueadores obrigatórios do Moodle Marketplace (`Release 3.1`):**
   - **Segurança ([#6](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/6)):** exigir autenticação e autorização em `ilm_security.php`, adicionar `require_sesskey()` nos scripts administrativos, remover `eval()`, parametrizar consultas SQL concatenadas, trocar superglobais diretas pelas APIs de parâmetro do Moodle e validar o carregamento de XML remoto.
   - **Privacidade ([#5](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/5)):** implementar `classes/privacy/provider.php` (Privacy API / GDPR) cobrindo tabelas, preferências e arquivos de usuários.
   - **Limpeza do pacote ([#7](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/7)):** remover arquivos residuais e de debug (`ilm_debug/`, `view.html`, arquivos antigos `db/upgrade_202*.php` e cópias experimentais).
   - **Conformidade Moodle ([#9](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/9)):** adicionar `MOODLE_INTERNAL` nos arquivos de biblioteca faltantes, remover gravações diretas em `{files}`, revisar portabilidade de `db/upgrade.php`, fornecer `pix/monologo.svg` vetorial puro, implementar `iassign_reset_userdata()` e incluir o arquivo `LICENSE` (GPL v3).
   - **Metadados finais ([#8](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/8)):** atualizar `$plugin->version`, `$plugin->release`, `$plugin->requires` e `$plugin->supported` em `version.php` antes de gerar o pacote final da `Release 3.1`.
5. **Melhorias pós-Release 3.1 (baixa prioridade):** endereçar os avisos e depreciações adiados na seção 3 de [moodle_api_audit.md](moodle_api_audit.md) (como `db/log.php`, `XMLDB_UNSIGNED`, ajustes em `db/install.xml` e ícones Font Awesome 4) e planejar refatorações estruturais maiores com base nos testes já estabilizados.
