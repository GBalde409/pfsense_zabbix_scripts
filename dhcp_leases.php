<?php
// pfSense DHCPv4 / Zabbix 6. Mantém discovery e pool_stats <interface> [total|used].
// O UserParameter flexível existente encaminha pfsense.dhcp.stats[v2,json].
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once('config.inc');
require_once('functions.inc');

function dhcpv2_interfaces() {
    global $config;
    if (empty($config) || !is_array($config)) {
        throw new RuntimeException('Configuração do pfSense indisponível.');
    }
    $result = [];
    foreach ((array)($config['dhcpd'] ?? []) as $id => $if) {
        if (!isset($if['enable']) || (!isset($if['range']) && !isset($if['pool']))) {
            continue;
        }
        $result[$id] = [
            '{#POOL}' => $id,
            '{#POOLNAME}' => convert_friendly_interface_to_friendly_descr($id) ?: strtoupper($id)
        ];
    }
    return $result;
}

function dhcpv2_ranges($id) {
    global $config;
    $if = $config['dhcpd'][$id];
    $extra = is_array($if['pool'] ?? null) ? $if['pool'] : [];
    $ranges = [];
    foreach (array_merge([$if], $extra) as $entry) {
        $from = $entry['range']['from'] ?? '';
        $to = $entry['range']['to'] ?? '';
        if ($from === '' && $to === '') {
            continue;
        }
        $a = ip2long($from);
        $b = ip2long($to);
        if ($a === false || $b === false || $a > $b) {
            throw new RuntimeException("Faixa IPv4 inválida em $id.");
        }
        $rid = $id . '_' . str_replace('.', '_', $from . '_' . $to);
        foreach ($ranges as $previous) {
            if ($a <= $previous['b'] && $b >= $previous['a']) {
                throw new RuntimeException("Faixas sobrepostas em $id.");
            }
        }
        $ranges[$rid] = ['a' => $a, 'b' => $b, 'from' => $from, 'to' => $to];
    }
    if (!$ranges) {
        throw new RuntimeException("Nenhuma faixa IPv4 válida em $id.");
    }
    return $ranges;
}

function dhcpv2_active() {
    global $g;
    if (function_exists('dhcp_is_backend') && dhcp_is_backend('kea')) {
        $run = function_exists('g_get') ? g_get('varrun_path') : '/var/run';
        if (!file_exists('/tmp/kea4-ctrl-socket') && !file_exists($run.'/kea/kea4-ctrl-socket')) {
            throw new RuntimeException('Socket do Kea DHCPv4 indisponível.');
        }
    } else {
        $file = ($g['dhcpd_chroot_path'] ?? '/var/dhcpd').'/var/db/dhcpd.leases';
        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException('Base do ISC DHCP indisponível para leitura.');
        }
    }

    // Falhas de I/O podem aparecer como lista vazia na função do pfSense.
    set_error_handler(function ($level, $message) {
        if (preg_match('/^(file|fopen|socket_[a-z_]+)\\(/i', $message)) {
            throw new RuntimeException('Falha de leitura do serviço DHCPv4.');
        }
        return false;
    }, E_WARNING);
    try {
        // Mesma fonte da GUI. O pfSense resolve o último estado por IP, sem DNS reverso.
        $data = system_get_dhcpleases(false);
    } finally {
        restore_error_handler();
    }
    if (!is_array($data['lease'] ?? null)) {
        throw new RuntimeException('Resposta inválida do serviço DHCPv4.');
    }
    $active = gettext('active');
    $unique = [];
    foreach ($data['lease'] as $row) {
        if (($row['act'] ?? null) !== $active) {
            continue;
        }
        $ip = ip2long($row['ip'] ?? '');
        if ($ip === false) {
            throw new RuntimeException('Concessão ativa sem IPv4 válido.');
        }
        $unique[$ip] = true;
    }
    return array_keys($unique);
}

function dhcpv2_values($used, $total) {
    if ($total < 1 || $used < 0 || $used > $total) {
        throw new RuntimeException('Contagem DHCP inconsistente.');
    }
    return ['total' => $total, 'used' => $used, 'free' => $total - $used,
            'pused' => round(100.0 * $used / $total, 6)];
}

function dhcpv2_snapshot($interfaces, $with_leases = true) {
    $out = ['version' => 2, 'status' => 'OK',
            'lld' => ['interfaces' => [], 'ranges' => []],
            'interfaces' => [], 'ranges' => []];
    $sets = [];
    $seen = [];
    foreach ($interfaces as $id => $meta) {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $id)) {
            throw new RuntimeException('Identificador interno de interface inválido.');
        }
        $sets[$id] = dhcpv2_ranges($id);
        foreach ($sets[$id] as $r) {
            foreach ($seen as $other) {
                if ($r['a'] <= $other['b'] && $r['b'] >= $other['a']) {
                    throw new RuntimeException("Sobreposição IPv4 entre $id e ".$other['id'].'.');
                }
            }
            $seen[] = $r + ['id' => $id];
        }
    }
    $ips = ($with_leases && $sets) ? dhcpv2_active() : [];
    foreach ($sets as $id => $ranges) {
        $meta = $interfaces[$id] + ['{#NRANGES}' => count($ranges)];
        $out['lld']['interfaces'][] = $meta;
        $total = $used = 0;
        foreach ($ranges as $rid => $r) {
            $size = $r['b'] - $r['a'] + 1;
            $n = 0;
            foreach ($ips as $ip) {
                if ($ip >= $r['a'] && $ip <= $r['b']) {
                    $n++;
                }
            }
            $total += $size;
            $used += $n;
            if (count($ranges) > 1) {
                $out['lld']['ranges'][] = $meta + [
                    '{#RANGEID}' => $rid, '{#RANGESTART}' => $r['from'], '{#RANGEEND}' => $r['to']
                ];
                $out['ranges'][$rid] = dhcpv2_values($n, $size);
            }
        }
        $out['interfaces'][$id] = dhcpv2_values($used, $total);
    }
    return $out;
}

function dhcpv2_json($value) {
    $result = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($result === false) {
        throw new RuntimeException('Erro ao codificar JSON DHCP.');
    }
    return $result;
}

$action = trim($argv[1] ?? 'discovery');
$target = trim($argv[2] ?? '');
$metric = trim($argv[3] ?? 'total');
$master = $action === 'snapshot' ||
          ($action === 'pool_stats' && $target === 'v2' && $metric === 'json');
try {
    $interfaces = dhcpv2_interfaces();
    if ($action === 'discovery') {
        echo dhcpv2_json(['data' => array_values($interfaces)]);
    } elseif ($master) {
        $snapshot = dhcpv2_snapshot($interfaces);
        $snapshot['interfaces'] = (object)$snapshot['interfaces'];
        $snapshot['ranges'] = (object)$snapshot['ranges'];
        echo dhcpv2_json($snapshot);
    } elseif ($action === 'pool_stats' && isset($interfaces[$target]) &&
              in_array($metric, ['total', 'used'], true)) {
        $snapshot = dhcpv2_snapshot([$target => $interfaces[$target]], $metric === 'used');
        echo $snapshot['interfaces'][$target][$metric];
    } else {
        throw new RuntimeException('Interface inválida ou comando inválido. Use discovery, snapshot ou pool_stats <interface> [total|used].');
    }
} catch (Throwable $e) {
    $message = $e instanceof RuntimeException ? $e->getMessage() : 'Erro interno na leitura do DHCPv4.';
    if ($master) {
        // Sem arrays LLD em caso de falha. O template descarta apenas as métricas.
        echo dhcpv2_json(['version' => 2, 'status' => $message]);
    } else {
        fwrite(STDERR, 'dhcp_leases: '.$message.PHP_EOL);
        exit(1);
    }
}
