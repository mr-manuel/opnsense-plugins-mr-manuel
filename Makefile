# OPNsense plugins by github.com/mr-manuel
#
# Uses OPNsense's official plugin build framework, vendored in Mk/, Scripts/
# and Templates/ (from github.com/opnsense/plugins, BSD-2-Clause, Copyright
# (c) Franco Fichtner). Every plugin lives in its own category/name/
# directory with its own Makefile, which holds the plugin's version.
#
# Usage (run on a FreeBSD/OPNsense host with the pkg tools available):
#   make list                  List all plugin directories
#   make package               Build every plugin into ./work/pkg/*.pkg
#   make clean                 Remove all work/ directories
#
# A single plugin is built from its own directory, e.g.:
#   make -C net-mgmt/arp-ndp-logging package

PLUGIN_DIRS!=	ls -d */*/Makefile 2> /dev/null | sed 's,/Makefile$$,,'
PKGDIR?=	${.CURDIR}/work/pkg

all: list

list:
.for DIR in ${PLUGIN_DIRS}
	@echo ${DIR}
.endfor

package:
	@rm -rf ${PKGDIR}
	@mkdir -p ${PKGDIR}
.for DIR in ${PLUGIN_DIRS}
	@${MAKE} -C ${.CURDIR}/${DIR} PKGDIR=${PKGDIR} package
.endfor

clean:
.for DIR in ${PLUGIN_DIRS}
	@rm -rf ${.CURDIR}/${DIR}/work
.endfor
	@rm -rf ${.CURDIR}/work

.PHONY: all list package clean
