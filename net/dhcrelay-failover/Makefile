PLUGIN_NAME=		dhcrelay-failover
PLUGIN_VERSION=		0.0.1
PLUGIN_COMMENT=		Automatic failover between DHCP relay and a local DHCP server
PLUGIN_MAINTAINER=	github.com/mr-manuel
PLUGIN_WWW=		https://github.com/mr-manuel/opnsense-plugins-mr-manuel
PLUGIN_LICENSE=		BSD2CLAUSE

# No PLUGIN_DEPENDS: DHCRelay, Kea and Dnsmasq are part of the OPNsense
# core package (verified on 26.7), there is no os-dhcrelay package to depend on.

# Plugin ships only PHP/Python/shell, no compiled binaries.
PLUGIN_NO_ABI=		yes

.include "../../Mk/plugins.mk"
