<?php
// Exclusivo para DHCPv4. O template fixa o SHA256 do atualizador e do PHP aprovado.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
umask(0077);
ini_set('display_errors', '0');
putenv('PATH=/sbin:/bin:/usr/sbin:/usr/bin:/usr/local/sbin:/usr/local/bin');
const STATE_DIR = '/var/db/zbx-dhcp-update';
const LIVE = '/usr/local/bin/dhcp_leases.php';
const PHP_CLI = '/usr/local/bin/php';
const AGENT = '/usr/local/sbin/zabbix_agentd';
const CONF = '/usr/local/etc/zabbix6/zabbix_agentd.conf';
const SOURCE = 'https://raw.githubusercontent.com/GBalde409/pfsense_zabbix_scripts/';
const PILOT_SHA = '33e6f17e9982b115f457b7999fec8ac679fd6141819e00b3d2b67ab16e7ffd47';
const PILOT_REF = '3f900e6e6ef2bcf025718636dbdc0feff76cf07f';
// 6deb319f só media a faixa principal. Esta exceção vale apenas para essa origem.
const PRIMARY_ONLY = '959bbf2cb92661c9522e70d7a3c63e160d00297420c1c9e31f47d113ea47d829';
const KNOWN = [
    PRIMARY_ONLY,
    PILOT_SHA,
    '579bd5afeb5808c0c2ec51367166c5a03a1acab1d7a8cb937a089090a27b3011',
    '1abd129275da8b1c6f7fcf91ec0b5a6349e10c2b7d1589600054e71b24db3e12',
    '890a9c5ec0288164d4568896be9e43c0e0c2cdb15c81b917f2f3a1fc370ed0d3'
];

function ensure_ok($ok, $reason) {
    if (!$ok) throw new RuntimeException($reason);
}
function digest($file) {
    clearstatcache(true, $file);
    return is_file($file) && !is_link($file) ? (hash_file('sha256', $file) ?: '') : '';
}
function save_state($path, $value) {
    $text = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $tmp = tempnam(STATE_DIR, 'st-');
    ensure_ok($tmp && $text !== false && file_put_contents($tmp, $text) === strlen($text)
        && rename($tmp, $path), 'falha ao gravar estado');
}
function read_state($path) {
    return is_file($path) ? json_decode(file_get_contents($path), true) : [];
}
function report($state, $message) {
    global $mode, $approved, $preview;
    $prev = read_state('previous.json');
    $r = ['state'=>$state, 'mode'=>$mode, 'at'=>time(), 'message'=>$message,
          'installed'=>digest(LIVE), 'approved'=>$approved,
          'previous'=>$prev['old'] ?? '', 'changed_at'=>$prev['at'] ?? 0];
    if ($state === 'PRONTO' && isset($preview)) $r['preview'] = $preview;
    save_state('status.json', $r);
    echo json_encode($r, JSON_UNESCAPED_UNICODE).PHP_EOL;
}
function run_checked($args, $reason) {
    $cmd = implode(' ', array_map('escapeshellarg', $args));
    exec($cmd.' 2>&1', $lines, $rc);
    ensure_ok($rc === 0, $reason);
    return trim(implode("\n", $lines));
}
function php_out($file, ...$args) {
    return run_checked(array_merge([PHP_CLI,$file],$args), 'falha ao executar PHP');
}
function discovery($file) {
    $d = json_decode(php_out($file, 'discovery'), true);
    ensure_ok(!empty($d['data']) && is_array($d['data']), 'LLD ausente ou vazia');
    return $d['data'];
}
function sample($text, $lld) {
    $s = json_decode($text,true);
    ensure_ok(is_array($s), 'JSON V2 inválido. Confira avisos do PHP.');
    ensure_ok(($s['version'] ?? null) === 2, 'versão do snapshot incompatível');
    ensure_ok(($s['status'] ?? '') === 'OK', 'Coletor V2: '.($s['status'] ?? 'sem estado'));
    ensure_ok(is_array($s['interfaces'] ?? null) && count($s['interfaces']) === count($lld),
        'quantidade de interfaces diferente da LLD');
    foreach ($lld as $row) {
        $id = $row['{#POOL}'] ?? '';
        ensure_ok(preg_match('/^[a-zA-Z0-9_-]+$/D', $id), 'ID inválido na LLD');
        $r = $s['interfaces'][$id] ?? [];
        ensure_ok(isset($r['used'],$r['total'],$r['free'],$r['pused']) && $r['total'] > 0 &&
            $r['used'] >= 0 && $r['free'] >= 0 && $r['total'] === $r['used'] + $r['free'] &&
            abs($r['pused']-100*$r['used']/$r['total']) < 0.00001, 'métricas inconsistentes');
    }
    return $s;
}
// Qualquer remoção exige confirmação independente pelo cadastro do pfSense.
// O coletor já conferiu as faixas remanescentes no arquivo gerado pelo Kea.
function verify_discovery($oldRows, $rows, $data) {
    if ($oldRows === $rows) return [];
    $code = <<<'PHP'
ob_start();
require_once 'config.inc';
require_once 'functions.inc';
$inactive = [];
if (function_exists('dhcp_is_backend') && dhcp_is_backend('kea') && !empty($config['interfaces'])) {
    foreach (($config['dhcpd'] ?? []) as $id => $if) {
        if (isset($if['enable']) && !isset($config['interfaces'][$id]['enable'])) {
            $inactive[$id] = isset($config['interfaces'][$id]) ? 'desabilitada' : 'ausente';
        }
    }
}
ob_end_clean();
echo json_encode($inactive);
PHP;
    $inactive = json_decode(php_out('-r',$code),true);
    ensure_ok(is_array($inactive) && $inactive, 'descoberta mudou sem confirmação de interface residual');
    $kept = $removed = [];
    foreach ($oldRows as $row) {
        $id = $row['{#POOL}'] ?? '';
        if (isset($inactive[$id]) && ($data['ignored'][$id] ?? null) === $inactive[$id]) {
            $removed[] = $id;
        } else {
            $kept[] = $row;
        }
    }
    ensure_ok($removed && $kept === $rows, 'LLD divergente além das interfaces residuais confirmadas');
    return $removed;
}
// Consulta somente os limites das faixas, sem gravar ou retornar o config.xml.
function configured_ranges() {
    $code = <<<'PHP'
ob_start();
require_once 'config.inc';
$out = [];
foreach (($config['dhcpd'] ?? []) as $id => $if) {
    if (!isset($if['enable'], $if['range'])) continue;
    $out[$id] = [$if['range']];
    foreach (($if['pool'] ?? []) as $pool) {
        $out[$id][] = $pool['range'] ?? [];
    }
}
ob_end_clean();
echo json_encode($out);
PHP;
    $ranges = json_decode(php_out('-r',$code),true);
    ensure_ok(is_array($ranges) && $ranges, 'não foi possível conferir as faixas do pfSense');
    return $ranges;
}
function check_primary_only($id,$oldTotal,$data,$ranges) {
    $expected = 0;
    $seen = [];
    foreach ($ranges as $i => $range) {
        $from = ip2long($range['from'] ?? '');
        $to = ip2long($range['to'] ?? '');
        ensure_ok($from !== false && $to !== false && $from <= $to, "faixa inválida em $id");
        foreach ($seen as $pair) {
            ensure_ok($to < $pair[0] || $from > $pair[1], "sobreposição em $id");
        }
        $seen[] = [$from,$to];
        $size = $to - $from + 1;
        if ($i === 0) ensure_ok($oldTotal === (string)$size, "faixa principal divergente em $id");
        if (count($ranges) > 1) {
            $key = $id.'_'.str_replace('.', '_', $range['from'].'_'.$range['to']);
            ensure_ok(($data['ranges'][$key]['total'] ?? null) === $size, "faixa V2 divergente em $id");
        }
        $expected += $size;
    }
    ensure_ok($expected > 0 && $data['interfaces'][$id]['total'] === $expected,
        "capacidade V2 diferente da soma configurada em $id");
}
function agent_value($key) {
    $reply = run_checked([AGENT,'-c',CONF,'-t',$key], 'falha em zabbix_agentd -t');
    ensure_ok(preg_match('/^'.preg_quote($key,'/').'\s+\[t\|(.*)\]$/m', $reply, $m),
        'chave sem resposta válida: '.$key);
    return $m[1];
}
function postcheck($lld,$before) {
    $live = json_decode(agent_value('pfsense.dhcp.discovery'), true);
    ensure_ok(($live['data'] ?? null) === $lld, 'LLD divergente no agente');
    $s = sample(agent_value('pfsense.dhcp.stats[v2,json]'),$lld);
    foreach ($before['interfaces'] as $iface => $values) {
        ensure_ok($s['interfaces'][$iface]['total'] === $values['total'],
            "capacidade mudou durante a instalação em $iface");
    }
    $id = $lld[0]['{#POOL}'];
    $total = agent_value('pfsense.dhcp.stats['.$id.',total]');
    $used = agent_value('pfsense.dhcp.stats['.$id.',used]');
    ensure_ok($total === (string)$s['interfaces'][$id]['total'] &&
        preg_match('/^[0-9]+$/D', $used) && (int)$used <= (int)$total, 'chaves antigas inválidas');
}
function exchange_file($from,$expected,$before,$meta) {
    $dir = dirname(LIVE);
    $tmp = tempnam($dir,'.dhcp-');
    ensure_ok($tmp && dirname($tmp)===$dir, 'sem espaço para preparar arquivo');
    try {
        ensure_ok(copy($from,$tmp) && digest($tmp)===$expected, 'cópia divergente');
        ensure_ok(chown($tmp,0) && chgrp($tmp,$meta['gid']) && chmod($tmp,$meta['mode'] & 0777),
            'não foi possível preservar as permissões');
        ensure_ok(digest(LIVE)===$before && rename($tmp,LIVE), 'arquivo mudou durante a operação');
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}
function revert_install($prev) {
    ensure_ok(isset($prev['old'],$prev['new'],$prev['mode'],$prev['gid']) &&
        preg_match('/^[0-9a-f]{64}$/D',$prev['old']), 'nenhum backup válido');
    $backup = 'backup-'.$prev['old'].'.php';
    ensure_ok(digest($backup)===$prev['old'], 'backup ausente ou alterado');
    save_state('hold.json',['at'=>time()]);
    exchange_file($backup,$prev['old'],$prev['new'],$prev);
    ensure_ok(digest(LIVE)===$prev['old'], 'confira o arquivo restaurado');
}

$mode = $argv[1] ?? '';
$approved = $argv[2] ?? '';
if (trim((string)shell_exec('/usr/bin/id -u')) !== '0' || is_link(STATE_DIR) ||
    !chdir(STATE_DIR) || fileowner('.')!==0 || (fileperms('.') & 0077)) exit(2);
$lock = fopen('lock','c');
if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) exit(3);
$download = null;
register_shutdown_function(function () use (&$download) {
    if ($download && is_file($download)) unlink($download);
});
try {
    $prev = read_state('previous.json');
    if (is_file('pending.json')) {
        $pending = read_state('pending.json');
        ensure_ok(isset($pending['old'],$pending['new']), 'registro de troca incompleto');
        if (digest(LIVE) === $pending['new']) {
            revert_install($pending);
            ensure_ok(unlink('pending.json'), 'confira o registro de troca');
            report('REVERTIDO','Troca anterior interrompida. Backup restaurado, aplicação suspensa.');
            exit(1);
        }
        ensure_ok(digest(LIVE) === $pending['old'] && unlink('pending.json'), 'troca interrompida. Confira o arquivo local');
    }
    if ($mode === 'restore') {
        $approved = $prev['new'] ?? '';
        revert_install($prev);
        report('REVERTIDO','Backup restaurado. Aplicação automática suspensa.');
        exit(0);
    }
    if ($mode === 'resume') {
        if (is_file('hold.json')) ensure_ok(unlink('hold.json'),'falha ao liberar');
        report('LIBERADO','Execute a verificação novamente.');
        exit(0);
    }
    ensure_ok(in_array($mode,['check','apply'],true) && preg_match('/^[0-9a-f]{64}$/D',$approved),
        'modo ou hash inválido');
    if (is_file('hold.json')) {
        report('BLOQUEADO','Aplicação suspensa após reversão. Confira o backup e o agente.');
        exit(0);
    }
    $old = digest(LIVE);
    ensure_ok($old !== '' && fileowner(LIVE)===0 && !(fileperms(LIVE) & 0002),
        'arquivo ausente, link ou permissões inseguras');
    if (!in_array($old,KNOWN,true) && $old !== $approved && $old !== ($prev['new'] ?? '')) {
        report('DIVERGENTE','Versão local desconhecida. Preservada para revisão.');
        exit(0);
    }
    ensure_ok(is_executable(PHP_CLI) && is_executable(AGENT) && is_readable(CONF),'caminho local incompatível');
    $download = tempnam(STATE_DIR,'dl-');
    ensure_ok($download !== false,'falha ao criar temporário');
    $ref = $approved === PILOT_SHA ? PILOT_REF : 'main';
    $url = SOURCE.$ref.'/dhcp_leases.php';
    run_checked(['/usr/local/bin/curl','-q','--fail','--silent','--show-error','--proto','=https',
        '--connect-timeout','10','--max-time','45','--max-filesize','262144','-o',$download,$url],
        'falha de download HTTPS do PHP');
    if (digest($download) !== $approved) {
        report('NAO_APROVADO','SHA256 da origem diferente do autorizado. Nenhum código baixado executado.');
        exit(0);
    }
    if ($old === $approved) {
        report('ATUAL','SHA256 local e remoto conferidos. Sem troca.');
        exit(0);
    }
    run_checked([PHP_CLI,'-l',$download],'sintaxe PHP inválida');
    $oldRows = discovery(LIVE);
    $json = php_out($download,'pool_stats','v2','json');
    $check = json_decode($json,true);
    if (is_array($check) && ($check['status'] ?? '') !== 'OK') {
        throw new RuntimeException('Coletor V2: '.($check['status'] ?? 'sem estado'));
    }
    $lld = discovery($download);
    $data = sample($json,$lld);
    $removed = verify_discovery($oldRows,$lld,$data);
    $legacy = $old === PRIMARY_ONLY;
    $ranges = $legacy ? configured_ranges() : [];
    $changes = [];
    foreach ($lld as $row) {
        $id = $row['{#POOL}'];
        $was = php_out(LIVE,'pool_stats',$id,'total');
        $total = (string)$data['interfaces'][$id]['total'];
        if ($legacy) {
            check_primary_only($id,$was,$data,$ranges[$id] ?? []);
            if ($was !== $total) $changes[] = "$id $was → $total";
        } else {
            ensure_ok($was === $total, "capacidade antiga e nova diferentes em $id");
        }
    }
    if ($mode === 'check') {
        $preview = ['ignored'=>$data['ignored'] ?? [],'interfaces'=>$data['interfaces']];
        if (isset($data['kea_socket'])) $preview['kea_socket'] = $data['kea_socket'];
        $note = $changes ? ' Soma confirmada no pfSense. '.implode(', ',array_slice($changes,0,3)) : '';
        if ($removed) $note = ' Fora da LLD: '.implode(', ',array_slice($removed,0,3)).'.'.$note;
        report('PRONTO','SHA256, sintaxe, LLD, capacidades e JSON válidos. Sem troca.'.$note);
        exit(0);
    }
    $backup = 'backup-'.$old.'.php';
    if (!file_exists($backup)) {
        $tmp = tempnam(STATE_DIR,'bak-');
        ensure_ok($tmp && copy(LIVE,$tmp) && digest($tmp)===$old && rename($tmp,$backup),'backup falhou');
    }
    ensure_ok(digest($backup)===$old && digest(LIVE)===$old,'original ou backup divergente');
    $prev = ['old'=>$old,'new'=>$approved,'at'=>time(),'gid'=>filegroup(LIVE),'mode'=>fileperms(LIVE)&0777];
    save_state('pending.json',$prev);
    exchange_file($download,$approved,$old,$prev);
    try {
        ensure_ok(digest(LIVE)===$approved,'hash pós-troca divergente');
        postcheck($lld,$data);
        ensure_ok(rename('pending.json','previous.json'),'falha ao registrar a troca');
    } catch (Throwable $failure) {
        revert_install($prev);
        if (is_file('pending.json')) unlink('pending.json');
        report('REVERTIDO','Falha pós-troca. Original restaurado. '.$failure->getMessage());
        exit(1);
    }
    report('INSTALADO','Troca concluída e chaves locais validadas.');
} catch (Throwable $e) {
    report('ERRO',$e instanceof RuntimeException ? $e->getMessage() : 'falha interna no atualizador');
    exit(1);
}
