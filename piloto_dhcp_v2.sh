#!/bin/sh
# Piloto manual, um UTM por vez. Executar como root com /bin/sh.
set -eu
umask 077
PATH=/sbin:/bin:/usr/sbin:/usr/bin:/usr/local/sbin:/usr/local/bin
export PATH
cd /root
dir=/root/piloto-dhcp-v2
prod=/usr/local/bin/dhcp_leases.php
php=/usr/local/bin/php
agent=/usr/local/sbin/zabbix_agentd
conf=/usr/local/etc/zabbix6/zabbix_agentd.conf
candidate="$dir/candidato.php"
backup="$dir/original.php"
expected=890a9c5ec0288164d4568896be9e43c0e0c2cdb15c81b917f2f3a1fc370ed0d3
source_url=https://raw.githubusercontent.com/GBalde409/pfsense_zabbix_scripts/03d2c2602d6489a6d8c5cfe5d55cd6823898b4d5/dhcp_leases.php

fail() { echo "ERRO: $*" >&2; exit 1; }
[ "$(id -u)" = 0 ] || fail "Execute como root."
[ -f "$prod" ] && [ ! -L "$prod" ] || fail "Arquivo de produção ausente ou link."
[ ! -L "$dir" ] || fail "Diretório de trabalho inválido."
mkdir -p "$dir"
chmod 700 "$dir"
mkdir "$dir/lock" || fail "Piloto em uso. Verifique a execução anterior."
tmp=''
cleanup() {
    if [ -n "$tmp" ]; then rm -f "$tmp"; fi
    rmdir "$dir/lock"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

summary() {
    "$php" -r '
    $s=trim(stream_get_contents(STDIN));
    if (preg_match("/^.*?\\[t\\|(\\{.*\\})\\]\\s*$/s", $s, $m)) $s=$m[1];
    $d=json_decode($s,true);
    if (($d["version"]??0)!==2 || ($d["status"]??"")!=="OK" || empty($d["lld"]["interfaces"])) {
        fwrite(STDERR,"Falha ou nenhuma interface descoberta: ".($d["status"]??"JSON inválido").PHP_EOL);
        exit(1);
    }
    foreach (["interfaces","ranges"] as $table) {
        foreach ($d["lld"][$table] as $item) {
            $id=$item["{#POOL}"];
            $label=$id." ".$item["{#POOLNAME}"];
            if ($table==="ranges") {
                $id=$item["{#RANGEID}"];
                $label.=" ".$item["{#RANGESTART}"]."-".$item["{#RANGEEND}"];
            }
            $r=$d[$table][$id]??null;
            if (!$r || $r["total"]<1 || $r["used"]<0 || $r["free"]<0 ||
                $r["used"]+$r["free"]!==$r["total"] ||
                abs($r["pused"]-100*$r["used"]/$r["total"])>0.00001) exit(1);
            printf("%s | %d/%d | livres %d | %.2f%%\n",$label,$r["used"],$r["total"],$r["free"],$r["pused"]);
        }
    }
    echo "Interfaces: ".count($d["interfaces"])." | Faixas individuais: ".count($d["ranges"]).PHP_EOL;
    '
}
preflight() {
    [ "$(sha256 -q "$candidate")" = "$expected" ] || fail "SHA256 do candidato divergente."
    "$php" -l "$candidate"
    "$php" "$prod" discovery > "$dir/legado.json"
    "$php" "$candidate" discovery > "$dir/compativel.json"
    "$php" -r '
        $old=json_decode(file_get_contents($argv[1]),true);
        $new=json_decode(file_get_contents($argv[2]),true);
        exit(is_array($old) && $old === $new ? 0 : 1);
    ' "$dir/legado.json" "$dir/compativel.json" || fail "A descoberta antiga é diferente. Produção preservada."
    echo "LLD anterior preservada."
    "$php" "$candidate" pool_stats v2 json > "$dir/amostra.json"
    summary < "$dir/amostra.json"
}
agent_test() {
    "$agent" -c "$conf" -t 'pfsense.dhcp.stats[v2,json]' > "$dir/agent.txt" || return 1
    summary < "$dir/agent.txt" || return 1
    "$agent" -c "$conf" -t 'pfsense.dhcp.discovery' > "$dir/lld.txt" || return 1
    grep -F -q -e "[t|$(cat "$dir/compativel.json")]" "$dir/lld.txt" || return 1
    for metric in total used; do
        "$agent" -c "$conf" -t "pfsense.dhcp.stats[lan,$metric]" > "$dir/lan.txt" || return 1
        grep -E '\[t\|[0-9]+\]$' "$dir/lan.txt" || return 1
    done
}
restore() {
    [ -f "$backup" ] && [ -f "$dir/original.sha256" ] || fail "Backup indisponível."
    [ "$(sha256 -q "$backup")" = "$(cat "$dir/original.sha256")" ] || fail "Backup alterado."
    [ "$(sha256 -q "$prod")" = "$expected" ] || fail "Produção mudou. Restauração automática cancelada."
    tmp=$(mktemp "$prod.XXXXXX")
    cp -p "$backup" "$tmp"
    cmp "$backup" "$tmp"
    mv -f "$tmp" "$prod"
    tmp=''
    echo "Versão original restaurada."
}

case "${1:-}" in
    verificar)
        [ -x "$agent" ] && [ -r "$conf" ] || fail "Confira o caminho do agente Zabbix 6."
        tmp=$(mktemp "$dir/download.XXXXXX")
        curl --connect-timeout 10 --max-time 60 -fsSL "$source_url" -o "$tmp"
        [ "$(sha256 -q "$tmp")" = "$expected" ] || fail "Download divergente."
        mv -f "$tmp" "$candidate"
        tmp=''
        preflight
        sha256 -q "$prod" > "$dir/verificado.sha256"
        echo "Pré-teste OK. Script de produção intacto."
        ;;
    instalar)
        [ -f "$dir/verificado.sha256" ] || fail "Execute verificar primeiro."
        [ ! -e "$backup" ] || fail "Já existe backup. Use validar ou restaurar."
        [ "$(sha256 -q "$prod")" = "$(cat "$dir/verificado.sha256")" ] || fail "Produção mudou desde o teste."
        [ "$(sha256 -q "$prod")" != "$expected" ] || fail "V2 já instalada."
        preflight
        cp -p "$prod" "$backup"
        cmp "$prod" "$backup"
        sha256 -q "$backup" > "$dir/original.sha256"
        tmp=$(mktemp "$prod.XXXXXX")
        cp -p "$prod" "$tmp"
        cat "$candidate" > "$tmp"
        [ "$(sha256 -q "$tmp")" = "$expected" ] || fail "Cópia divergente."
        cmp "$prod" "$backup"
        mv -f "$tmp" "$prod"
        tmp=''
        if ! agent_test; then
            echo "Falha no teste local do agente. Revertendo." >&2
            restore
            exit 1
        fi
        echo "V2 instalada. Testes locais OK. Backup: $backup"
        ;;
    validar)
        [ "$(sha256 -q "$prod")" = "$expected" ] || fail "Versão instalada diferente da V2 do piloto."
        agent_test || fail "Falha no agente ou descoberta divergente. Confira $dir."
        echo "Hash e testes locais OK."
        ;;
    restaurar) restore ;;
    *) fail "Uso: /bin/sh $0 verificar|instalar|validar|restaurar" ;;
esac
