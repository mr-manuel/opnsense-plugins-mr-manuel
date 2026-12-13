PLUGIN_NAME=		arp-ndp-logging
PLUGIN_VERSION=		0.1.0
PLUGIN_COMMENT=		ARP/NDP change logging (arpwatch alternative)
PLUGIN_MAINTAINER=	github.com/mr-manuel
PLUGIN_WWW=		https://github.com/mr-manuel/opnsense-plugins-mr-manuel
PLUGIN_LICENSE=		BSD2CLAUSE

# Plugin ships only PHP/Python/shell, no compiled binaries, so it isn't tied
# to the FreeBSD ABI of whichever release built it (e.g. the CI VM's 14.2
# vs. a firewall running a FreeBSD 15-based OPNsense) -- tag it ABI-agnostic
# so it installs across FreeBSD majors instead of pkg rejecting it as a
# mismatch.
PLUGIN_NO_ABI=		yes

.include "../../Mk/plugins.mk"
