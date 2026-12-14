#!/usr/local/bin/python3

"""
Copyright (C) 2026 github.com/mr-manuel
All rights reserved.

License: BSD 2-Clause

DHCRelay Failover daemon.

Probes the central DHCP server behind a DHCP relay and switches between
"relay" (normal) and "fallback" (local Kea/Dnsmasq) per address family.
All config/service changes are done by dhcrelayfailover.php (apply), this
script only decides when.

CLI (used by configd):
  --state             print runtime state + resolved config as JSON
  --force UUID MODE   override of one relay: relay | fallback | auto
  --probe             run every enabled probe once and print the result
  --test-mail         send a test mail with the current settings
"""

import argparse
import json
import os
import random
import re
import smtplib
import socket
import ssl
import struct
import subprocess
import sys
import syslog
import time
from email.message import EmailMessage
from email.utils import formatdate, make_msgid

HELPER = "/usr/local/opnsense/scripts/dhcrelayfailover/dhcrelayfailover.php"
STATE_DIR = "/var/db/dhcrelayfailover"
STATE_FILE = os.path.join(STATE_DIR, "state.json")
CONTROL_FILE = os.path.join(STATE_DIR, "control.json")
FAMILIES = ("ipv4", "ipv6")
MODES = ("relay", "fallback")
FALLBACK_NAMES = {
    ("ipv4", "kea"): "Kea DHCPv4",
    ("ipv6", "kea"): "Kea DHCPv6",
    ("ipv4", "dnsmasq"): "Dnsmasq",
    ("ipv6", "dnsmasq"): "Dnsmasq",
}

running = True


def log(prio, msg):
    syslog.syslog(prio, msg)


def now():
    return int(time.time())


def fmt_ts(ts):
    if not ts:
        return "-"
    return time.strftime("%Y-%m-%d %H:%M:%S", time.localtime(ts))


# ---------------------------------------------------------------- helper ---

def run_helper(*args, timeout=180, secret=False):
    """
    secret=True: the output contains credentials, so it is never copied
    into the error message (which ends up in syslog and the GUI).
    """
    proc = subprocess.run(
        ["/usr/local/bin/php", HELPER] + list(args),
        capture_output=True, text=True, timeout=timeout,
    )
    try:
        data = json.loads(proc.stdout)
    except ValueError:
        detail = "output withheld" if secret else (proc.stderr or proc.stdout).strip()[:500]
        raise RuntimeError("helper %s failed (rc=%d): %s" % (args[0], proc.returncode, detail))
    return data


def get_info():
    return run_helper("info", timeout=60)


# ----------------------------------------------------------------- state ---

def default_state():
    return {"overrides": {}, "switches": [], "channels": {}, "problems": []}


def default_channel():
    return {
        "mode": None,
        "fails": 0,
        "ok_since": None,
        "last_check": None,
        "last_result": None,
        "last_detail": "",
        "next_check": 0,
        "last_switch": None,
        "last_switch_reason": "",
        "last_error": "",
        "status": "",
        "central_info": None,
    }


def load_json(path, default):
    try:
        with open(path) as f:
            return json.load(f)
    except (OSError, ValueError):
        return default


def save_json(path, data):
    os.makedirs(STATE_DIR, mode=0o750, exist_ok=True)
    tmp = path + ".tmp"
    with open(tmp, "w") as f:
        json.dump(data, f, indent=2)
    os.replace(tmp, path)


def load_state():
    state = load_json(STATE_FILE, default_state())
    for key, val in default_state().items():
        state.setdefault(key, val)
    for cs in state["channels"].values():
        for key, val in default_channel().items():
            cs.setdefault(key, val)
    return state


def channel_state(state, uuid):
    cs = state["channels"].setdefault(uuid, default_channel())
    for key, val in default_channel().items():
        cs.setdefault(key, val)
    return cs


# ---------------------------------------------------------------- probes ---

def probe_icmp(family, source, target):
    cmd = ["/sbin/ping"]
    if family == "ipv6":
        cmd.append("-6")
    cmd += ["-c", "3", "-i", "0.5", "-q"]
    if source:
        cmd += ["-S", source]
    cmd.append(target)
    try:
        proc = subprocess.run(cmd, capture_output=True, text=True, timeout=6)
    except subprocess.TimeoutExpired:
        return False, "ping %s: timeout" % target
    if proc.returncode == 0:
        return True, "ping %s: ok" % target
    return False, "ping %s: no reply" % target


def build_dhcpinform(xid, ciaddr, mac):
    chaddr = bytes.fromhex(mac.replace(":", "")) if mac else b"\x00" * 6
    pkt = struct.pack(
        "!BBBBIHH4s4s4s4s16s64s128s",
        1, 1, 6, 0, xid, 0, 0,
        socket.inet_aton(ciaddr), b"\x00" * 4, b"\x00" * 4, b"\x00" * 4,
        chaddr.ljust(16, b"\x00"), b"\x00" * 64, b"\x00" * 128,
    )
    pkt += b"\x63\x82\x53\x63"                      # magic cookie
    pkt += b"\x35\x01\x08"                          # 53: DHCPINFORM
    pkt += b"\x3d\x07\x01" + chaddr                 # 61: client id
    pkt += b"\x37\x03\x01\x03\x06"                  # 55: mask, router, dns
    pkt += b"\xff"
    return pkt


def parse_dhcp_reply(data, xid):
    """
    Parse a reply matching xid. Returns (message type, options dict) or
    None. Options: what the central server hands out for this subnet.
    """
    if len(data) < 240 or data[0] != 2:
        return None
    if struct.unpack("!I", data[4:8])[0] != xid or data[236:240] != b"\x63\x82\x53\x63":
        return None
    mtype = 0
    opts = {}
    i = 240
    while i < len(data):
        code = data[i]
        if code == 255:
            break
        if code == 0:
            i += 1
            continue
        if i + 1 >= len(data):
            break
        length = data[i + 1]
        if i + 2 + length > len(data):
            break  # truncated option: ignore the rest
        val = data[i + 2:i + 2 + length]
        try:
            if code == 53 and length >= 1:
                mtype = val[0]
            elif code in (1, 54) and length == 4:
                opts["subnet_mask" if code == 1 else "server_id"] = socket.inet_ntoa(val)
            elif code in (3, 6, 42) and length >= 4 and length % 4 == 0:
                name = {3: "routers", 6: "dns_servers", 42: "ntp_servers"}[code]
                opts[name] = [socket.inet_ntoa(val[j:j + 4]) for j in range(0, length, 4)]
            elif code == 15:
                domain = val.decode("ascii", "replace").rstrip("\x00")
                if re.fullmatch(r"[A-Za-z0-9.-]{1,253}", domain):
                    opts["domain"] = domain
        except (IndexError, OSError, ValueError):
            pass  # malformed option, the reply itself still counts
        i += 2 + length
    return mtype, opts


def probe_dhcp(source, mac, target, timeout=3.0):
    """
    Unicast DHCPINFORM from <LAN address>:68 to the server. Any reply with
    our xid (normally DHCPACK) proves the DHCP service itself answers. The
    reply goes to ciaddr:68, so it uses the same return path through the
    tunnel as relayed traffic (giaddr = LAN address).
    Returns (ok, detail, local_error, options).
    """
    xid = random.getrandbits(32)
    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    try:
        sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        if hasattr(socket, "SO_REUSEPORT"):
            sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEPORT, 1)
        sock.bind((source, 68))
        sock.settimeout(0.5)
    except OSError as exc:
        # only a failed bind is a local problem (e.g. port 68 in use)
        sock.close()
        return False, "dhcp %s: local error: %s" % (target, exc), True, None
    try:
        sock.sendto(build_dhcpinform(xid, source, mac), (target, 67))
    except OSError as exc:
        # host/net unreachable or down: the server is not reachable
        sock.close()
        return False, "dhcp %s: %s" % (target, exc.strerror or exc), False, None
    deadline = time.monotonic() + timeout
    try:
        while time.monotonic() < deadline:
            try:
                data, peer = sock.recvfrom(2048)
            except socket.timeout:
                continue
            reply = parse_dhcp_reply(data, xid)
            if reply is not None:
                mtype, opts = reply
                names = {5: "DHCPACK", 6: "DHCPNAK"}
                return (True, "dhcp %s: %s from %s" % (target, names.get(mtype, "type %s" % mtype), peer[0]),
                        False, opts)
    finally:
        sock.close()
    return False, "dhcp %s: no answer within %ss" % (target, int(timeout)), False, None


def run_probe(family, ch):
    """Probe all targets, success if any answers. Returns (ok, detail, options)."""
    details = []
    for target in ch["targets"]:
        opts = None
        if family == "ipv4" and ch["probe"] == "dhcp":
            ok, detail, local_error, opts = probe_dhcp(ch["source"], ch["macaddr"], target)
            if local_error:
                # never fail over because of a local problem: use ping instead
                log(syslog.LOG_WARNING, "%s; falling back to ICMP for this check" % detail)
                ok, detail = probe_icmp(family, ch["source"], target)
                detail += " (dhcp probe unavailable)"
        else:
            ok, detail = probe_icmp(family, ch["source"], target)
        details.append(detail)
        if ok:
            return True, "; ".join(details), opts
    if not ch["targets"]:
        return False, "no probe target", None
    return False, "; ".join(details), None


def probe_key(ch):
    return (ch["family"], ch["probe"], tuple(sorted(ch["targets"])))


def probe_shared(ch, cache):
    """
    Relays with the same destination and probe type share one check per
    round: the first one probes from its own interface address, the
    others reuse the result.
    """
    key = probe_key(ch)
    if key in cache:
        ok, detail, opts, first = cache[key]
        return ok, "%s (checked via %s)" % (detail, first), opts
    ok, detail, opts = run_probe(ch["family"], ch)
    cache[key] = (ok, detail, opts, ch["interface"])
    return ok, detail, opts


# ------------------------------------------------------------------ mail ---

def send_mail(mail, subject, body):
    if mail.get("notify", "none") == "none":
        return False, "notifications disabled"
    if not mail.get("host") or not mail.get("to"):
        return False, "mail server or recipient missing"
    msg = EmailMessage()
    msg["Subject"] = subject
    msg["From"] = mail["from"]
    msg["To"] = ", ".join(mail["to"])
    msg["Date"] = formatdate(localtime=True)
    msg["Message-ID"] = make_msgid(domain=mail["hostname"])
    msg.set_content(body)
    port = int(mail.get("port") or 25)
    # always verify the server certificate, unless explicitly disabled
    # (Monit "SSL verify" off); smtplib does not verify by default
    ctx = ssl.create_default_context()
    for cafile in ("/usr/local/etc/ssl/cert.pem", "/etc/ssl/cert.pem"):
        if os.path.exists(cafile):
            ctx.load_verify_locations(cafile)
            break
    if not mail.get("verify", True):
        ctx.check_hostname = False
        ctx.verify_mode = ssl.CERT_NONE
    password = ""
    if mail.get("username") and mail.get("has_password"):
        try:
            password = run_helper("mail", timeout=60, secret=True).get("password", "")
        except Exception as exc:
            return False, "cannot read the mail password: %s" % exc
    try:
        if mail.get("encryption") == "ssl":
            server = smtplib.SMTP_SSL(mail["host"], port, timeout=15, context=ctx)
        else:
            server = smtplib.SMTP(mail["host"], port, timeout=15)
            if mail.get("encryption") == "starttls":
                # raises SMTPNotSupportedError if not offered: no login then
                server.starttls(context=ctx)
        if mail.get("username"):
            server.login(mail["username"], password)
        server.send_message(msg)
        server.quit()
    except (OSError, smtplib.SMTPException) as exc:
        return False, str(exc)
    return True, "sent to %s" % ", ".join(mail["to"])


def notify(info, subject, body):
    mail = info.get("mail", {})
    if mail.get("notify", "none") == "none":
        return
    ok, detail = send_mail(mail, "[%s] %s" % (mail.get("hostname", ""), subject), body)
    if not ok:
        log(syslog.LOG_ERR, "notification mail failed: %s" % detail)


# --------------------------------------------------------------- control ---

def channel_label(ch):
    return "%s (%s, %s)" % (ch.get("interface_descr") or ch.get("interface"), ch.get("interface"), ch.get("family"))


def mode_label(ch, mode):
    if mode == "fallback":
        return "fallback (%s)" % FALLBACK_NAMES.get((ch.get("family"), ch.get("fallback")), ch.get("fallback"))
    return mode or "none"


def decide(ch, cs, gen, override, flap_blocked, t):
    """Return (wanted_mode, reason) or (None, None) to keep the current mode."""
    if override in MODES:
        if cs["mode"] != override:
            return override, "forced to %s in the GUI" % override
        return None, None

    if ch.get("carp") not in (None, "MASTER"):
        # CARP backup: the relay is not running here, never start a DHCP
        # server on the backup node. Hand back if we were in fallback.
        if cs["mode"] == "fallback":
            return "relay", "CARP state %s, returning to relay mode" % ch["carp"]
        return None, None

    if cs["mode"] == "relay" and cs["fails"] >= gen["failure_threshold"]:
        return "fallback", "%d consecutive failed checks (%s)" % (cs["fails"], cs["last_detail"])

    if cs["mode"] == "fallback" and cs["ok_since"]:
        stable = t - cs["ok_since"]
        if stable >= gen["failback_minutes"] * 60:
            if flap_blocked:
                return None, None
            return "relay", "central DHCP server reachable for %d min" % (stable // 60)

    return None, None


def apply_modes(wanted):
    args = ["%s=%s" % (uuid, mode) for uuid, mode in sorted(wanted.items())]
    return run_helper("apply", *args)


def daemon():
    global running
    syslog.openlog("dhcrelayfailover", syslog.LOG_PID, syslog.LOG_DAEMON)
    log(syslog.LOG_NOTICE, "daemon started")

    import signal

    def stop(signum, frame):
        global running
        running = False

    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGINT, stop)

    state = load_state()
    control_mtime = None
    apply_retry_at = 0
    flap_logged = False
    first = True

    while running:
        t = now()
        try:
            info = get_info()
        except Exception as exc:  # noqa: BLE001 - keep the daemon alive
            log(syslog.LOG_ERR, "cannot read configuration: %s" % exc)
            time.sleep(30)
            continue

        gen = info["general"]

        try:
            mtime = os.stat(CONTROL_FILE).st_mtime
        except OSError:
            mtime = None
        if mtime != control_mtime:
            control_mtime = mtime
            ctl = load_json(CONTROL_FILE, {})
            for uuid, new in ctl.get("overrides", {}).items():
                old = state["overrides"].get(uuid, "auto")
                if new != old and new in ("auto",) + MODES:
                    label = channel_label(info["channels"][uuid]) if uuid in info["channels"] else uuid
                    log(syslog.LOG_NOTICE, "%s: override changed from %s to %s" % (label, old, new))
                    if new == "auto":
                        state["overrides"].pop(uuid, None)
                    else:
                        state["overrides"][uuid] = new
                    apply_retry_at = 0

        window = max(1, gen.get("flap_window_hours", 1)) * 3600
        state["switches"] = [s for s in state["switches"] if s > t - window]
        max_sw = gen["max_switches_per_hour"]
        flap_blocked = max_sw > 0 and len(state["switches"]) >= max_sw

        wanted = {}
        reasons = {}
        problems = info.get("problems", [])
        if problems != state.get("problems"):
            for problem in problems:
                log(syslog.LOG_WARNING, "configuration problem: %s" % problem)
            state["problems"] = problems
        for uuid in list(state["channels"]):
            if uuid not in info["channels"]:
                del state["channels"][uuid]
                state["overrides"].pop(uuid, None)
        probe_cache = {}
        for uuid, ch in info["channels"].items():
            cs = channel_state(state, uuid)

            # the configuration is the truth for the current mode
            if cs["mode"] is not None and cs["mode"] != ch["mode"] and not first:
                log(syslog.LOG_WARNING, "%s: mode changed outside of the daemon (%s -> %s)" % (
                    channel_label(ch), cs["mode"], ch["mode"]))
            cs["mode"] = ch["mode"]
            cs["status"] = "ok" if not ch["problems"] else "warning: " + ", ".join(ch["problems"])

            passive = ch.get("carp") not in (None, "MASTER")
            if not passive and t >= cs["next_check"]:
                ok, detail, opts = probe_shared(ch, probe_cache)
                if opts:
                    opts["time"] = t
                    cs["central_info"] = opts
                cs["last_check"] = t
                cs["last_result"] = ok
                cs["last_detail"] = detail
                if ok:
                    if cs["fails"]:
                        log(syslog.LOG_NOTICE, "%s: central server reachable again (%s)" % (channel_label(ch), detail))
                    cs["fails"] = 0
                    cs["ok_since"] = cs["ok_since"] or t
                else:
                    cs["fails"] += 1
                    cs["ok_since"] = None
                    if cs["mode"] == "relay":
                        log(syslog.LOG_WARNING, "%s: check failed %d/%d: %s" % (
                            channel_label(ch), cs["fails"], gen["failure_threshold"], detail))
                    else:
                        log(syslog.LOG_INFO, "%s: check failed, staying in %s mode: %s" % (
                            channel_label(ch), cs["mode"], detail))
                fast = cs["mode"] == "relay" and cs["fails"] > 0
                cs["next_check"] = t + (gen["failure_interval"] if fast else gen["interval"])
            elif passive:
                cs["status"] = "passive (CARP %s)" % ch["carp"]

            if ch["mode"] == "none":
                # neither relay nor fallback serves the interface: bring DHCP back
                target = state["overrides"].get(uuid, "relay")
                wanted[uuid], reasons[uuid] = target, "neither relay nor fallback server active"
                continue

            mode, reason = decide(ch, cs, gen, state["overrides"].get(uuid, "auto"), flap_blocked, t)
            if mode:
                wanted[uuid], reasons[uuid] = mode, reason

        if flap_blocked and any(cs["mode"] == "fallback" for cs in state["channels"].values()):
            if not flap_logged:
                log(syslog.LOG_WARNING, "flap protection: %d switches in the last %d h, staying in fallback" % (
                    len(state["switches"]), window // 3600))
                flap_logged = True
        else:
            flap_logged = False

        if wanted and t >= apply_retry_at:
            desc = ", ".join("%s -> %s (%s)" % (channel_label(info["channels"][u]),
                                                mode_label(info["channels"][u], m), reasons[u])
                             for u, m in sorted(wanted.items()))
            log(syslog.LOG_NOTICE, "switching: %s" % desc)
            try:
                result = apply_modes(wanted)
            except Exception as exc:  # noqa: BLE001
                result = {"status": "failed", "errors": [str(exc)], "actions": []}
            for action in result.get("actions", []):
                log(syslog.LOG_INFO, "action: %s" % action)
            after = None
            if result.get("status") == "ok":
                try:
                    after = get_info()
                except Exception as exc:  # noqa: BLE001
                    result = {"status": "failed", "errors": ["switched, but cannot read state: %s" % exc]}
            if after is not None:
                for uuid, mode in wanted.items():
                    cs = channel_state(state, uuid)
                    ch = after["channels"].get(uuid)
                    if ch is None:
                        continue
                    cs["mode"] = ch["mode"]
                    cs["last_switch"] = now()
                    cs["last_switch_reason"] = reasons[uuid]
                    cs["last_error"] = ""
                    cs["fails"] = 0
                    cs["ok_since"] = None
                    cs["next_check"] = now() + gen["interval"]
                    running_ok = ch["fallback_running"] if mode == "fallback" else ch["relay_running"]
                    msg = "%s: now in %s mode, reason: %s%s" % (
                        channel_label(ch), mode_label(ch, mode), reasons[uuid],
                        "" if running_ok else " - WARNING: service is not running")
                    log(syslog.LOG_NOTICE if running_ok else syslog.LOG_ERR, msg)
                    notify(after, "DHCP relay failover: %s %s" % (ch.get("interface_descr"), mode),
                           msg + "\n\nTime: %s\n" % fmt_ts(now()))
                if any(u not in state["overrides"] for u in wanted):
                    # manual switches do not count for the flap protection
                    state["switches"].append(now())
                apply_retry_at = 0
            else:
                err = "; ".join(result.get("errors", [])) or "unknown error"
                log(syslog.LOG_ERR, "switch failed: %s" % err)
                for uuid in wanted:
                    channel_state(state, uuid)["last_error"] = "%s: %s" % (fmt_ts(now()), err)
                notify(info, "DHCP relay failover: switch FAILED", "Wanted: %s\nError: %s\n" % (desc, err))
                apply_retry_at = now() + 60

        first = False
        state["updated"] = now()
        try:
            save_json(STATE_FILE, state)
        except OSError as exc:
            log(syslog.LOG_ERR, "cannot write state: %s" % exc)

        # sleep until the next check is due or the GUI changed the override
        wake = min([state["channels"][u]["next_check"] for u in info["channels"]] or [now() + 30])
        wake = min(wake, now() + 30)
        while running and now() < wake:
            time.sleep(1)
            try:
                if os.stat(CONTROL_FILE).st_mtime != control_mtime:
                    break
            except OSError:
                if control_mtime is not None:
                    break

    log(syslog.LOG_NOTICE, "daemon stopped")


# ------------------------------------------------------------------- cli ---

def daemon_running():
    try:
        with open("/var/run/dhcrelayfailover.pid") as f:
            os.kill(int(f.read().strip()), 0)
        return True
    except (OSError, ValueError):
        return False


def cli_state():
    state = load_state()
    try:
        info = get_info()
    except Exception as exc:  # noqa: BLE001
        print(json.dumps({"error": str(exc)}))
        return 1
    info.pop("mail", None)
    out = {"daemon_running": daemon_running(),
           "switches_in_window": len([s for s in state["switches"]
                                      if s > now() - max(1, info["general"].get("flap_window_hours", 1)) * 3600]),
           "updated": state.get("updated"), "general": info["general"],
           "problems": info.get("problems", []), "channels": []}
    for uuid, ch in info["channels"].items():
        merged = dict(ch)
        merged.update({k: v for k, v in state["channels"].get(uuid, default_channel()).items() if k != "mode"})
        merged["override"] = state["overrides"].get(uuid, "auto")
        out["channels"].append(merged)
    out["channels"].sort(key=lambda c: (c["family"], c["interface"]))
    print(json.dumps(out))
    return 0


def cli_force(uuid, mode):
    if mode not in ("auto",) + MODES or not re.fullmatch(r"[0-9a-f-]{36}", uuid):
        print(json.dumps({"status": "failed", "message": "invalid relay or mode"}))
        return 0
    ctl = load_json(CONTROL_FILE, {})
    ctl.setdefault("overrides", {})[uuid] = mode
    ctl["time"] = now()
    save_json(CONTROL_FILE, ctl)
    syslog.openlog("dhcrelayfailover", syslog.LOG_PID, syslog.LOG_DAEMON)
    log(syslog.LOG_NOTICE, "override %s requested for relay %s" % (mode, uuid))
    msg = "override set to %s" % mode
    if not daemon_running():
        msg += ", but the daemon is not running (enable the plugin)"
    print(json.dumps({"status": "ok", "message": msg}))
    return 0


def cli_probe():
    info = get_info()
    out = {}
    cache = {}
    for ch in info["channels"].values():
        t0 = time.monotonic()
        ok, detail, opts = probe_shared(ch, cache)
        out["%s (%s)" % (ch["interface"], ch["family"])] = {
            "ok": ok, "detail": detail, "central_options": opts, "source": ch["source"],
            "duration_ms": int((time.monotonic() - t0) * 1000)}
    if info.get("problems"):
        out["problems"] = info["problems"]
    print(json.dumps(out))
    return 0


def cli_test_mail():
    info = get_info()
    mail = info["mail"]
    if mail.get("notify", "none") == "none":
        print(json.dumps({"status": "failed", "message": "notifications are disabled (save the settings first)"}))
        return 0
    ok, detail = send_mail(mail, "[%s] DHCP failover test mail" % mail["hostname"],
                           "This is a test mail of the DHCRelay Failover plugin on %s.\n" % mail["hostname"])
    print(json.dumps({"status": "ok" if ok else "failed", "message": detail}))
    return 0


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--state", action="store_true")
    parser.add_argument("--force", nargs=2, metavar=("UUID", "MODE"))
    parser.add_argument("--probe", action="store_true")
    parser.add_argument("--test-mail", action="store_true")
    args = parser.parse_args()
    if args.state:
        return cli_state()
    if args.force:
        return cli_force(*args.force)
    if args.probe:
        return cli_probe()
    if args.test_mail:
        return cli_test_mail()
    daemon()
    return 0


if __name__ == "__main__":
    sys.exit(main())
