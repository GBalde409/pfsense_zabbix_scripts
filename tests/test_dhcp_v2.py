"""Teste offline. Execute com Python 3, PHP CLI e PyYAML em uma estação de testes."""
import ipaddress
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import uuid

import yaml

root = Path(__file__).resolve().parents[1]
export = yaml.safe_load((root / 'zabbix/template_pfsense_dhcp_v2_zabbix60.yaml').read_text())['zabbix_export']
template = export['templates'][0]
master = template['items'][0]['key']
assert master == 'pfsense.dhcp.stats[v2,json]'
assert export['version'] == '6.0'
ids = re.findall(r'"uuid": "([^"]+)"', json.dumps(export))
assert len(set(ids)) == len(ids) and all(uuid.UUID(u).version == 4 for u in ids)
assert template['macros'][0]['value'] == '0'

# Números sintéticos, sem consultar o DHCP de uma máquina real.
def pool(start, end):
    return {'range': {'from': '192.0.2.'+str(start), 'to': '192.0.2.'+str(end)}}

config = {'dhcpd': {
    'lan': dict(pool(1, 60), enable='', pool=[pool(70, 79), pool(90, 99), pool(120, 159)]),
    'opt2': dict(pool(190, 210), enable=''),
    'opt3': dict(pool(220, 225), enable=''),
    'opt4': pool(230, 235)
}}
with tempfile.TemporaryDirectory() as tmp:
    tmp = Path(tmp)
    shutil.copy(root/'dhcp_leases.php', tmp)
    (tmp/'config.inc').write_text("""<?php
    $g=['dhcpd_chroot_path'=>__DIR__];
    $config=json_decode(file_get_contents(__DIR__.'/test.json'),true);
    function convert_friendly_interface_to_friendly_descr($id){return strtoupper($id);}
    function gettext($s){return $s;}
    """)
    (tmp/'functions.inc').write_text("""<?php
    function system_get_dhcpleases($dns){
        if ($dns!==false || isset($GLOBALS['already_called'])) throw new Exception();
        $GLOBALS['already_called']=1;
        return ['lease'=>json_decode(file_get_contents(__DIR__.'/var/db/dhcpd.leases'),true)];
    }
    """)
    leases = tmp/'var/db/dhcpd.leases'
    leases.parent.mkdir(parents=True)

    def run(*args):
        (tmp/'test.json').write_text(json.dumps(config))
        return subprocess.check_output([os.environ.get('PHP','php'),'-n','-d','include_path=.',
                                        'dhcp_leases.php',*args],cwd=tmp,text=True)

    def sample(n):
        rows = [{'ip':str(ipaddress.IPv4Address('192.0.2.70')+i),'act':'active'} for i in range(n)]
        rows += [{'ip':'192.0.2.1','act':'active'}]*3
        rows += [{'ip':'192.0.2.2','act':'expired'},{'ip':'192.0.2.3','act':'static'},
                 {'ip':'192.0.2.89','act':'active'},{'ip':'192.0.2.120','act':'reserved'}]
        leases.write_text(json.dumps(rows))
        data = json.loads(run('pool_stats','v2','json'))
        assert data == json.loads(run('snapshot'))
        assert data['status'] == 'OK'
        assert data['interfaces']['lan']['total'] == 120
        assert data['interfaces']['lan']['used'] == n+1
        assert data['interfaces']['opt2']['free'] == 21
        assert data['interfaces']['opt2']['pused'] == 0
        assert len(data['ranges']) == 4 and len(data['interfaces']) == 3
        assert int(run('pool_stats','lan','used')) == n+1
        assert run('pool_stats','lan') == '120'
        assert json.loads(run('discovery'))['data'][0] == {'{#POOL}':'lan','{#POOLNAME}':'LAN'}
        keys = set()
        for rule in template['discovery_rules']:
            assert rule['master_item']['key'] == master
            table = rule['preprocessing'][0]['parameters'][0].split('.')[-1]
            for meta in data['lld'][table]:
                def sub(s):
                    for k,v in meta.items():
                        s=s.replace(k,str(v))
                    return s
                for item in rule['item_prototypes']:
                    key = sub(item['key'])
                    assert item['master_item']['key'] == master and key not in keys
                    keys.add(key)
                    path = sub(item['preprocessing'][0]['parameters'][0])
                    section, identifier, field = re.fullmatch(r"\$\.(\w+)\['(\w+)'\]\.(\w+)",path).groups()
                    assert section == table and data[section][identifier][field] >= 0
        assert len(keys) == 28
        assert sum(m['free']==0 for m in data['ranges'].values()) == int(n==10)

    sample(6)
    sample(10)
    leases.write_text('[]')
    assert all(r['used']==0 for r in json.loads(run('snapshot'))['ranges'].values())
    leases.unlink()
    assert 'lld' not in json.loads(run('snapshot'))
    config['dhcpd']['lan']['pool'].append(pool(59,69))
    assert 'sobrepostas' in json.loads(run('snapshot'))['status']
print('OK: CLI, chaves, descoberta, capacidade, saturação, zero, fonte ausente e faixas sobrepostas.')
