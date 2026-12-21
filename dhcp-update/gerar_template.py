"""Regenera o YAML para uma versão aprovada do coletor. Python 3 + PyYAML."""
from pathlib import Path
import datetime, hashlib, json, re, sys, uuid, yaml

root = Path(__file__).resolve().parents[1]
helper = root/'dhcp-update/atualizar.php'
helper_commit = 'c303ce566527dafe8009c73dfaf1aca096f528b0'
helper_sha = '61c0a884ce138c1c494bcabaca6d842a88886ae43ad76d78d3d1563bfad2d7eb'
assert hashlib.sha256(helper.read_bytes()).hexdigest() == helper_sha
if len(sys.argv)!=2 or not re.fullmatch('[a-f0-9]{64}',sys.argv[1]):
    raise SystemExit('Uso: python3 dhcp-update/gerar_template.py SHA256_APROVADO')
approved=sys.argv[1]
url='https://raw.githubusercontent.com/GBalde409/pfsense_zabbix_scripts/'+helper_commit+'/dhcp-update/atualizar.php'
name='pfSense DHCP Update'
group='Templates/pfSense DHCP Update'
def uid(key):
    return uuid.UUID(bytes=hashlib.sha256(('dhcp-upd-v1/'+key).encode()).digest()[:16], version=4).hex
def itemkey(cmd,async_=False):
    key='system.run["'+cmd.replace('"','\\"')+'"'+(',nowait' if async_ else '')+']'
    assert len(key.encode())<=2048
    return key
folder='/var/db/zbx-dhcp-update'
def bootstrap(mode):
    command = (
        'PATH=/sbin:/bin:/usr/sbin:/usr/bin:/usr/local/sbin:/usr/local/bin; export PATH; umask 077; '
        'test "$(/usr/bin/id -u)" = 0 || exit 1; '
        f'd={folder}; test ! -L "$d" && mkdir -p "$d" && chmod 700 "$d" && cd "$d" || exit 1; '
        'touch starting || exit 1; p=atualizar.php; '
        f'h={helper_sha}; '
        'if test ! -f "$p" || test -L "$p" || test "$(sha256 -q "$p")" != "$h"; then '
        't=$(mktemp ./bootstrap.XXXXXX) || exit 1; '
        '/usr/local/bin/curl -q -fsS --proto =https --connect-timeout 10 --max-time 45 --max-filesize 131072 '
        f'-o "$t" {url} && '
        'test "$(sha256 -q "$t")" = "$h" && /usr/local/bin/php -l "$t" >/dev/null && '
        'mv -f "$t" "$p" || { rm -f "$t"; echo BOOT_ERROR > starting; exit 1; }; fi; '
        f'/usr/local/bin/php "$p" {mode} {approved} >/dev/null; rc=$?; '
        'if test "$rc" = 0 || test "$rc" = 1 || test "$rc" = 3; then rm -f starting; else echo BOOT_ERROR > starting; fi'
    )
    return itemkey(command,True)
poll = itemkey(
    'if test "$(/usr/bin/id -u)" != 0; then echo SEM_ROOT; '
    f'elif cd {folder} 2>/dev/null; then '
    'if test -s starting; then echo BOOT_ERROR; elif test -e starting; then echo EXECUTANDO; '
    'elif test -s status.json; then cat status.json; else echo AGUARDANDO; fi; else echo AGUARDANDO; fi')
tag=[dict(tag='component',value='dhcp-update')]
items=[]
for mode,label in [('check','Verificar versão e compatibilidade'),('apply','Aplicar versão aprovada')]:
    x=dict(uuid=uid(mode),name='DHCP Update · '+label,key=bootstrap(mode),delay='{$DHCP.UPD.INTERVAL}',history='0',trends='0',
           description='O valor 1 apenas confirma o disparo assíncrono. Consulte Estado e Mensagem. SHA256 autorizado: '+approved,tags=tag)
    if mode=='apply': x['status']='DISABLED'
    items.append(x)
js="""var msg = {
    SEM_ROOT: 'Agente sem privilégios para este atualizador.',
    AGUARDANDO: 'Execute o item Verificar no host.',
    BOOT_ERROR: 'Falha ao obter, validar ou iniciar o atualizador. Confira curl, rede, TLS, PHP e permissões.',
    EXECUTANDO: 'Processamento em andamento.'
};
var s = value.trim();
if (s === 'EXECUTANDO') return null;
var d;
try { d = JSON.parse(s); } catch(e) { d = null; }
if (d && d.state && d.at && d.message) return s;
return JSON.stringify({state:msg[s]?s:'ERRO',mode:'-',message:msg[s]||'Resposta inesperada do agente',at:0,installed:'-',previous:'-',approved:'-',changed_at:0});"""
items.append(dict(uuid=uid('status'),name='DHCP Update · Resultado JSON',key=poll,delay='1m',history='1d',trends='0',value_type='TEXT',
                  preprocessing=[dict(type='JAVASCRIPT',parameters=[js])],tags=tag))
# A API 6.0 exige o tratamento padrão no JavaScript, mesmo com YAML estruturalmente válido.
assert all('error_handler' not in step for item in items for step in item.get('preprocessing', [])
           if step['type'] == 'JAVASCRIPT')
for field,title in [('state','Estado'),('message','Mensagem'),('mode','Última operação'),('at','Última verificação'),('installed','SHA256 instalado'),('approved','SHA256 aprovado'),('previous','SHA256 do backup'),('changed_at','Data da última instalação')]:
    key='pfsense.dhcp.update.'+field
    d=dict(uuid=uid(field),name='DHCP Update · '+title,type='DEPENDENT',key=key,master_item=dict(key=poll),delay='0',history='7d',trends='0',
           preprocessing=[dict(type='JSONPATH',parameters=['$.'+field])],tags=tag)
    if field in ('at','changed_at'):d['units']='unixtime'
    else:d['value_type']='CHAR'
    ref='/'+name+'/'+key
    gate='{$DHCP.UPD.ALERTS}=1 and '
    if field=='state':
        d['triggers']=[dict(uuid=uid('error'),expression=gate+'find('+ref+',,"regexp","^(DIVERGENTE|REVERTIDO|ERRO|NAO_APROVADO|SEM_ROOT|BOOT_ERROR|BLOQUEADO)$")=1',
             name='DHCP Update · Atualização requer atenção',opdata='{ITEM.LASTVALUE1}',priority='WARNING',tags=tag)]
    if field=='at':
        d['triggers']=[dict(uuid=uid('stale'),expression=gate+'(nodata('+ref+',10m)=1 or last('+ref+')<now()-{$DHCP.UPD.STALE})',
             name='DHCP Update · Sem verificação recente',priority='WARNING',tags=tag)]
    items.append(d)
macros=[dict(macro='{$DHCP.UPD.'+k+'}',value=v,description=desc) for k,v,desc in [
    ('INTERVAL','6h','Intervalo da consulta ou da instalação automática.'),
    ('STALE','28800','Idade máxima em segundos. Manter maior que o intervalo de atualização.'),
    ('ALERTS','0','Piloto sem alertas. Use 1 para habilitar avisos após validar o estado.')]]
template=dict(uuid=uid('template'),template=name,name=name,groups=[dict(name=group)],
    description='Atualização controlada e exclusiva de dhcp_leases.php, independente do template de métricas. Comece com Verificar. Para automatizar, alterne de Verificar para Aplicar somente no host aprovado. Não habilite os dois ao mesmo tempo.',items=items,tags=tag,macros=macros)
data=dict(zabbix_export=dict(version='6.0',date=datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
            groups=[dict(uuid=uid('group'),name=group)],templates=[template]))
class Writer(yaml.SafeDumper):
    def ignore_aliases(self, data):return True
    def increase_indent(self,flow=False,indentless=False):return super().increase_indent(flow,False)
def fmt(d,s):return d.represent_scalar('tag:yaml.org,2002:str',s,style='|' if '\n' in s else None)
Writer.add_representer(str,fmt)
output=root/'zabbix/template_dhcp_update_zabbix60.yaml'
output.write_text(yaml.dump(data,Dumper=Writer,allow_unicode=True,width=4096,sort_keys=False))
assert yaml.safe_load(output.read_text())==data
print(output,'SHA256',hashlib.sha256(output.read_bytes()).hexdigest())
