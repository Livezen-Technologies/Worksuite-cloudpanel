# Signed agent releases

DEVOPS phase 1c, owner decision D11. Until now `agent.update` could not work: the agent refuses an update that is
not signed with an ed25519 key compiled into it (or set as `update_public_key` in `/etc/dockermgr/agent.json`). No
key existed, `release.json` carried no signature, and every rollout replaced the binary over SSH.

This page is the owner's procedure. **The private key is created and kept on the owner's machine. It never goes to
the panel host, a server, a repository or a chat.** Nothing here has been run on production.

## 1. Create the key (once, on your own machine)

```sh
cd agent
mkdir -p ~/secure/wscp-release-key && chmod 700 ~/secure/wscp-release-key
go run ./cmd/release-sign keygen -dir ~/secure/wscp-release-key
```

This writes `release-ed25519.key` (private, mode 0600) and `release-ed25519.pub` (public) and prints the public key.
It refuses to overwrite an existing key. Back the private key up offline (an encrypted USB key or your password
manager's secure file). Losing it means building and rolling out a new key by SSH again; leaking it means anybody
who can serve a binary to the agents can replace them.

## 2. Build with the public key compiled in

The agent's version: the Makefile defaults to the panel's `VERSION`. Pass an explicit version that is **newer than
every agent in the fleet**. frontdoor-01 reports 1.49.1 and node-05 1.37.0 (built from older panel versions), so a
build called 1.3.0 would look older to the panel's "agent outdated" check. Use the panel version (1.59.0 for this
release) unless you decide otherwise.

```sh
make test
make VERSION=1.59.0 UPDATE_PUBLIC_KEY="$(cat ~/secure/wscp-release-key/release-ed25519.pub)" all
```

## 3. Sign the binaries

```sh
go run ./cmd/release-sign sign -key ~/secure/wscp-release-key/release-ed25519.key -version 1.59.0 \
  -base https://panel.livezentech.com/agent/v1/download -dir dist
go run ./cmd/release-sign verify -pub "$(cat ~/secure/wscp-release-key/release-ed25519.pub)" -dir dist
```

`dist/release.json` now holds the version, each binary's URL, sha256 and ed25519 signature, and the key id.
Sign after the last build: a rebuilt binary no longer matches.

## 4. Publish on the panel

Copy `dist/` (binaries and `release.json`, never the key) to the panel host, then:

```sh
# once: the public key, so the panel checks what it publishes (.env, then config:cache)
AGENT_UPDATE_PUBLIC_KEY=<contents of release-ed25519.pub>

sudo php artisan agent:publish --from /path/to/dist
```

`agent:publish` checks every signature and sha256 before it copies anything, and keeps the previous binary as
`*.previous`. It refuses binaries without a `release.json` unless `--allow-unsigned` is passed (the old way).
Set `AGENT_LATEST_VERSION` to the same version.

## 5. The one-time bootstrap

Agents already in the fleet were built without a key, so they still refuse signed updates. Two ways to give them
the key, both done once per server by whoever holds SSH access:

- **Install the signed build by SSH one last time** (the method in the fleet notes: download, check the sha256,
  keep `dockermgr-agent.pre-<version>`, `install -m 0755`, `systemctl restart dockermgr-agent`). That build has the key
  compiled in; from then on Servers → Update agent works.
- Or add `"update_public_key": "<public key>"` to `/etc/dockermgr/agent.json` and restart the agent; the next
  update then arrives through the panel.

Replacing the agent never touches containers. Do the empty nodes first and the ingress (panel-01) and the front
doors last.

## 6. Every later release

Build with the same `UPDATE_PUBLIC_KEY`, sign, verify, `agent:publish`, then Servers → Update agent (one server or
all). An agent refuses any binary whose signature does not verify, and keeps `<binary>.old` for `agent rollback`.

## What 1c adds to the agent

- The heartbeat reports each container's restart count, last exit code, whether it was OOM-killed, and when it
  started and stopped (null from older agents, never read as zero).
- `host.disk_usage`: the largest directories under a fixed list of roots (`/var/backups`, `/var/lib/docker`,
  `/var/log`, `/opt`, `/srv`, `/var/www`, `/home`, `/tmp`), sizes only, one filesystem, no symlinks, bounded in time
  and entries.
- `app.probe`: a probe from a catalogue compiled into the agent (`worksuite.migrate_pending`,
  `worksuite.enterprise_status`, `php.version`), run with a fixed argv as a fixed non-root user. The payload names a
  container and a probe and nothing else; any other field is refused.

Both are read only. The DevOps MCP tools `server.disk_usage` and `app.migrations` use them; an older agent answers
that it does not know the command, and the tool says so.
