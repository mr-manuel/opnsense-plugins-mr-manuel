# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [0.0.1] - unreleased

### Added

- First version: automatic failover from DHCRelay relays to a local Kea
  or Dnsmasq server and back. Every relay is checked and switched on its
  own with its own probe type; relays may point to different servers,
  relays with the same server are checked once per round. The fallback
  server serves only the interfaces in fallback.
- ICMP and DHCPINFORM probes, separate check interval after a failure,
  failure threshold, fail-back stable time and flap protection.
- Status view with force relay / force fallback / automatic buttons per
  relay and a "Run checks now" button.
- Link to the README on the page, and a notice on first use until it is
  confirmed as read.
- Syslog log file and optional mail via the Monit mail server settings or
  a custom SMTP server, with certificate verification (can be disabled
  for self-signed certificates).
- Network overview: interface network, options of the central server
  (from the DHCPINFORM answer) and the fallback pool.
