# DHCRelay Failover for OPNsense

Branch firewalls often relay DHCP to a central server (e.g. a Windows DHCP
server that registers clients in AD DNS). If the tunnel to the central
site goes down, clients stop getting leases. This plugin watches the
central server and, while it is unreachable, stops the relay and starts a
local DHCP server on the same interface. Once the central server has been
reachable for a configurable time, it switches back.

`Services` -> `DHCRelay Failover` -> `Configuration` (log: `Log File` in the same menu)

Read the [setup guide](#setup-guide) before enabling the plugin: the
central server, the relay and the local fallback server need some
preparation.


## How it works

- Add the relays to watch under *Monitored relays* (IPv4 and IPv6 relays,
  each with its own probe type). Each relay is a separate channel:
  interface and destination come from the relay, and relays may point to
  different DHCP servers.
- A daemon (`/usr/local/etc/rc.d/dhcrelayfailover`) probes the destination
  of every relay every *Check interval* seconds, from that relay's
  interface address. Relays with the same destination and probe type are
  checked only once per round (from the first of them, shown as "checked
  via ..."); the return route of the other subnets is then not tested.
- After *Failure threshold* failed checks in a row (checked every *Check
  interval after a failure* seconds once the first one failed) that relay
  switches to **fallback**, the others are not touched:
  1. stop the relay process,
  2. disable the relay and save the configuration,
  3. let the fallback server serve the interfaces of all relays in
     fallback: Kea gets them in its *Interfaces* list, Dnsmasq gets them
     removed from *Interface [no DHCP]*; enable it if needed and restart it,
  4. reload the firewall rules (the automatic DHCP server rules).
- In fallback mode the probe keeps running. When every check succeeded for
  *Fail-back after* minutes, the relay switches back in reverse order: Kea
  stops listening on that interface, the relay is enabled and started. When
  no relay is in fallback any more, Kea is disabled again and gets back the
  interface list it had before.
- Changed settings: the *enabled* flag of each monitored relay; of Kea the
  *enabled* flag and *Interfaces*; of Dnsmasq the *enabled* flag and
  *Interface [no DHCP]*. A DHCP server cannot run on an interface while the
  relay runs there (both need the DHCP port on the interface address,
  verified on 26.7), but on *different* interfaces they run side by side.
  When the plugin had to enable Kea or Dnsmasq, it restores the previous
  values once no relay is in fallback any more. Everything is stored in
  `config.xml`, so a reboot or any reconfigure keeps the current state.
- To take a relay out of service, disable its entry under *Monitored
  relays* first; otherwise the plugin brings DHCP back on that interface.
- Flap protection: after *Max. automatic switches* within the configured
  number of hours, the relays stay in fallback until the window has
  passed. Manual switches do not count.
- Every check failure and every switch is logged to syslog
  (`Services` -> `DHCRelay Failover` -> `Log File`). Switches can also be sent
  by mail (Monit mail server settings or a custom SMTP server). The SMTP
  server certificate is verified; for a self-signed certificate uncheck
  *Verify certificate* (custom SMTP) or Monit's *SSL verify*.
- CARP: if the relay has *CARP depend on* set, the plugin only acts while
  that VIP is MASTER. On a BACKUP node it returns to relay mode.
- The status view shows per relay the mode, last check, last switch and
  reason. The buttons in each row (*Force relay*, *Force local DHCP*,
  *Automatic*) set a manual override for that relay only, which stays until
  *Automatic* is clicked.


## Networks and address ranges

The status view shows per relay:

- the network of the relay interface (e.g. `10.20.30.0/24`),
- the central server and, once the DHCPINFORM probe got an answer, the
  options it hands out for this subnet (mask, router, DNS, domain),
- the pool of the fallback server for this interface (Kea subnet pools or
  Dnsmasq ranges).

The address range (scope) of the central server cannot be shown: DHCP has
no message that returns a server's pool, the relay only forwards packets,
and DHCPINFORM returns options, not the range. Reading it would need the
DHCP server's management interface (e.g. PowerShell `Get-DhcpServerv4Scope`
on Windows), which this plugin does not use.


## Probes

| Probe | What it proves |
| --- | --- |
| ICMP echo | The server and the path to it are up. Sent from the relay interface address, so it uses the same return route as relayed DHCP traffic. 3 pings, success if one answers. |
| DHCPINFORM (IPv4 only) | The DHCP service itself answers. A unicast DHCPINFORM is sent from `<interface address>:68` to the server; any reply with the right transaction id counts. The server has to answer INFORMs for that subnet (it needs a scope for it). Click *Run checks now* to verify before you rely on it. If the probe cannot bind port 68, that check falls back to ICMP and logs a warning, so a local problem never causes a failover. |

All servers of the relay destination are probed, the check succeeds if
any of them answers.


## Setup guide

Example used below (replace with your own values): branch LAN
`10.20.30.0/24`, firewall LAN address `.250`, gateway `.254`, central DHCP
server `10.0.0.10` behind a site-to-site VPN, central scope `.100`-`.159`,
fallback pool `.160`-`.199`.
Requires OPNsense 26.7 (DHCRelay, Kea and Dnsmasq are part of the core).

### 1. Central DHCP server

1. Create a scope for every relayed branch subnet, e.g. `10.20.30.0/24`
   with the range `.100`-`.159`, router `.254`, your DNS servers and domain.
   The relay puts the firewall's interface address (`.250`) into the
   request; the server picks the scope by it.
2. Keep the fallback pool of the firewall **outside** this range (here
   `.160`-`.199`), and outside fixed addresses (switches/APs etc.).
3. Allow UDP 67 between the server and the firewall's interface address
   (`10.20.30.250`) on the central firewall and the server's own
   firewall. For the ICMP probe also allow ICMP echo from that address.
4. The central site needs a route back to the branch subnet through the
   tunnel (e.g. on WireGuard: the branch subnet in the peer's *Allowed
   IPs*; on IPsec: in the phase 2 networks).
5. For the DHCPINFORM probe the server must answer DHCPINFORM for that
   subnet. It does when a scope for the subnet exists, but test it with
   *Run checks now* (step 4) before you rely on it.

### 2. DHCP relay on the branch firewall

`Services` -> `DHCRelay` -> `Configuration`:

1. *Destinations*: add one, e.g. name `central`, server `10.0.0.10`.
   Several servers per destination are possible, the check then succeeds
   if any of them answers. Relays may use different destinations.
2. *Relays*: add one per interface: *Enabled*, *Interface* `LAN`,
   *Destination* `central`. With CARP, set *Depend on (CARP)* to the VIP of
   the interface; the plugin then acts only on the MASTER.
3. Apply, and check that clients get leases from the central scope.

### 3. Local fallback server

Prepare it once; it stays inactive until a failover. Use **Kea** unless
you have a reason for Dnsmasq.

**Kea** (`Services` -> `Kea DHCP` -> `Kea DHCPv4`, IPv6: `Kea DHCPv6`):

1. *Settings*: leave *Enabled* **off** and *Manual config* off. Leave the
   relayed interfaces out of *Interfaces*. (If Kea already serves other,
   non-relayed interfaces and is enabled, that is fine: the plugin only
   adds and removes the relayed ones.) Keep *Firewall rules* on.
2. *Subnets*: add one per relayed interface: *Subnet* `10.20.30.0/24`,
   *Pools* `10.20.30.160-10.20.30.199`, *Valid lifetime* `3600`
   (short leases, so clients return to the central server soon after
   fail-back), *Routers (gateway)* `10.20.30.254`, *DNS servers* and
   *NTP servers* = the firewall, *Domain name*. Reservations are not needed.
3. Save; there is nothing to start.

**Dnsmasq** (`Services` -> `Dnsmasq DNS & DHCP`), alternative:

1. *General*: enable **Strict interface binding**. Without it Dnsmasq takes
   the DHCP port on all addresses and cannot start while any relay runs.
   *Interface*: empty (all) or including the relayed interfaces.
2. If Dnsmasq is enabled anyway (on 26.7 it is by default, as DNS server on
   port 53053): put the relayed interfaces into *Interface [no DHCP]*. If it
   is disabled, leave it disabled; the plugin enables it on failover.
3. *DHCP ranges*: one per relayed interface, *Start address* `.160`,
   *End address* `.199`, *Lease time* `3600`. *DHCP options*: router,
   DNS if the defaults do not fit.
4. Not possible: an interface with relays for IPv4 and IPv6 where Dnsmasq
   has ranges for both families (Dnsmasq switches DHCP per interface).

### 4. The plugin

`Services` -> `DHCRelay Failover` -> `Configuration`:

1. *Monitored relays*: add every relay to watch, with probe *ICMP* first.
2. *General*: *Enable*; the defaults (check every 60 s, 60 s after a
   failure, 3 failures, fail-back after 15 min, at most 4 automatic
   switches within 1 hour) suit most sites. *Fallback DHCP server*: Kea.
   *Notifications*: optional mail.
3. *Save*. The page refuses to save while the fallback server is not
   prepared for a relayed interface, and says what is missing.
4. *Run checks now*: every relay must answer. To use DHCPINFORM, edit the
   relay, set the probe and run the checks again: you need a `DHCPACK`.
5. Test once with *Force local DHCP* in the row of the relay, renew a
   client (address from `.160`-`.199`), then *Force relay* and
   *Automatic*. See the test plan below.

Notes:

- During a failover, clients that renew get an address from the fallback
  pool and no DNS registration on the central server. After fail-back
  they move back when their 1 h lease runs out or on the next renew.
- To take a relay out of service, disable its entry under *Monitored
  relays* first, otherwise the plugin brings DHCP back on that interface.
- High availability: settings are not synchronised by this plugin. An
  XMLRPC sync of Kea/DHCRelay/Dnsmasq while a relay is in fallback copies
  that state to the other node.


## Build and install

Released versions come from the signed `mr-manuel` repository (see the
[main README](../../README.md#install)) and install from `System` ->
`Firmware` -> `Plugins` as `os-dhcrelay-failover`.

Building a package needs FreeBSD/OPNsense with the build tools:

```
git clone https://github.com/mr-manuel/opnsense-plugins-mr-manuel.git
cd opnsense-plugins-mr-manuel
make -C net/dhcrelay-failover package
# -> net/dhcrelay-failover/work/pkg/os-dhcrelay-failover-<version>.pkg
```

Install a self-built package on a firewall (it is then not registered as a
GUI plugin, see below):

```
pkg add ./os-dhcrelay-failover-0.1.0.pkg
/usr/local/opnsense/scripts/firmware/register.php install os-dhcrelay-failover
```

Without the `register.php` step the plugin shows up as "misconfigured"
under `System` -> `Firmware` -> `Plugins`.


## Test plan (first site)

Do this on one branch first, during a quiet time. Have console or out-of-band
access, the tunnel will be down.

1. Preparation
   - Kea DHCPv4 configured on the LAN (pool outside the central scope,
     1 h leases), disabled. DHCRelay relay on LAN to the central server,
     enabled and working.
   - Install the plugin. `Services` -> `DHCRelay Failover` -> `Configuration`:
     enable, add the relay(s) under *Monitored relays* with probe *ICMP*,
     fallback *Kea DHCPv4*,
     defaults for the timers. Save; there must be no validation errors.
   - Click *Run checks now*: ICMP must succeed. Edit the relay, set the
     probe to *DHCPINFORM* and click again: you need a `DHCPACK` from the
     central server. If not, keep ICMP for that relay.
2. Manual switch
   - *Force local DHCP* in the row of the relay. Status: mode `fallback`, relay
     `disabled, stopped`, Kea `enabled, running`. On a test client
     `ipconfig /release` + `/renew`: it gets an address from the fallback
     pool.
   - *Force relay*, then *Automatic*. Relay `enabled, running`, Kea stopped.
     The client renews into the central scope after release/renew.
3. Real outage
   - Stop the VPN tunnel to the central site (e.g. disable the WireGuard
     peer or the IPsec connection and apply).
   - Within about `interval + (threshold - 1) x failure interval` (default
     about 3 min) the log shows the failed checks and the switch to fallback;
     the status shows `fallback`. Mail arrives if configured.
   - Client release/renew: address from the fallback pool, router and DNS
     = the firewall.
4. Fail-back
   - Start the tunnel again. After the fail-back time (default 15 min) the
     log shows `now in relay mode`.
   - Client release/renew (or wait for the 1 h lease to expire): address
     from the central scope; the A/PTR record appears on the central DNS.
5. Reboot in fallback (optional): force fallback, reboot, check that only
   Kea runs after the boot; then *Force relay* and *Automatic*.

Expect a DHCP gap of a few seconds during each switch.


## Files

| Path | Purpose |
| --- | --- |
| `/usr/local/opnsense/scripts/dhcrelayfailover/dhcrelayfailoverd.py` | daemon and CLI (`--state`, `--force <relay uuid> relay|fallback|auto`, `--probe`, `--test-mail`) |
| `/usr/local/opnsense/scripts/dhcrelayfailover/dhcrelayfailover.php` | backend: `info` (resolved state as JSON), `apply <relay uuid>=relay|fallback` (does the switch) |
| `/var/db/dhcrelayfailover/state.json` | runtime state (counters, last switch, override) |
| `/var/log/dhcrelayfailover/` | log files |
