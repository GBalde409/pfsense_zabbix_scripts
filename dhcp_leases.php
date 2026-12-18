<?php

// Zabbix CLI: discovery | pool_stats <interface> [total|used]
require_once("config.inc");
require_once("functions.inc");

function zbx_dhcp_error($message) {
    fwrite(STDERR, "dhcp_leases: " . $message . PHP_EOL);
    exit(1);
}

if (empty($config) || !is_array($config)) {
    zbx_dhcp_error("Configuração do pfSense indisponível.");
}
$dhcp = is_array($config['dhcpd'] ?? null) ? $config['dhcpd'] : [];
$action = trim($argv[1] ?? 'discovery');

if ($action === 'discovery') {
    // Uma linha por interface, inclusive quando há pools adicionais.
    $discovery = ['data' => []];
    foreach ($dhcp as $iface => $dhcpif) {
        if (!isset($dhcpif['enable']) ||
            (!isset($dhcpif['range']) && !isset($dhcpif['pool']))) {
            continue;
        }
        $name = convert_friendly_interface_to_friendly_descr($iface);
        $discovery['data'][] = [
            '{#POOL}' => $iface,
            '{#POOLNAME}' => $name ?: strtoupper($iface)
        ];
    }
    $json = json_encode($discovery);
    if ($json === false) {
        zbx_dhcp_error("Não foi possível codificar a descoberta.");
    }
    echo $json;
    exit;
}

$target = trim($argv[2] ?? '');
$metric = trim($argv[3] ?? 'total');
if ($action !== 'pool_stats' || !in_array($metric, ['total', 'used'], true)) {
    zbx_dhcp_error("Uso: discovery | pool_stats <interface> [total|used]");
}
if (!isset($dhcp[$target]['enable'])) {
    zbx_dhcp_error("Interface inexistente ou DHCP desativado.");
}

// Mantém a capacidade inclusiva da faixa principal e das adicionais.
$dhcpif = $dhcp[$target];
$ranges = [];
$total = 0;
$additional = is_array($dhcpif['pool'] ?? null) ? $dhcpif['pool'] : [];
foreach (array_merge([$dhcpif], $additional) as $pool) {
    $from = $pool['range']['from'] ?? '';
    $to = $pool['range']['to'] ?? '';
    if ($from === '' && $to === '') {
        continue;
    }
    $first = ip2long($from);
    $last = ip2long($to);
    if ($first === false || $last === false || $first > $last) {
        zbx_dhcp_error("Faixa IPv4 inválida.");
    }
    $ranges[] = [$first, $last];
    $total += $last - $first + 1;
}
if (!$ranges) {
    zbx_dhcp_error("Interface sem faixa DHCP válida.");
}
if ($metric === 'total') {
    echo $total;
    exit;
}

// A função nativa pode retornar uma lista vazia quando a fonte está ausente.
if (function_exists('dhcp_is_backend') && dhcp_is_backend('kea')) {
    $run = function_exists('g_get') ? g_get('varrun_path') : '/var/run';
    if (!file_exists('/tmp/kea4-ctrl-socket') &&
        !file_exists($run . '/kea/kea4-ctrl-socket')) {
        zbx_dhcp_error("Socket do Kea DHCPv4 indisponível.");
    }
} else {
    $file = ($g['dhcpd_chroot_path'] ?? '/var/dhcpd') . '/var/db/dhcpd.leases';
    if (!is_file($file) || !is_readable($file)) {
        zbx_dhcp_error("Base do ISC DHCP indisponível para leitura.");
    }
}

// Mesma fonte de Status > DHCP Leases. false evita consultas DNS reversas.
// O pfSense resolve o histórico por IP antes da filtragem pelo estado atual.
$leases = system_get_dhcpleases(false);
if (!is_array($leases['lease'] ?? null)) {
    zbx_dhcp_error("Resposta inválida ao consultar as concessões DHCP.");
}
$active = gettext('active');
$used = [];
foreach ($leases['lease'] as $lease) {
    if (($lease['act'] ?? null) !== $active) {
        continue;
    }
    $ip = ip2long($lease['ip'] ?? '');
    if ($ip === false) {
        continue;
    }
    foreach ($ranges as [$first, $last]) {
        if ($ip >= $first && $ip <= $last) {
            $used[$ip] = true;
            break;
        }
    }
}
echo count($used);
