#!/usr/local/bin/php
<?php

/*
 * Copyright (C) 2026 github.com/mr-manuel
 * All rights reserved.
 *
 * License: BSD 2-Clause
 *
 * Backend helper of the DHCRelay Failover plugin, called by the daemon
 * (dhcrelayfailoverd.py) as root:
 *
 *   dhcrelayfailover.php info
 *       Print settings and the resolved state of every managed relay as
 *       JSON: interface, probe source/targets, CARP state, mode and
 *       whether relay and fallback server are enabled and running.
 *
 *   dhcrelayfailover.php apply <relay uuid>=relay|fallback ...
 *       Bring config and services into the requested mode per relay.
 *       Changed settings: the enabled flag of the relay; for Kea the
 *       enabled flag and the interface list, for Dnsmasq the enabled flag
 *       and "Interface [no DHCP]". The fallback server serves only the
 *       interfaces in fallback mode, because it cannot share an interface
 *       address with a running dhcrelay.
 *       Order: stop relays that go to fallback, save, reconfigure the
 *       DHCP servers, start relays that return.
 */

require_once 'script/load_phalcon.php';
require_once 'config.inc';
require_once 'util.inc';
require_once 'interfaces.inc';

use OPNsense\Core\Backend;
use OPNsense\Core\Config;

const DHCRF_FAMILIES = ['ipv4' => 'inet', 'ipv6' => 'inet6'];
const DHCRF_KEA_PID = [
    'ipv4' => '/var/run/kea/kea-dhcp4.kea-dhcp4.pid',
    'ipv6' => '/var/run/kea/kea-dhcp6.kea-dhcp6.pid',
];
const DHCRF_DNSMASQ_PID = '/var/run/dnsmasq.pid';

function dhcrf_relay_pidfile($uuid)
{
    return "/var/run/dhcrelay-{$uuid}.pid";
}

function dhcrf_kea_model($family)
{
    return $family == 'ipv4' ? new \OPNsense\Kea\KeaDhcpv4() : new \OPNsense\Kea\KeaDhcpv6();
}

function dhcrf_list($value)
{
    return array_values(array_filter(explode(',', (string)$value), 'strlen'));
}

/**
 * Relays managed by the plugin: relay uuid => [family, relay node, interface,
 * fallback, probe, monitor]. Disabled monitors and broken references are skipped.
 */
function dhcrf_managed($mdl, $relayMdl)
{
    $managed = [];
    foreach ($mdl->monitors->monitor->iterateItems() as $muuid => $monitor) {
        if ((string)$monitor->enabled != '1') {
            continue;
        }
        $uuid = (string)$monitor->relay;
        $relay = $uuid != '' ? $relayMdl->getNodeByReference("relays.{$uuid}") : null;
        if ($relay == null) {
            continue;
        }
        $family = \OPNsense\DHCRelayFailover\General::relayFamily($relayMdl, $relay);
        if ($family === null) {
            continue;
        }
        $managed[$uuid] = [
            'family' => $family,
            'relay' => $relay,
            'interface' => (string)$relay->interface,
            'fallback' => $mdl->fallbackFor($family),
            'probe' => $family == 'ipv4' ? (string)$monitor->probe : 'icmp',
            'description' => (string)$monitor->description,
        ];
    }
    return $managed;
}

/* first usable own address of a device (no CARP VIP, no link-local) */
function dhcrf_source_address($details, $family)
{
    foreach ($details[$family] ?? [] as $addr) {
        if (!empty($addr['vhid']) || !empty($addr['link-local']) || !empty($addr['deprecated'])) {
            continue;
        }
        if (!empty($addr['tentative']) || !empty($addr['detached'])) {
            continue;
        }
        return $addr;
    }
    return null;
}

/* network of an address with prefix length, e.g. 192.168.122.0/24 */
function dhcrf_network($address, $bits)
{
    if (strpos($address, ':') === false) {
        $mask = $bits == 0 ? 0 : (~0 << (32 - $bits)) & 0xffffffff;
        return long2ip(ip2long($address) & $mask) . "/{$bits}";
    }
    $bin = inet_pton($address);
    $out = '';
    for ($i = 0; $i < 16; $i++) {
        $keep = max(0, min(8, $bits - $i * 8));
        $out .= chr(ord($bin[$i]) & ((0xff << (8 - $keep)) & 0xff));
    }
    return inet_ntop($out) . "/{$bits}";
}

function dhcrf_carp_status($vipUuid, $ifdetails)
{
    $vip = (new \OPNsense\Interfaces\Vip())->vip->{$vipUuid} ?? null;
    if ($vip == null || (string)$vip->mode != 'carp') {
        return 'UNKNOWN';
    }
    $device = get_real_interface((string)$vip->interface);
    foreach ($ifdetails[$device]['carp'] ?? [] as $carp) {
        if ((string)$carp['vhid'] == (string)$vip->vhid) {
            return $carp['status'];
        }
    }
    return 'DISABLED';
}

/* address ranges the fallback server hands out on this interface */
function dhcrf_fallback_pools($family, $service, $interface, $source)
{
    $pools = [];
    if ($service == 'kea') {
        $kea = dhcrf_kea_model($family);
        $subnets = $family == 'ipv4' ? $kea->subnets->subnet4 : $kea->subnets->subnet6;
        foreach ($subnets->iterateItems() as $subnet) {
            if ($source != null && \OPNsense\Firewall\Util::isIPInCIDR($source, (string)$subnet->subnet)) {
                foreach (preg_split('/[\s,]+/', (string)$subnet->pools, -1, PREG_SPLIT_NO_EMPTY) as $pool) {
                    $pools[] = $pool;
                }
            }
        }
    } else {
        foreach ((new \OPNsense\Dnsmasq\Dnsmasq())->dhcp_ranges->iterateItems() as $range) {
            $rangeIf = (string)$range->interface;
            $rangeV6 = strpos((string)$range->start_addr, ':') !== false;
            if (($rangeIf == '' || $rangeIf == $interface) && $rangeV6 == ($family == 'ipv6')) {
                $pools[] = (string)$range->start_addr . '-' . (string)$range->end_addr;
            }
        }
    }
    return $pools;
}

/* is the fallback server set to serve this interface right now (config) */
function dhcrf_fallback_serves($family, $service, $interface)
{
    if ($service == 'kea') {
        $kea = dhcrf_kea_model($family);
        return (string)$kea->general->enabled == '1' &&
            in_array($interface, dhcrf_list($kea->general->interfaces));
    }
    $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();
    return (string)$dnsmasq->enable == '1' && !in_array($interface, dhcrf_list($dnsmasq->dhcp->no_interface));
}

function dhcrf_mail_settings($mdl)
{
    $cfg = Config::getInstance()->object();
    $fqdn = (string)$cfg->system->hostname . '.' . (string)$cfg->system->domain;
    $notify = (string)$mdl->general->notify;
    $mail = [
        'notify' => $notify,
        'hostname' => $fqdn,
        'to' => dhcrf_list($mdl->general->mail_to),
        'from' => (string)$mdl->general->mail_from,
    ];

    if ($notify == 'monit') {
        $monit = new \OPNsense\Monit\Monit();
        $servers = dhcrf_list($monit->general->mailserver);
        $port = (int)(string)$monit->general->port;
        $mail['host'] = $servers[0] ?? '';
        $mail['port'] = $port;
        $mail['username'] = (string)$monit->general->username;
        $mail['password'] = (string)$monit->general->password;
        $mail['verify'] = (string)$monit->general->sslverify != '0';
        /* monit "secure connection": implicit TLS on 465, STARTTLS otherwise */
        if ((string)$monit->general->ssl == '1') {
            $mail['encryption'] = $port == 465 ? 'ssl' : 'starttls';
        } else {
            $mail['encryption'] = 'none';
        }
        if (empty($mail['to'])) {
            foreach ($monit->alert->iterateItems() as $alert) {
                if ((string)$alert->enabled == '1' && (string)$alert->recipient != '') {
                    $mail['to'][] = (string)$alert->recipient;
                }
            }
        }
    } else {
        $mail['host'] = (string)$mdl->general->smtp_host;
        $mail['port'] = (int)(string)$mdl->general->smtp_port;
        $mail['username'] = (string)$mdl->general->smtp_username;
        $mail['password'] = (string)$mdl->general->smtp_password;
        $mail['encryption'] = (string)$mdl->general->smtp_encryption;
        $mail['verify'] = (string)$mdl->general->smtp_verify == '1';
    }

    if ($mail['from'] == '') {
        $mail['from'] = strpos($mail['username'], '@') !== false ? $mail['username'] : "dhcrelayfailover@{$fqdn}";
    }

    return $mail;
}

function dhcrf_info()
{
    $mdl = new \OPNsense\DHCRelayFailover\General();
    $relayMdl = new \OPNsense\DHCRelay\DHCRelay();
    $ifdetails = legacy_interfaces_details();

    $info = [
        'general' => [
            'enabled' => (string)$mdl->general->enabled == '1',
            'interval' => (int)(string)$mdl->general->interval,
            'failure_interval' => (int)(string)$mdl->general->failure_interval,
            'failure_threshold' => (int)(string)$mdl->general->failure_threshold,
            'failback_minutes' => (int)(string)$mdl->general->failback_minutes,
            'max_switches_per_hour' => (int)(string)$mdl->general->max_switches_per_hour,
            'flap_window_hours' => (int)(string)$mdl->general->flap_window_hours,
        ],
        'mail' => dhcrf_mail_settings($mdl),
        'channels' => [],
        'problems' => [],
    ];

    foreach ($mdl->monitors->monitor->iterateItems() as $monitor) {
        if ((string)$monitor->enabled == '1' && $relayMdl->getNodeByReference('relays.' . (string)$monitor->relay) == null) {
            $info['problems'][] = 'a monitored relay no longer exists';
        }
    }

    foreach (dhcrf_managed($mdl, $relayMdl) as $uuid => $m) {
        $family = $m['family'];
        $relay = $m['relay'];
        $ch = [
            'uuid' => $uuid,
            'family' => $family,
            'probe' => $m['probe'],
            'description' => $m['description'],
            'fallback' => $m['fallback'],
            'interface' => $m['interface'],
            'interface_descr' => (string)(Config::getInstance()->object()->interfaces->{$m['interface']}->descr ?? '') ?: strtoupper($m['interface']),
            'relay_enabled' => (string)$relay->enabled == '1',
            'relay_running' => isvalidpid(dhcrf_relay_pidfile($uuid)),
            'device' => get_real_interface($m['interface'], DHCRF_FAMILIES[$family]),
            'macaddr' => null,
            'source' => null,
            'subnet' => null,
            'targets' => [],
            'carp' => null,
            'problems' => [],
        ];

        $dev = $ifdetails[$ch['device']] ?? [];
        $ch['macaddr'] = $dev['macaddr'] ?? null;
        $addr = dhcrf_source_address($dev, $family);
        if ($addr != null) {
            $ch['source'] = $addr['ipaddr'];
            $ch['subnet'] = dhcrf_network($addr['ipaddr'], (int)$addr['subnetbits']);
        } else {
            $ch['problems'][] = "no {$family} address on {$m['interface']} ({$ch['device']})";
        }

        $dst = $relayMdl->getNodeByReference("destinations.{$relay->destination}");
        if ($dst != null) {
            $ch['destination'] = (string)$dst->name;
            $ch['targets'] = dhcrf_list($dst->server);
        }
        if ((string)$relay->carp_depend_on != '') {
            $ch['carp'] = dhcrf_carp_status((string)$relay->carp_depend_on, $ifdetails);
        }

        $ch['fallback_pools'] = dhcrf_fallback_pools($family, $m['fallback'], $m['interface'], $ch['source']);
        $ch['fallback_enabled'] = dhcrf_fallback_serves($family, $m['fallback'], $m['interface']);
        $ch['fallback_running'] = $ch['fallback_enabled'] &&
            isvalidpid($m['fallback'] == 'kea' ? DHCRF_KEA_PID[$family] : DHCRF_DNSMASQ_PID);

        if ($ch['relay_enabled']) {
            $ch['mode'] = 'relay';
        } elseif ($ch['fallback_enabled']) {
            $ch['mode'] = 'fallback';
        } else {
            $ch['mode'] = 'none';
        }

        $info['channels'][$uuid] = $ch;
    }

    return $info;
}

function dhcrf_apply($desired)
{
    $result = ['status' => 'ok', 'actions' => [], 'errors' => []];

    /* hold the config lock for the whole read-modify-write cycle */
    $cfg = Config::getInstance();
    $cfg->lock();

    try {
        $mdl = new \OPNsense\DHCRelayFailover\General();
        $relayMdl = new \OPNsense\DHCRelay\DHCRelay();
        $kea = ['ipv4' => dhcrf_kea_model('ipv4'), 'ipv6' => dhcrf_kea_model('ipv6')];
        $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();
        $managed = dhcrf_managed($mdl, $relayMdl);

        foreach (array_keys($desired) as $uuid) {
            if (!isset($managed[$uuid])) {
                $result['errors'][] = "relay {$uuid} is not managed, ignored";
                unset($desired[$uuid]);
            }
        }

        /* target mode per relay, and the interfaces each fallback server must serve */
        $relayStop = $relayStart = [];
        $relayChanged = false;
        $keaManaged = ['ipv4' => [], 'ipv6' => []];
        $keaFallback = ['ipv4' => [], 'ipv6' => []];
        $dnsManaged = [];
        $dnsFallback = [];

        foreach ($managed as $uuid => $m) {
            $node = $m['relay'];
            $cur = (string)$node->enabled == '1';
            $mode = $desired[$uuid] ?? ($cur ? 'relay' : 'fallback');
            $on = $mode == 'relay';
            if ($cur && !$on) {
                $node->enabled = '0';
                $relayStop[] = $uuid;
                $relayChanged = true;
            } elseif (!$cur && $on) {
                $node->enabled = '1';
                $relayStart[] = $uuid;
                $relayChanged = true;
            } elseif ($on && !isvalidpid(dhcrf_relay_pidfile($uuid))) {
                /* enabled but not running (e.g. killed by hand): start it again */
                $relayStart[] = $uuid;
            }

            if ($m['fallback'] == 'kea') {
                $keaManaged[$m['family']][] = $m['interface'];
                if (!$on) {
                    $keaFallback[$m['family']][] = $m['interface'];
                }
            } else {
                $dnsManaged[] = $m['interface'];
                if (!$on) {
                    $dnsFallback[] = $m['interface'];
                }
            }
        }

        /*
         * Kea: listen on <interfaces not managed by us> + <managed interfaces in
         * fallback>. When the plugin had to enable Kea, it remembers the
         * previous interface list and restores it (and disables Kea) once no
         * relay is in fallback any more.
         */
        $keaChanged = false;
        $ownChanged = false;
        $gen = $mdl->general;
        foreach (['ipv4' => '4', 'ipv6' => '6'] as $family => $v) {
            if (empty($keaManaged[$family])) {
                continue;
            }
            $k = $kea[$family];
            $byField = "kea{$v}_by_plugin";
            $savedField = "kea{$v}_saved_interfaces";
            $curIf = dhcrf_list($k->general->interfaces);
            $curEn = (string)$k->general->enabled == '1';
            $base = array_values(array_diff($curIf, $keaManaged[$family]));
            $newIf = $curIf;
            $newEn = $curEn;

            if (!empty($keaFallback[$family])) {
                if (!$curEn && (string)$gen->$byField != '1') {
                    $gen->$byField = '1';
                    $gen->$savedField = implode(',', $curIf);
                    $ownChanged = true;
                }
                $newIf = array_values(array_unique(array_merge($base, $keaFallback[$family])));
                $newEn = true;
            } elseif ((string)$gen->$byField == '1') {
                $newIf = dhcrf_list($gen->$savedField);
                $newEn = false;
                $gen->$byField = '0';
                $gen->$savedField = '';
                $ownChanged = true;
            } elseif ($curEn) {
                /* Kea serves other interfaces: keep it, but off the relayed ones */
                $newIf = $base;
            }

            sort($newIf);
            $sortedCur = $curIf;
            sort($sortedCur);
            if ($newIf !== $sortedCur || $newEn !== $curEn) {
                $k->general->interfaces = implode(',', $newIf);
                $k->general->enabled = $newEn ? '1' : '0';
                $keaChanged = true;
            }
        }

        /*
         * Dnsmasq: same idea through "Interface [no DHCP]": relayed interfaces
         * are listed there, interfaces in fallback are removed from it.
         */
        $dnsmasqChanged = false;
        $dnsmasqWanted = !empty($dnsFallback);
        if (!empty($dnsManaged)) {
            $curEn = (string)$dnsmasq->enable == '1';
            $curNo = dhcrf_list($dnsmasq->dhcp->no_interface);
            $newEn = $curEn;
            $newNo = $curNo;
            $relayed = array_values(array_diff($dnsManaged, $dnsFallback));

            if ($dnsmasqWanted) {
                if (!$curEn && (string)$gen->dnsmasq_by_plugin != '1') {
                    $gen->dnsmasq_by_plugin = '1';
                    $gen->dnsmasq_saved_no_interface = implode(',', $curNo);
                    $ownChanged = true;
                }
                $newNo = array_values(array_unique(array_merge(array_diff($curNo, $dnsFallback), $relayed)));
                $newEn = true;
            } elseif ((string)$gen->dnsmasq_by_plugin == '1') {
                $newNo = dhcrf_list($gen->dnsmasq_saved_no_interface);
                $newEn = false;
                $gen->dnsmasq_by_plugin = '0';
                $gen->dnsmasq_saved_no_interface = '';
                $ownChanged = true;
            } elseif ($curEn) {
                /* Dnsmasq runs anyway (e.g. as DNS): keep DHCP off the relayed interfaces */
                $newNo = array_values(array_unique(array_merge($curNo, $relayed)));
            }

            sort($newNo);
            $sortedCur = $curNo;
            sort($sortedCur);
            if ($newNo !== $sortedCur || $newEn !== $curEn) {
                $dnsmasq->dhcp->no_interface = implode(',', $newNo);
                $dnsmasq->enable = $newEn ? '1' : '0';
                $dnsmasqChanged = true;
            }
        }

        $changedModels = [];
        if ($relayChanged) {
            $changedModels[] = $relayMdl;
        }
        if ($keaChanged) {
            $changedModels[] = $kea['ipv4'];
            $changedModels[] = $kea['ipv6'];
        }
        if ($dnsmasqChanged) {
            $changedModels[] = $dnsmasq;
        }

        /* validate the foreign models before touching any running service */
        foreach ($changedModels as $m) {
            foreach ($m->performValidation() as $msg) {
                $result['errors'][] = get_class($m) . ': ' . $msg->getField() . ': ' . $msg->getMessage();
            }
        }
        if (!empty($result['errors']) && !empty($changedModels)) {
            $result['status'] = 'failed';
            $cfg->unlock();
            return $result;
        }

        /* 1. stop relays that go to fallback, their interface address must be free for Kea */
        foreach ($relayStop as $uuid) {
            killbypid(dhcrf_relay_pidfile($uuid));
            $result['actions'][] = "stopped relay on {$managed[$uuid]['interface']}";
        }

        /* 2. persist (survives reboots and reconfigures) */
        if ($ownChanged) {
            /* own bookkeeping fields only, no cross-model validation needed */
            $changedModels[] = $mdl;
        }
        if (!empty($changedModels)) {
            foreach ($changedModels as $m) {
                $m->serializeToConfig(false, true);
            }
            $cfg->save();
            $result['actions'][] = 'saved configuration';
        }
    } catch (\Exception $e) {
        $cfg->unlock();
        $result['status'] = 'failed';
        $result['errors'][] = $e->getMessage();
        return $result;
    }
    $cfg->unlock();

    $backend = new Backend();

    /* 3. reconfigure the fallback DHCP servers */
    if ($keaChanged) {
        $backend->configdRun('template reload OPNsense/Kea');
        $k4 = dhcrf_kea_model('ipv4');
        $k6 = dhcrf_kea_model('ipv6');
        if ($k4->isEnabled() || $k6->isEnabled()) {
            /* rc.d/kea runs setup.sh -> pluginctl -c kea_sync -> generateConfig() */
            $backend->configdRun('kea restart');
            $result['actions'][] = 'restarted kea on ' . implode(',', array_merge(
                dhcrf_list($k4->general->interfaces),
                dhcrf_list($k6->general->interfaces)
            ));
        } else {
            /* kea_enable is NO now, so a plain "stop" would be refused */
            mwexecf('/usr/local/etc/rc.d/kea onestop');
            $result['actions'][] = 'stopped kea';
        }
    }
    if ($dnsmasqChanged) {
        if ((string)(new \OPNsense\Dnsmasq\Dnsmasq())->enable == '1') {
            $backend->configdRun('dnsmasq restart');
            $result['actions'][] = 'restarted dnsmasq, no DHCP on ' .
                implode(',', dhcrf_list((new \OPNsense\Dnsmasq\Dnsmasq())->dhcp->no_interface));
        } else {
            killbypid('/var/run/dnsmasq_dhcpd.pid');
            $backend->configdRun('template reload OPNsense/Dnsmasq');
            mwexecf('/usr/local/etc/rc.d/dnsmasq onestop');
            $result['actions'][] = 'stopped dnsmasq';
        }
    }
    if ($keaChanged || $dnsmasqChanged) {
        /* automatic DHCP server rules follow the enabled flag and interfaces */
        $backend->configdRun('filter reload skip_alias');
        $result['actions'][] = 'reloaded filter';
    }

    /* 4. start relays last, after the local servers released the interface */
    foreach ($relayStart as $uuid) {
        mwexecf('/usr/local/sbin/pluginctl -s dhcrelay start %s', [$uuid]);
        $result['actions'][] = "started relay on {$managed[$uuid]['interface']}";
    }

    return $result;
}

$cmd = $argv[1] ?? '';

if ($cmd == 'info') {
    $info = dhcrf_info();
    /* credentials only via "mail", so they never end up in logs or the GUI */
    $info['mail']['has_password'] = ($info['mail']['password'] ?? '') !== '';
    unset($info['mail']['password']);
    echo json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
} elseif ($cmd == 'mail') {
    echo json_encode(dhcrf_info()['mail'], JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
} elseif ($cmd == 'apply') {
    $desired = [];
    foreach (array_slice($argv, 2) as $arg) {
        $parts = explode('=', $arg, 2);
        if (
            count($parts) != 2 || !preg_match('/^[0-9a-f-]{36}$/', $parts[0]) ||
            !in_array($parts[1], ['relay', 'fallback'])
        ) {
            fwrite(STDERR, "invalid argument: {$arg}\n");
            exit(2);
        }
        $desired[$parts[0]] = $parts[1];
    }
    $result = dhcrf_apply($desired);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit($result['status'] == 'ok' ? 0 : 1);
}

fwrite(STDERR, "usage: dhcrelayfailover.php info | mail | apply <relay uuid>=relay|fallback ...\n");
exit(2);
