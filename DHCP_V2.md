# Piloto de DHCPv4 no pfSense com Zabbix 6.0

O template [pfSense DHCP v2](zabbix/template_pfsense_dhcp_v2_zabbix60.yaml) coleta um JSON a cada minuto. Uma leitura nativa alimenta o estado, as duas regras de descoberta e as quatro métricas de cada entidade. Interfaces com uma única faixa aparecem apenas na descoberta de interfaces. Nas demais, há um resumo e uma linha para cada faixa, incluindo a principal. Os alertas de ocupação da V2 se aplicam às faixas individuais ou à interface de faixa única.

## Antes da troca

Em um único host, confira a versão, a tela **Status → DHCP Leases → Lease Utilization** e o funcionamento do agente. Faça o piloto com ISC DHCP. A seleção de Kea depende da função nativa e do socket do pfSense. A resposta vazia do serviço pode ser ambígua e o piloto com Kea requer validação separada.

O roteiro pressupõe o agente clássico do pacote zabbix6, configuração em `/usr/local/etc/zabbix6/zabbix_agentd.conf`, PHP em `/usr/local/bin/php` e um script existente em `/usr/local/bin/dhcp_leases.php`. Confira se as linhas atuais têm este formato. Não duplique os parâmetros.

```ini
UserParameter=pfsense.dhcp.discovery,php /usr/local/bin/dhcp_leases.php discovery
UserParameter=pfsense.dhcp.stats[*],php /usr/local/bin/dhcp_leases.php pool_stats "$1" "$2"
```

A chave mestre `pfsense.dhcp.stats[v2,json]` executa `pool_stats v2 json`, equivalente ao comando `snapshot`. O nome v2 fica reservado para essa consulta. O agente deve conseguir ler a configuração e consultar o DHCP. O piloto não muda permissões do agente, regras de acesso, cron ou serviços. Procure antes por tarefas locais que possam reinstalar outra cópia do PHP.

## Testar sem substituir o script

No Shell do pfSense, como root, execute uma linha por vez. O roteiro usa /bin/sh e o endereço de um commit fixo. O próprio roteiro confere o SHA256 do PHP antes de executá-lo.

```sh
curl -fsSL https://raw.githubusercontent.com/GBalde409/pfsense_zabbix_scripts/f6682d8708daac58775a03ffbba024ce6c41aef8/piloto_dhcp_v2.sh -o /root/piloto_dhcp_v2.sh
sha256 -q /root/piloto_dhcp_v2.sh
```

Continue somente com SHA256 `75f4b5a0f94dfe6bb40b5148a21f4ccbb0c124c8dec98dce28eb63b56b487d2d`.

```sh
/bin/sh /root/piloto_dhcp_v2.sh verificar
```

Confira a mensagem de pré-teste e a tabela. A linha da interface soma suas faixas. Evite somar o resumo com as linhas individuais. Cada capacidade deve coincidir com fim menos início mais um. Compare IPs ocupados e livres com uma captura feita no mesmo instante e confira as interfaces sem atividade. Porcentagens têm até seis casas decimais no JSON. A tela pode exibir somente inteiros. A fonte do piloto é o estado ativo da concessão, independentemente da presença na tabela ARP.

Se houver erro, preserve a produção. A ausência do arquivo ISC, um intervalo inválido ou a sobreposição de faixas interrompem a amostra. A V2 evita publicar ocupação zero ou uma lista vazia de descoberta quando detecta essas falhas. O estado informa a causa. Valores antigos podem continuar visíveis, portanto confira o horário da coleta.

## Instalar apenas no piloto

```sh
/bin/sh /root/piloto_dhcp_v2.sh instalar
```

A instalação repete a comparação da descoberta, valida o hash, salva o original com permissões em `/root/piloto-dhcp-v2/original.php` e faz a troca no mesmo diretório. Testa a chave mestre, a descoberta antiga e as métricas antigas da LAN com o agente local. Se um desses testes falhar, tenta restaurar o backup e termina com erro. Confira a mensagem final. O roteiro não sobrescreve um backup existente. Após uma reversão preserve o diretório antes de iniciar outro piloto. A troca do PHP também corrige a contagem das chaves antigas imediatamente.

## Importar e vincular

1. Baixe o YAML pelo botão **Raw** do GitHub. No Zabbix 6.0 abra **Configuração → Templates → Importar**. Permita criar o grupo e o template novos. Deixe a exclusão de ausentes desmarcada. Confira a prévia antes de importar.
2. Em **Configuração → Hosts**, vincule **pfSense DHCP v2** apenas ao piloto. Mantenha o template anterior vinculado. As métricas novas usam outras chaves e começam um histórico próprio. O histórico anterior permanece nos itens antigos.
3. Mantenha `{$DHCP.V2.ALERTAS}` em `0` durante a comparação. Os alertas antigos continuam independentes. Uma coleta por minuto vale para a V2 isolada. Enquanto o template anterior estiver ativo, suas consultas continuam.
4. Em **Monitoramento → Dados recentes**, filtre por **DHCP V2**. Em dois a cinco ciclos, confira a coleta JSON, o estado `OK`, as interfaces e as faixas. Confirme também que as duas regras foram processadas. O JSON bruto tem retenção de uma hora. Estado e métricas têm, respectivamente, 7 e 90 dias de histórico configurado, sujeitos às políticas globais. A descoberta descarta dados de topologia idênticos por até uma hora. Recursos perdidos permanecem por sete dias.
5. Teste novamente com o comando abaixo. O teste local não substitui a confirmação no servidor ou proxy. Confira os horários dos itens, o hash após as rotinas automáticas, ausência de erros de coleta e a equivalência entre soma das faixas e resumo.

```sh
/bin/sh /root/piloto_dhcp_v2.sh validar
```

## Alertas e migração

Para ativar a V2, defina `{$DHCP.V2.ALERTAS}` como `1` **no host** após revisar as ações do NOC e a duplicidade com as triggers antigas. O template não desliga outras regras. Todos os gatilhos V2 têm a tag `component=dhcp-v2`.

| Condição | Severidade |
|---|---|
| Utilização mínima de 85% em 15 minutos com pelo menos 15 valores e último valor abaixo de 95% | Warning |
| Utilização mínima de 95% em 5 minutos com pelo menos 5 valores e último valor abaixo de 100% | High |
| Nenhum IP livre em uma amostra válida | Disaster |
| Erro de coleta informado no estado ou inconsistência detectada pelo pré-processamento | High |
| Sem amostra mestre por 10 minutos | Warning |

Os limites são `{$DHCP.V2.AVISO}` e `{$DHCP.V2.ALTA}`. Uma faixa cheia pode afetar apenas clientes elegíveis para aquela faixa. Confirme impacto no log do DHCP. Não esgote uma rede de produção para testar. Para obter o ganho de uma única consulta por minuto, planeje a desativação separada das coletas antigas de DHCP sem remover todo o template compartilhado.

## Reverter

Se o teste falhar após o vínculo, desative os alertas V2 e remova o vínculo da V2 no piloto. A opção de limpar também remove os itens e o histórico da V2. Preserve o template original. Se preferir manter os itens V2, desative a coleta mestre e as triggers V2 no host antes de restaurar o PHP.

```sh
/bin/sh /root/piloto_dhcp_v2.sh restaurar
/usr/local/sbin/zabbix_agentd -c /usr/local/etc/zabbix6/zabbix_agentd.conf -t 'pfsense.dhcp.discovery'
```

O roteiro recusa restauração automática se a produção tiver sido alterada por terceiros ou se o backup divergir do hash salvo. Em caso de interrupção confira os arquivos e o processo antes de tratar um diretório de trava abandonado.

## Testes fora do firewall

Em uma estação com Python 3, PyYAML e PHP CLI, execute `python3 tests/test_dhcp_v2.py`. O teste usa faixas sintéticas, simula as funções do firewall e valida o mapeamento dos itens no YAML, inclusive quando só uma faixa está cheia. Um servidor Zabbix real ainda é necessário para validar a importação e o fluxo completo.
