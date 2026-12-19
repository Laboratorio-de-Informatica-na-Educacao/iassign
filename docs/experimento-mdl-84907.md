# Reprodução do MDL-84907 nos backups do Moodle

Ao testar a importação dos backups de MAC110 no ambiente de desenvolvimento do iTarefa, nos deparamos com um comportamento curioso no arquivo exportado em dezembro de 2026. Embora os arquivos binários do curso estivessem lá dentro (incluindo vários exercícios `.ivph` do iVProg), todos os XMLs do pacote vieram com as tags e os atributos completamente vazios, fazendo a restauração abortar com `error/restore_unknown_restore_type`.

Este documento registra a investigação cronológica desse problema e o experimento controlado que fizemos nesta branch para confirmar se a causa raiz era mesmo o bug [MDL-84907](https://tracker.moodle.org/browse/MDL-84907) do próprio Moodle, e não uma falha na exportação do iTarefa.

## Por que funcionava em 2024 e quebrou em 2026

A origem do erro é surpreendentemente antiga. Em 21 de abril de 2010 (`MDL-21432`, commit `69dd0c8cbf`), o primeiro commit do sistema de backup 2.0 do Moodle introduziu na linha 263 de `backup/util/xml/xml_writer.class.php` a seguinte expressão regular para limpar caracteres de controle antes de gravar qualquer texto ou atributo XML:

```php
$content = preg_replace('/[\x-\x8\xb-\xc\xe-\x1f\x7f]/is', '', $content ?? '');
```

Faltou o dígito zero em `\x0`. Durante quase quinze anos isso não causou problemas porque tanto o PCRE quanto o PCRE2 (até a versão `10.44`) interpretavam `\x` sem dígito de forma permissiva, tratando o escape como `\x00`. Quando o backup de 2024 foi gerado em setembro daquele ano no Moodle `4.4.3+`, os sistemas operacionais ainda usavam versões antigas do PCRE2, então os XMLs saíram perfeitos.

Isso mudou em 5 de fevereiro de 2025, com o lançamento do **PCRE2 10.45**, que passou a rejeitar `\x` sem dígitos hexadecimais com erro de compilação (`digits missing after \x`). No PHP, quando `preg_replace()` falha ao compilar a expressão, a função retorna `null` em vez de manter a string original. Na linha seguinte do `xml_writer.class.php`, esse `null` vira uma string vazia (`""`). Como o Moodle passa absolutamente todos os valores de tags e atributos pela função `xml_safe_utf8()`, o backup termina normalmente, com código de saída `0`, mas grava todos os arquivos XML em branco.

O Moodle corrigiu o problema entre março e abril de 2025 (`MDL-84907`), trocando a expressão regular por `core_text::trim_ctrl_chars()`, mudança entregue no **Moodle 4.4.8** e no **Moodle 4.5.4** em 14 de abril de 2025. Bastou manter um Moodle `4.4.3` de 2024 em um servidor Linux cujo sistema operacional foi atualizado entre 2025 e 2026 (levando o pacote `pcre2` para `10.45` ou superior) para o backup que antes funcionava passar a sair corrompido.

## Como montamos o experimento

A imagem oficial `moodlehq/moodle-php-apache:8.3` compila o PHP com sua própria cópia embutida do PCRE2 (`10.42`), o que esconde o bug. Para reproduzir o ambiente de um servidor Linux atualizado, adicionamos `docker/Dockerfile.mdl84907` baseado em Alpine 3.22, trazendo **PHP 8.3.36** linkado dinamicamente à **PCRE2 10.46** do sistema, e configuramos dois alvos consecutivos em `docker/moodle-env.sh`: o Moodle **`v4.4.7`** (última versão da série 4.4 antes do patch) e o Moodle **`v4.4.8`** (primeira versão já corrigida).

Para garantir uma comparação justa, escrevemos o script `docker/create-mock-course.php`, que cria a mesma disciplina fictícia nas duas instâncias: **Introdução à Programação Quântica** (`MAC0499_PQ`), ministrada pelo professor Big Brother para três alunos (Winston Smith, Julia Dixon e Tom Parsons). O curso segue uma estrutura semelhante à de MAC110, combinando fórum, páginas, arquivos (`resource`), pasta com scripts Python (`folder`), tarefa (`assign`) e três blocos do iTarefa com cinco enunciados vinculados a arquivos reais (quatro `.ivph` e um `.iq`) e submissões de exemplo.

## O que aconteceu na prática

Rodamos `admin/cli/backup.php --courseid=2` nas duas instâncias e depois tentamos restaurar ambos os pacotes `.mbz` no Moodle `4.4.8` via `admin/cli/restore_backup.php`.

No **Moodle 4.4.7**, o backup concluiu sem interromper a execução (`exit=0`, exibindo `Backup completed.`), mas despejou **3.872 avisos** de `preg_replace(): Compilation failed: digits missing after \x` na linha 263 de `xml_writer.class.php`, seguidos de avisos de `null` na linha 264. Ao abrir o arquivo `.mbz` gerado (`12,5 KB`), encontramos o mesmo padrão do backup de 2026: os 178 arquivos XML internos não tinham nenhum valor ou atributo preenchido, enquanto os 9 arquivos binários do curso (incluindo os 4 `.ivph` e o `.iq`) continuavam intactos em `files/`. Ao tentar restaurar esse pacote, o Moodle falhou exatamente com `Exception - error/restore_unknown_restore_type`.

No **Moodle 4.4.8**, rodando exatamente o mesmo PHP `8.3.36` e a mesma PCRE2 `10.46`, o backup terminou com zero avisos. O pacote gerado (`17,5 KB`) trouxe 1.816 valores e atributos preenchidos nos 178 XMLs e todos os 9 binários corretamente associados em `files.xml`. A restauração criou o curso cópia sem erros, recuperando os 3 blocos do iTarefa, os 5 enunciados e os 5 arquivos `.ivph` e `.iq` íntegros no `moodledata`.

| Medição | Moodle `4.4.7` (antes) | Moodle `4.4.8` (depois) |
| --- | --- | --- |
| Avisos de `preg_replace` no backup | 3.872 | 0 |
| Valores e atributos preenchidos nos 178 XMLs | 0 | 1.816 |
| Arquivos binários reais em `files/` | 9 (sem metadados no `files.xml`) | 9 (5/5 exercícios + 4/4 materiais) |
| Resultado de `restore_backup.php` | `error/restore_unknown_restore_type` | Sucesso (`5/5` arquivos do iTarefa íntegros) |

## Conclusão

O experimento confirma que o **MDL-84907** explica completamente os XMLs vazios e o erro de restauração vistos no backup de 2026, bem como o motivo de o problema não existir em 2024. Também confirma que o código de exportação do iTarefa empacota e restaura os arquivos `.ivph` normalmente assim que o Moodle conta com o patch (ou roda sobre uma versão anterior do PCRE2).

## Como reproduzir localmente

```bash
# Subir Moodle 4.4.7 (antes) e 4.4.8 (depois) em portas separadas
POD_NAME=iassign-mdl84907-before PORT=8081 ./docker/moodle-env.sh up 4.4.7
POD_NAME=iassign-mdl84907-after  PORT=8082 ./docker/moodle-env.sh up 4.4.8

# Criar o curso mock e exportar o backup nas duas instâncias
for c in iassign-mdl84907-before-app iassign-mdl84907-after-app; do
    podman cp docker/create-mock-course.php "${c}:/tmp/create-mock-course.php"
    podman exec -u www-data "${c}" php /tmp/create-mock-course.php
    podman exec -u www-data "${c}" php /var/www/html/admin/cli/backup.php --courseid=2 --destination=/tmp
done
```
