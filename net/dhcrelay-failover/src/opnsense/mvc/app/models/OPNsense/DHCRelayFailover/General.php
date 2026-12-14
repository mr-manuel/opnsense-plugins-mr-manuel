<?php

/*
 * Copyright (C) 2026 github.com/mr-manuel
 * All rights reserved.
 *
 * License: BSD 2-Clause
 */

namespace OPNsense\DHCRelayFailover;

use OPNsense\Base\BaseModel;
use OPNsense\Base\Messages\Message;
use OPNsense\Core\Config;
use OPNsense\Firewall\Util;

class General extends BaseModel
{
    /**
     * address family of a relay, taken from its destination servers
     * @return string|null ipv4, ipv6 or null without destination
     */
    public static function relayFamily($relayMdl, $relay)
    {
        $dst = $relayMdl->getNodeByReference('destinations.' . (string)$relay->destination);
        if ($dst == null) {
            return null;
        }
        return strpos((string)$dst->server, ':') !== false ? 'ipv6' : 'ipv4';
    }

    /**
     * fallback service of an address family: kea or dnsmasq
     */
    public function fallbackFor($family)
    {
        return (string)($family == 'ipv4' ? $this->general->fallback4 : $this->general->fallback6);
    }

    /**
     * static address of an interface from config.xml, null for dynamic ones
     */
    private static function interfaceAddress($interface, $family)
    {
        $if = Config::getInstance()->object()->interfaces->$interface ?? null;
        if ($if == null) {
            return null;
        }
        $addr = (string)($family == 'ipv4' ? $if->ipaddr : $if->ipaddrv6);
        if (filter_var($addr, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        return $addr;
    }

    private static function listOf($value)
    {
        return array_values(array_filter(explode(',', (string)$value), 'strlen'));
    }

    /**
     * Cross-model checks: every monitored relay needs a matching probe and
     * the fallback server must be prepared for its interface.
     * {@inheritdoc}
     */
    public function performValidation($validateFullModel = false)
    {
        $messages = parent::performValidation($validateFullModel);

        if ((string)$this->general->enabled == '1') {
            $notify = (string)$this->general->notify;
            if ($notify == 'custom' && (string)$this->general->smtp_host == '') {
                $messages->appendMessage(new Message(gettext('An SMTP server is required.'), 'general.smtp_host'));
            }
            if ($notify == 'custom' && (string)$this->general->mail_to == '') {
                $messages->appendMessage(new Message(gettext('At least one recipient is required.'), 'general.mail_to'));
            }
        }

        $relayMdl = new \OPNsense\DHCRelay\DHCRelay();
        $kea = ['ipv4' => new \OPNsense\Kea\KeaDhcpv4(), 'ipv6' => new \OPNsense\Kea\KeaDhcpv6()];
        $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();

        /* family per relayed interface, to detect Dnsmasq serving both families */
        $relayedFamilies = [];
        foreach ($relayMdl->relays->iterateItems() as $relay) {
            $fam = self::relayFamily($relayMdl, $relay);
            if ($fam !== null) {
                $relayedFamilies[(string)$relay->interface][$fam] = true;
            }
        }

        $reported = [];
        foreach ($this->monitors->monitor->iterateItems() as $uuid => $monitor) {
            $key = "monitors.monitor.{$uuid}";
            $relay = (string)$monitor->relay != '' ? $relayMdl->getNodeByReference('relays.' . (string)$monitor->relay) : null;
            if ($relay == null) {
                if ((string)$monitor->relay != '') {
                    $messages->appendMessage(new Message(gettext('The selected relay no longer exists.'), "{$key}.relay"));
                }
                continue;
            }
            $family = self::relayFamily($relayMdl, $relay);
            $interface = (string)$relay->interface;
            if ($family === null) {
                $messages->appendMessage(new Message(gettext('This relay has no destination.'), "{$key}.relay"));
                continue;
            }
            if ((string)$monitor->probe == 'dhcp' && $family != 'ipv4') {
                $messages->appendMessage(new Message(
                    gettext('The DHCPINFORM probe is only available for IPv4 relays.'),
                    "{$key}.probe"
                ));
            }
            if ((string)$monitor->enabled != '1') {
                continue;
            }

            $label = $family == 'ipv4' ? 'IPv4' : 'IPv6';
            $fbField = $family == 'ipv4' ? 'general.fallback4' : 'general.fallback6';
            $relayActive = (string)$relay->enabled == '1';

            if ($this->fallbackFor($family) == 'kea') {
                $k = $kea[$family];
                $subnets = $family == 'ipv4' ? $k->subnets->subnet4 : $k->subnets->subnet6;
                if ((string)$k->general->manual_config == '1' && empty($reported["manual{$family}"])) {
                    $reported["manual{$family}"] = true;
                    $messages->appendMessage(new Message(
                        gettext('Kea uses a manual configuration file. The plugin cannot manage its interfaces then.'),
                        $fbField
                    ));
                }
                $addr = self::interfaceAddress($interface, $family);
                if ($addr !== null) {
                    $hasPool = false;
                    foreach ($subnets->iterateItems() as $subnet) {
                        if (Util::isIPInCIDR($addr, (string)$subnet->subnet) && trim((string)$subnet->pools) != '') {
                            $hasPool = true;
                        }
                    }
                    if (!$hasPool) {
                        $messages->appendMessage(new Message(sprintf(
                            gettext('Kea has no %s subnet with a pool for interface "%s" (%s). Add one first; Kea itself can stay disabled.'),
                            $label,
                            $interface,
                            $addr
                        ), "{$key}.relay"));
                    }
                }
                $byPlugin = (string)($family == 'ipv4' ? $this->general->kea4_by_plugin : $this->general->kea6_by_plugin);
                if (
                    $relayActive && (string)$k->general->enabled == '1' && $byPlugin != '1' &&
                    in_array($interface, self::listOf($k->general->interfaces))
                ) {
                    $messages->appendMessage(new Message(sprintf(
                        gettext('Kea is enabled on "%s" while the relay is active there. Remove the interface from Kea, the plugin adds it on failover.'),
                        $interface
                    ), "{$key}.relay"));
                }
            } else {
                if ((string)$dnsmasq->strictbind != '1' && empty($reported['strictbind'])) {
                    $reported['strictbind'] = true;
                    $messages->appendMessage(new Message(
                        gettext('Enable "Strict interface binding" in Dnsmasq. Without it Dnsmasq takes the DHCP port on all addresses and cannot run next to a relay.'),
                        $fbField
                    ));
                }
                $listen = self::listOf($dnsmasq->interface);
                if (!empty($listen) && !in_array($interface, $listen)) {
                    $messages->appendMessage(new Message(sprintf(
                        gettext('Dnsmasq does not listen on interface "%s". Add it to the Dnsmasq interfaces.'),
                        $interface
                    ), "{$key}.relay"));
                }
                $hasRange = false;
                $otherRange = false;
                foreach ($dnsmasq->dhcp_ranges->iterateItems() as $range) {
                    $rangeIf = (string)$range->interface;
                    $rangeFam = strpos((string)$range->start_addr, ':') !== false ? 'ipv6' : 'ipv4';
                    if ($rangeIf == '' || $rangeIf == $interface) {
                        if ($rangeFam == $family) {
                            $hasRange = true;
                        } else {
                            $otherRange = true;
                        }
                    }
                }
                if (!$hasRange) {
                    $messages->appendMessage(new Message(sprintf(
                        gettext('Dnsmasq has no %s DHCP range on interface "%s". Add one first.'),
                        $label,
                        $interface
                    ), "{$key}.relay"));
                }
                $otherFamily = $family == 'ipv4' ? 'ipv6' : 'ipv4';
                if ($otherRange && !empty($relayedFamilies[$interface][$otherFamily])) {
                    $messages->appendMessage(new Message(sprintf(
                        gettext('Interface "%s" also has a relay for the other address family and Dnsmasq a range for it. Dnsmasq can only be switched per interface, not per family; use Kea or remove that range.'),
                        $interface
                    ), "{$key}.relay"));
                }
                if (
                    $relayActive && (string)$dnsmasq->enable == '1' &&
                    (string)$this->general->dnsmasq_by_plugin != '1' &&
                    !in_array($interface, self::listOf($dnsmasq->dhcp->no_interface))
                ) {
                    $messages->appendMessage(new Message(sprintf(
                        gettext('Dnsmasq serves DHCP on "%s" while the relay is active there. Add the interface to "Interface [no DHCP]" in Dnsmasq; the plugin removes it on failover.'),
                        $interface
                    ), "{$key}.relay"));
                }
            }
        }

        return $messages;
    }
}
