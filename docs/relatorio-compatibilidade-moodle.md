# Relatório de Compatibilidade do iAssign no Moodle

Este relatório reúne o trabalho feito para validar o `mod_iassign` (`v3.0.17`) no Moodle 4.4.3, no Moodle 4.5.17 LTS e no Moodle 5.2 (`v5.2.6`) com PHP 8.3, testar os cursos exportados de MAC110 e preparar o caminho para a **Release 3.1** no Moodle Marketplace.

## Ambiente de testes

Montamos em `docker/` um ambiente reproduzível com Podman rootless e MariaDB 11.4, sem instalar dependências no sistema hospedeiro. A imagem principal (`docker/Dockerfile`) usa `moodlehq/moodle-php-apache:8.3` com PHP 8.3.37 (já corrigido contra PHP2Shell e com `session.upload_progress.enabled = Off`).

O script `docker/moodle-env.sh` sobe instâncias isoladas para `4.4.3`, `4.5` (padrão) e `5.2`, detectando automaticamente o diretório `/public` do Moodle 5.1+ e mantendo volumes separados por versão. Em partições `ntfs3` com ACLs, onde bind mounts rootless falham, o script sincroniza o plugin para um volume gerenciado pelo Podman. A pasta local `curso-exportado/` foi adicionada ao `.gitignore` para nunca entrar no histórico.

## Testes com os cursos exportados de MAC110

Os dois backups `.mbz` locais foram inspecionados e testados via `admin/cli/restore_backup.php`:

- **Backup de 2024 (`course-503`):** depois de remover os bloqueadores de restore no plugin, o curso restaurou sem erros no Moodle 4.4.3, 4.5.17 LTS e 5.2.6, recuperando os 11 blocos do iAssign e os 45 enunciados ligados ao iVProg. O `files.xml` lista os 124 arquivos `.ivph` com os IDs corretos, mas a pasta `files/` veio vazia para o curso inteiro (sem `.ivph`, PDFs ou imagens), indicando ausência dos arquivos físicos no `filedir` da instância de origem.
- **Backup de 2026 (`course-519`):** falhou com `error/restore_unknown_restore_type` porque todos os XMLs internos vieram com valores e atributos vazios, embora 26 arquivos binários (incluindo 15 `.ivph`) estivessem intactos em `files/`. A investigação e a reprodução controlada em [experimento-mdl-84907.md](experimento-mdl-84907.md) confirmaram que a causa é o bug **MDL-84907** do core do Moodle em servidores com PCRE2 10.45+, e não uma falha do iAssign.

## Correções mínimas aplicadas

Adotamos uma abordagem conservadora: corrigir apenas o que quebra execução, instalação, restore ou segurança imediata, com um commit atômico por mudança e sem refatorações amplas nesta etapa. O mapeamento completo de cada item, com hashes de commit e pendências, está em [moodle_api_audit.md](moodle_api_audit.md).

Na parte de **instalação, configurações e backup/restore**, corrigimos o fallback de `REMOTE_ADDR` e `HTTP_USER_AGENT` em `iassign_log::add_log()` para execuções CLI, removemos o `exit()` em `settings.php` fora do fluxo administrativo, limitamos o timeout do XML remoto de iLMs para 2 segundos e corrigimos o erro de `SimpleXMLElement` e o parâmetro `:parent`. Também removemos o código de debug ativo em `backup/moodle2/` que interrompia o restore e desativamos a checagem de permissão de calendário em `add_calendar()` e `update_calendar()`.

Nas **APIs removidas e erros no PHP 8.3 e Moodle 4.3 a 5.3**, substituímos `print_error()` por `throw new \moodle_exception(...)`, corrigimos `index.php` (removendo o bloqueio de `MOODLE_INTERNAL` antes de `config.php` e trocando `add_to_log()` pela Events API), removemos `get_legacy_logdata()` e ajustamos a checagem de `contextlevel` nos 9 eventos do plugin. Além disso, removemos o cron legado (`MDL-61165`), trocamos `htmleditor` por `editor` em `params_form.php`, corrigimos erros em `lib.php` (`record_exists`, `grademax`/`rawgrademax`, `"iassign_submission "` e `get_filename()`), ajustamos `db/install.php`, `db/access.php`, `settings_ilm.php`, `settings_activities.php`, `iassign_form.php` e a notificação de comentários (`$message->courseid`), declaramos `FEATURE_MOD_PURPOSE` e removemos `FEATURE_GROUPMEMBERSONLY` (que quebra o Moodle 5.3).

Nos testes no navegador também surgiram dois bugs reais que foram corrigidos: um trecho de JavaScript corrompido pelo commit antigo `cff987e` em `action=auto_evaluate` e um erro fatal em `ilm_security.php` quando o arquivo solicitado não existe (agora retorna 404). Em **segurança**, passamos a exigir `moodle/site:config` em `settings_ilm.php` e `settings_params.php` e removemos o script público obsoleto `upgrade_files.php`.

## Validação realizada

Todos os 62 arquivos PHP ativos do plugin passaram no `php -l` sem erros, e os scripts em `docker/` foram validados com `bash -n`.

- **Moodle 4.4.3 e Moodle 5.2 (`v5.2.6` com `/public`):** instalação limpa, restauração do curso 503, `backup.php`, `cron.php` e rotas HTTP autenticadas com debug de desenvolvedor ativo sem erros.
- **Moodle 4.5.17 LTS:** além da bateria acima, rodamos testes E2E no Chromium via Playwright cobrindo o fluxo completo de professor e estudante (criação de atividade com `ilm_manager.php`, autoria de `iQuestion`, carregamento por `ilm_security.php`, salvamento de estado, envio avaliado automaticamente com nota 10 e telas de relatório, submissões e autoavaliação), mais o carregamento dos 4 iLMs HTML5 (`iQuestion`, `iVProg`, `iHanoi` e `iFractions`), sem erros de console ou rede.

## Acompanhamento no GitHub (`Release 3.1`)

As entregas concluídas e as pendências obrigatórias para o Marketplace estão organizadas no milestone [Release 3.1](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/milestone/1). A PR [#10](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/pull/10) (`eduardo-testes-moodle-legado` para `main`) está pronta para merge e fecha as issues [#2](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/2) (ambiente containerizado) e [#3](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/3) (correções críticas de API).

Ficam abertas para as próximas etapas:

- [#4](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/4) Validação e ajustes no Moodle 5.2 e Moodle 5.3 LTS (`@FelipeRochaBR`)
- [#5](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/5) Marketplace: implementar Privacy API (GDPR)
- [#6](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/6) Marketplace: corrigir vulnerabilidades de segurança pendentes
- [#7](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/7) Marketplace: remover arquivos residuais e de debug
- [#8](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/8) Marketplace: atualizar metadados de versão em `version.php`
- [#9](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/9) Marketplace: adequar plugin aos padrões de conformidade do Moodle

## Próximos passos

1. Concluir testes manuais no ambiente ativo do Moodle 4.5.17 LTS (`http://localhost:8080`) e fazer o merge da PR [#10](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/pull/10).
2. Reexportar o curso de MAC110 em um Moodle já corrigido para o MDL-84907 (com o `filedir` completo) para validar a restauração real com os arquivos `.ivph`.
3. Validar e ajustar o plugin no Moodle 5.2 e no Moodle 5.3 LTS com PHP 8.3 e 8.4 na issue [#4](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/4) (Bootstrap 5.3, `/public` somente leitura e referências antigas de editores).
4. Resolver os bloqueadores obrigatórios do Marketplace para fechar a **Release 3.1**: segurança ([#6](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/6)), Privacy API ([#5](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/5)), limpeza de arquivos residuais ([#7](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/7)), conformidade Moodle ([#9](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/9)) e metadados finais em `version.php` ([#8](https://github.com/Laboratorio-de-Informatica-na-Educacao/iassign/issues/8)).
5. Depois da publicação da 3.1, tratar com calma os avisos e depreciações adiados em [moodle_api_audit.md](moodle_api_audit.md) e planejar refatorações maiores.
