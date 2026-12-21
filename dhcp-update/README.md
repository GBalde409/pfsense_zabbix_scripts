# Atualização de dhcp_leases.php pelo Zabbix 6.0

[Baixar o YAML do piloto](https://raw.githubusercontent.com/GBalde409/pfsense_zabbix_scripts/adcf4090e008b1a4284dadad1287d3735a1b0fbd/zabbix/template_dhcp_update_zabbix60.yaml) · [Código do atualizador](atualizar.php) · [PHP promovido](https://github.com/GBalde409/pfsense_zabbix_scripts/blob/4deaf7dc4fd2c51bca3faa18c5f54e7e23cdc705/dhcp_leases.php)

Este template de manutenção só gerencia o arquivo existente `/usr/local/bin/dhcp_leases.php`. Ele preserva a descoberta original e as chaves de capacidade e uso por interface. É independente do template de métricas por faixa. Não altera outros coletores, cron, permissões do agente, configuração de DHCP, serviços ou UserParameters.

## Como o piloto funciona

- **Verificar versão e compatibilidade** vem habilitado e **Aplicar versão aprovada** vem desabilitado. Cada um executa uma chave fixa de agente passivo via `system.run[...,nowait]`. Mantenha apenas um deles habilitado em cada host. O retorno 1 indica apenas o disparo. O item Resultado JSON lê o estado a cada minuto.
- O primeiro disparo cria `/var/db/zbx-dhcp-update` com acesso restrito, baixa o atualizador por commit, verifica seu SHA256 e sua sintaxe antes de utilizá-lo. A auditoria grava os arquivos do atualizador e do estado local. Não substitui o PHP de produção.
- O atualizador lê a main por HTTPS e só executa o PHP baixado quando o SHA256 corresponde ao aprovado no template. Versões locais desconhecidas são preservadas. Um host já atualizado não é reinstalado. O estado ATUAL confirma igualdade dos arquivos e não substitui a conferência funcional dos itens.
- Antes de uma troca, compara a LLD antiga e a nova, exige pelo menos uma interface, confere capacidades e a coerência do JSON. Salva um backup por hash, preserva proprietário, grupo e modo e usa troca atômica no diretório de destino. Testa a LLD, o JSON V2 e as duas chaves legadas da primeira interface pelo agente local. Em caso de falha tenta restaurar o backup, suspende reaplicações e exige revisão. Uma troca interrompida com registro pendente é verificada na execução seguinte.
- Há bloqueio local para impedir duas execuções simultâneas. Os alertas do atualizador começam desligados. As triggers dos templates de monitoramento continuam independentes.

## Requisitos para um host

Use um pfSense já monitorado com ISC DHCP, Zabbix Agent clássico, PHP, curl e sha256. O agente do piloto precisa ler o DHCP e ter acesso administrativo para substituir o arquivo. Não habilite comandos arbitrários, não amplie privilégios e não altere o agente por causa deste teste. Se as regras existentes bloquearem as chaves, revise com o responsável as três chaves exatas exportadas no YAML. Proteja o acesso ao agente, ao frontend e à edição de templates. O UTM precisa alcançar raw.githubusercontent.com via HTTPS. Confira se não há outra tarefa que sobrescreva o mesmo PHP.

Caminhos esperados no piloto

- `/usr/local/sbin/zabbix_agentd` com `/usr/local/etc/zabbix6/zabbix_agentd.conf`
- `/usr/local/bin/php` e `/usr/local/bin/curl`
- Script instalado em `/usr/local/bin/dhcp_leases.php` e chaves `pfsense.dhcp.discovery` e `pfsense.dhcp.stats[*]` já operantes.

| Referência | SHA256 |
|---|---|
| [Faixa principal, 6deb319f](https://github.com/GBalde409/pfsense_zabbix_scripts/blob/6deb319f8219a01336b81abb67e507816fb625a0/dhcp_leases.php) | `959bbf2cb92661c9522e70d7a3c63e160d00297420c1c9e31f47d113ea47d829` |
| Original | `579bd5afeb5808c0c2ec51367166c5a03a1acab1d7a8cb937a089090a27b3011` |
| Correção V1 | `1abd129275da8b1c6f7fcf91ec0b5a6349e10c2b7d1589600054e71b24db3e12` |
| V2 aprovada | `890a9c5ec0288164d4568896be9e43c0e0c2cdb15c81b917f2f3a1fc370ed0d3` |
| Atualizador do piloto | `61c0a884ce138c1c494bcabaca6d842a88886ae43ad76d78d3d1563bfad2d7eb` |

## Atualização do piloto existente

1. Confira os hosts que herdam **pfSense DHCP Update** e deixe **Aplicar versão aprovada** desabilitado. Exporte o template atual como cópia de segurança.
2. Reimporte o YAML com **Atualizar existentes** para templates e itens. Desmarque **Excluir ausentes**. Os UUIDs permanecem iguais. As únicas chaves modificadas são as de Verificar e Aplicar. Se a prévia indicar duplicação ou remoção, cancele e confira os UUIDs.
3. Mantenha o vínculo do piloto e siga a partir do passo 4 abaixo. A linha de Verificar fica sem histórico por projeto. O horário de coleta de Resultado JSON pode mudar a cada minuto sem uma nova verificação. Confira o valor de Última verificação.
4. Para a versão 6deb319f, o atualizador confere a capacidade antiga contra a faixa principal e a V2 contra todas as faixas configuradas. Quando há aumento validado, a mensagem de PRONTO mostra até três interfaces com os totais anterior e novo. Confira a soma na GUI antes de habilitar a aplicação. Os demais hashes conhecidos continuam exigindo igualdade dos totais. Uma mudança de capacidade entre a validação e a leitura do agente após a troca aciona a reversão.

## Validação no Zabbix

1. Registre a capacidade e o uso atuais do DHCP e o horário de coleta. Escolha um host com a correção V1 para observar a troca real.
2. Em **Configuração → Templates → Importar**, escolha o YAML. Na primeira importação, permita criar novos elementos e mantenha desmarcadas as opções de atualizar existentes e de excluir ausentes. Confira a prévia do template **pfSense DHCP Update**.
3. Vincule exclusivamente ao host piloto em **Configuração → Hosts**. Preserve o monitoramento original. Não vincule ao template compartilhado da frota.
4. Em **Itens** do host, filtre por **DHCP Update**. Confira que **Aplicar versão aprovada** está desabilitado. Selecione **Verificar versão e compatibilidade** e use **Executar agora**. Aguarde a atualização do cache de configuração do servidor/proxy se necessário.
5. Em **Monitoramento → Dados recentes**, filtre pelo mesmo nome. Confira Estado, Mensagem, Última operação, Última verificação e SHA256 instalado/aprovado. Se necessário, execute **Resultado JSON** após o processo terminar. Confira se o horário é posterior ao comando e o modo é check. Espere PRONTO para instalar ou ATUAL caso a V2 já esteja presente.
6. Somente em PRONTO, nos **Itens do host**, desabilite Verificar e habilite Aplicar. Habilitar o item já autoriza execução periódica. Selecione **Executar agora** em Aplicar. Não use Testar ou Obter valor nesse item como simulação, pois isso também pode disparar a instalação.
7. Confira o modo apply e o estado INSTALADO após um ou dois ciclos do Resultado JSON. Confira o backup e o SHA256 instalado. Nos dados recentes do monitoramento original compare total e usados com o pfSense. O item percentual calculado continua com seu próprio intervalo de atualização.
8. Execute Aplicar novamente. Espere ATUAL, com o mesmo backup e a mesma data de instalação. O item Aplicar pode permanecer habilitado para conferir a versão a cada 6 horas. Para voltar à auditoria, desabilite Aplicar e reabilite Verificar. Trocar apenas a macro de alertas não suspende a instalação.

## Leitura do estado

| Estado | Ação |
|---|---|
| AGUARDANDO | Dispare Verificar e confira a hora. Durante o processamento o último valor pode permanecer visível. |
| PRONTO | Versão aprovada e verificações concluídas, sem substituição. |
| INSTALADO | PHP atualizado e chaves locais validadas. Confira o servidor e o backup. |
| ATUAL | Arquivo local e remoto iguais ao autorizado. Sem nova instalação. |
| DIVERGENTE | Revise o arquivo personalizado e seu hash antes de qualquer alteração. |
| NAO_APROVADO | A main diverge do SHA autorizado. Revise a versão, inclusive eventual cache do GitHub. |
| SEM_ROOT | Agente sem os privilégios esperados. Não altere permissões automaticamente. |
| BOOT_ERROR | Verifique conectividade, certificado, relógio, espaço disponível, PHP e hash do atualizador. |
| ERRO | Leia Mensagem, confira o PHP instalado e o backup. A rede, a configuração ou a validação podem ter falhado. |
| REVERTIDO ou BLOQUEADO | Verifique o original e o problema apontado antes de liberar novas aplicações. |
| LIBERADO | O bloqueio foi removido. Verifique novamente em modo check. |

Se uma chave estiver não suportada, confira as regras de acesso, o log do agente e a comunicação do servidor ou proxy com o UTM. O aviso sobre EnableRemoteCommands obsoleto é independente da validação da versão.

## Recuperação no Shell do pfSense

Primeiro desative Aplicar no host. Confira o diretório e o estado com comandos individuais.

```sh
ls -lah /var/db/zbx-dhcp-update/
cat /var/db/zbx-dhcp-update/status.json
sha256 -q /usr/local/bin/dhcp_leases.php
sha256 -q /var/db/zbx-dhcp-update/atualizar.php
```

Somente se precisar desfazer uma instalação concluída, confirme o hash do atualizador com a tabela e execute como root. A restauração recusa um backup alterado ou um arquivo de produção diferente do que foi instalado. Não use este comando se a rotina já restaurou o original.

```sh
/usr/local/bin/php /var/db/zbx-dhcp-update/atualizar.php restore
```

Para remover a suspensão após resolver a causa, mantenha Aplicar desabilitado, execute o comando abaixo e volte ao passo 4.

```sh
/usr/local/bin/php /var/db/zbx-dhcp-update/atualizar.php resume
```

## Operação e próximas versões

- `{$DHCP.UPD.INTERVAL}` vale 6h. `{$DHCP.UPD.STALE}` vale 28800 segundos. Ao mudar o intervalo, ajuste a idade limite para um valor maior.
- `{$DHCP.UPD.ALERTS}` vale 0 no piloto. Use 1 após a validação para receber avisos de falha ou atraso. Cada alerta tem a tag component=dhcp-update.
- Os dois comandos estão fixados no YAML, sem URLs livres ou macros de shell. Para uma nova versão, revise o PHP, confirme o SHA256 em uma cópia confiável e valide em ambiente de testes. Em uma estação de administração com Python 3 e PyYAML, gere o YAML a partir desta branch com `python3 dhcp-update/gerar_template.py SHA256_APROVADO`. Teste primeiro em ambiente isolado. O download só será aceito quando a main também tiver o hash novo.
- Antes de atualizar o template compartilhado, mantenha a aplicação desabilitada fora dos hosts aprovados. Na reimportação revise a prévia, atualize os itens existentes por UUID e não exclua ausentes. Confirme os estados dos itens herdados no piloto. Reaproveite o processo em lotes. Nenhuma alteração no UTM é necessária para atualizar a autorização central.
- A origem reconhecida pelo atualizador é a lista de hashes conhecida mais a última versão registrada localmente. Para aceitar uma versão personalizada, revise o código e publique um novo atualizador e respectivo pin. Não remova a proteção de arquivos divergentes.
