#!/bin/sh
# Builds all plugins and signs the pkg repository. Runs inside the FreeBSD VM
# of .github/workflows/build.yml (needs bmake and pkg from FreeBSD base).
# Signing is skipped when PKG_REPO_PRIVATE_KEY is empty.

set -e

git config --global --add safe.directory "${GITHUB_WORKSPACE}"
cd "${GITHUB_WORKSPACE}"
freebsd-version
make list
make package
ls -la work/pkg

if [ -n "${PKG_REPO_PRIVATE_KEY}" ]; then
  echo "${PKG_REPO_PRIVATE_KEY}" > /tmp/repo.key
  chmod 600 /tmp/repo.key
  openssl rsa -in /tmp/repo.key -pubout -out work/pkg/mr-manuel.pub
  pkg repo work/pkg /tmp/repo.key
  rm -f /tmp/repo.key
  cp repo-conf/mr-manuel.conf work/pkg/mr-manuel.conf
else
  echo "PKG_REPO_PRIVATE_KEY not set, skipping repo signing (fine for a smoke test)"
fi
