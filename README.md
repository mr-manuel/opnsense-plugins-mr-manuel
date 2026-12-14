# OPNsense plugins by mr-manuel

Third-party plugins for [OPNsense](https://opnsense.org/), published as one signed
`pkg` repository. Once the repository is added, all plugins show up under
`System` -> `Firmware` -> `Plugins` and can be installed, upgraded and removed from
the GUI like any built-in plugin.


## Disclaimer

I wrote these plugins for myself. I'm not responsible, if you damage something using them.


## Supporting/Sponsoring this project

You like the project and you want to support me?

[<img src="https://github.md0.eu/uploads/donate-button.svg" height="50">](https://www.paypal.com/donate/?hosted_button_id=3NEVZBDM5KABW)


## Plugins

| Plugin | Package | Description |
| --- | --- | --- |
| [ARP/NDP Logging](net-mgmt/arp-ndp-logging/README.md) | `os-arp-ndp-logging` | arpwatch alternative: logs new devices and MAC/IP/hostname/interface changes, with mail/webhook notifications |
| [DHCRelay Failover](net/dhcrelay-failover/README.md) | `os-dhcrelay-failover` | switches from a DHCP relay to a local Kea/Dnsmasq server while the central DHCP server is unreachable, and back |


## Install

One-time setup, done once via SSH/console on each firewall:

```
fetch -o /usr/local/etc/pkg/repos/mr-manuel.conf https://mr-manuel.github.io/opnsense-plugins-mr-manuel/mr-manuel.conf
fetch -o /usr/local/etc/pkg/repos/mr-manuel.pub https://mr-manuel.github.io/opnsense-plugins-mr-manuel/mr-manuel.pub
pkg update
```

To remove the repository again, delete both files. Already installed plugins stay
installed, but no longer receive updates.

### Migrating from the old ARP/NDP Logging repository

Firewalls that added the old `mr-manuel_arp-ndp-logging` repository are switched
over automatically by the last release published there: it installs the two files
above and removes the old `mr-manuel_arp-ndp-logging.conf`/`.pub`. Firewalls that
skipped that release can switch by hand:

```
rm /usr/local/etc/pkg/repos/mr-manuel_arp-ndp-logging.conf /usr/local/etc/pkg/repos/mr-manuel_arp-ndp-logging.pub
```

followed by the install commands above.


## Repository layout

Same layout as the official [opnsense/plugins](https://github.com/opnsense/plugins)
repository, whose build framework is vendored in `Mk/`, `Scripts/` and `Templates/`:

```
Makefile                      builds all plugins into ./work/pkg
Mk/ Scripts/ Templates/       shared OPNsense plugin build framework
<category>/<name>/            one directory per plugin
  Makefile                    PLUGIN_NAME, PLUGIN_VERSION, ...
  pkg-descr
  src/                        files installed below /usr/local
repo-conf/mr-manuel.conf      pkg repository config for the firewalls
```

Building needs FreeBSD (bmake, pkg):

```
make list                                   list all plugins
make package                                build all plugins into ./work/pkg
make -C net-mgmt/arp-ndp-logging package    build one plugin
```


## Releasing

Every plugin has its version in its own `Makefile` (`PLUGIN_VERSION`, optionally
`PLUGIN_REVISION`). To release a plugin:

1. Bump the version in `<category>/<name>/Makefile` and update its `CHANGELOG.md`.
2. Commit and push to `master`.
3. Push a tag `<PLUGIN_NAME>-<version>`, e.g. `arp-ndp-logging-0.1.0`
   (`<version>_<revision>` if `PLUGIN_REVISION` is set).

The [build workflow](.github/workflows/build.yml) checks that the tag matches the
`Makefile`, then builds **all** plugins, signs the repository and publishes it to
GitHub Pages. All plugins are always rebuilt because each deploy replaces the whole
repository; unchanged plugins keep their version, so firewalls do not reinstall them.

A publish without a new version (e.g. after changing the repository config) can be
started with "Run workflow" and the "Publish" option.

The signing key is stored in the `PKG_REPO_PRIVATE_KEY` repository secret.
