package executor

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"os"
	"os/user"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"
)

// SSH access events (docs/ssh-access/PLAN.md §11). Every event the agent sees
// is written twice:
//
//   - to a date-named JSON Lines file, /var/log/work-suite/ssh/YYYY-MM-DD.jsonl
//     (UTC date; directory 0750, files 0640, root:adm, or root-only when the adm
//     group does not exist). Date-named files are the rotation; files older than
//     SSHLogRetentionDays are removed by the agent itself, so no logrotate rule
//     is needed;
//   - to an outbox that the next heartbeat ships to the panel (ssh_events),
//     where it lands in the append-only timeline and the hash-chained audit log.
//     A privileged user on the server may alter the local file; the panel copy
//     is the protected one.
//
// Lines carry identifiers, profiles, results and fingerprints only: never a
// password, private key, token, certificate body or the revocation list.

// SSHLogDirDefault is where the date-named SSH access logs live.
const SSHLogDirDefault = "/var/log/work-suite/ssh"

// SSHLogRetentionDays is how long the node keeps its own SSH log files.
const SSHLogRetentionDays = 180

const sshOutboxMax = 8 << 20 // stop queueing for the panel past 8 MB; the local file keeps everything

var sshLogMu sync.Mutex

var sshLastPrune time.Time

var reSSHLogName = regexp.MustCompile(`^(\d{4}-\d{2}-\d{2})\.jsonl$`)

func (e *Executor) sshLogDir() string {
	if e.SSHLogDir != "" {
		return e.SSHLogDir
	}
	return SSHLogDirDefault
}

func newEventID(t time.Time) string {
	b := make([]byte, 6)
	_, _ = rand.Read(b)
	return strconv.FormatInt(t.UnixNano(), 10) + "-" + hex.EncodeToString(b)
}

// sshLogOwnership applies root:adm when the agent runs as root; tests and
// non-root runs keep the default owner.
func sshLogOwnership(path string, dir bool) {
	if os.Geteuid() != 0 {
		return
	}
	g, err := user.LookupGroup("adm")
	if err != nil {
		if dir {
			_ = os.Chmod(path, 0o700)
		} else {
			_ = os.Chmod(path, 0o600)
		}
		return
	}
	if gid, err := strconv.Atoi(g.Gid); err == nil {
		_ = os.Chown(path, 0, gid)
	}
}

// sshLog writes one event. Empty values are dropped; id, ts and hostname are added.
func (e *Executor) sshLog(ev map[string]any) {
	now := e.now().UTC()
	line := map[string]any{}
	for k, v := range ev {
		if s, ok := v.(string); ok && s == "" {
			continue
		}
		if v == nil {
			continue
		}
		line[k] = v
	}
	line["id"] = newEventID(now)
	line["ts"] = now.Format(time.RFC3339Nano)
	if h, err := os.Hostname(); err == nil {
		line["hostname"] = h
	}
	b, err := json.Marshal(line)
	if err != nil {
		return
	}
	b = append(b, '\n')

	sshLogMu.Lock()
	defer sshLogMu.Unlock()
	dir := e.sshLogDir()
	if err := os.MkdirAll(dir, 0o750); err == nil {
		_ = os.Chmod(dir, 0o750)
		sshLogOwnership(dir, true)
		path := filepath.Join(dir, now.Format("2006-01-02")+".jsonl")
		_, statErr := os.Stat(path)
		if f, err := os.OpenFile(path, os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o640); err == nil {
			_, _ = f.Write(b)
			f.Close()
			if statErr != nil {
				_ = os.Chmod(path, 0o640)
				sshLogOwnership(path, false)
			}
		} else {
			e.logf("ssh log %s: %v", path, err)
		}
	} else {
		e.logf("ssh log dir %s: %v", dir, err)
	}
	if e.StateDir == "" {
		return
	}
	_ = os.MkdirAll(e.sshStateDir(), 0o700)
	outbox := filepath.Join(e.sshStateDir(), "outbox.jsonl")
	if fi, err := os.Stat(outbox); err == nil && fi.Size() > sshOutboxMax {
		return
	}
	if f, err := os.OpenFile(outbox, os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o600); err == nil {
		_, _ = f.Write(b)
		f.Close()
	}
}

// SshOutbox returns up to 500 events not yet accepted by the panel and a
// function that drops exactly those once the heartbeat succeeded.
func (e *Executor) SshOutbox() ([]map[string]any, func()) {
	sshLogMu.Lock()
	defer sshLogMu.Unlock()
	path := filepath.Join(e.sshStateDir(), "outbox.jsonl")
	b, err := os.ReadFile(path)
	if err != nil || len(b) == 0 {
		return nil, func() {}
	}
	lines := strings.Split(strings.TrimSpace(string(b)), "\n")
	sent := min(500, len(lines))
	out := make([]map[string]any, 0, sent)
	for _, l := range lines[:sent] {
		var m map[string]any
		if json.Unmarshal([]byte(l), &m) == nil {
			out = append(out, m)
		}
	}
	return out, func() {
		sshLogMu.Lock()
		defer sshLogMu.Unlock()
		cur, err := os.ReadFile(path)
		if err != nil {
			return
		}
		rest := strings.Split(strings.TrimSpace(string(cur)), "\n")
		if len(rest) <= sent {
			_ = os.Remove(path)
			return
		}
		_ = os.WriteFile(path, []byte(strings.Join(rest[sent:], "\n")+"\n"), 0o600)
	}
}

// pruneSSHLogs removes date-named files past the retention, at most hourly.
func (e *Executor) pruneSSHLogs(now time.Time) {
	sshLogMu.Lock()
	defer sshLogMu.Unlock()
	if !sshLastPrune.IsZero() && now.Sub(sshLastPrune) < time.Hour {
		return
	}
	sshLastPrune = now
	entries, err := os.ReadDir(e.sshLogDir())
	if err != nil {
		return
	}
	cutoff := now.UTC().AddDate(0, 0, -SSHLogRetentionDays).Format("2006-01-02")
	for _, en := range entries {
		m := reSSHLogName.FindStringSubmatch(en.Name())
		if m == nil || en.IsDir() {
			continue
		}
		if m[1] < cutoff {
			_ = os.Remove(filepath.Join(e.sshLogDir(), en.Name()))
		}
	}
}

// ------------------------------------------------------------------ sshd sign-ins

var (
	reSSHAccepted = regexp.MustCompile(`Accepted publickey for (ws-[0-9a-f]{8}) from (\S+) port (\d+) ssh2: (\S+) (SHA256:[A-Za-z0-9+/=]+) ID (.+?) \(serial (\d+)\)`)
	reSSHFailed   = regexp.MustCompile(`(?:Failed publickey for|Invalid user|User) (ws-[0-9a-f]{8})(?: from (\S+))?(?: port (\d+))?`)
	reSSHClosed   = regexp.MustCompile(`Disconnected from user (ws-[0-9a-f]{8}) (\S+) port (\d+)`)
	reSSHCertID   = regexp.MustCompile(`wsg:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})`)
)

// parseSSHJournal turns `journalctl -o short-iso` sshd lines about WorkSuite
// accounts into events. The certificate key id (wsg:<grant> <email>) is reduced
// to the grant id; other accounts' lines are ignored.
func parseSSHJournal(out string, accounts map[string]string) []map[string]any {
	var evs []map[string]any
	for _, line := range strings.Split(out, "\n") {
		line = strings.TrimSpace(line)
		if line == "" || !strings.Contains(line, "ws-") {
			continue
		}
		ts := ""
		if f := strings.Fields(line); len(f) > 0 {
			for _, layout := range []string{"2006-01-02T15:04:05-0700", time.RFC3339, "2006-01-02T15:04:05.000000-0700"} {
				if t, err := time.Parse(layout, f[0]); err == nil {
					ts = t.UTC().Format(time.RFC3339)
					break
				}
			}
		}
		var ev map[string]any
		if m := reSSHAccepted.FindStringSubmatch(line); m != nil {
			ev = map[string]any{"event": "ssh_login_accepted", "account": m[1], "source_ip": m[2], "source_port": m[3],
				"method": "publickey/" + strings.ToLower(m[4]), "key_fingerprint": m[5], "serial": m[7], "result": "ok"}
			if c := reSSHCertID.FindStringSubmatch(m[6]); c != nil {
				ev["grant_id"], ev["cert_id"] = c[1], "wsg:"+c[1]
			}
		} else if m := reSSHClosed.FindStringSubmatch(line); m != nil {
			ev = map[string]any{"event": "ssh_session_closed", "account": m[1], "source_ip": m[2], "source_port": m[3], "result": "closed"}
		} else if m := reSSHFailed.FindStringSubmatch(line); m != nil && (strings.Contains(line, "Failed") || strings.Contains(line, "not allowed") || strings.Contains(line, "Invalid")) {
			ev = map[string]any{"event": "ssh_login_failed", "account": m[1], "source_ip": m[2], "source_port": m[3], "result": "denied",
				"message": tailString(line[strings.Index(line, ": ")+2:], 300)}
		}
		if ev == nil {
			continue
		}
		if _, ok := ev["grant_id"]; !ok {
			if id, ok := accounts[ev["account"].(string)]; ok {
				ev["grant_id"] = id
			}
		}
		if ts != "" {
			ev["observed_at"] = ts
		}
		evs = append(evs, ev)
	}
	return evs
}

// scanSSHJournal reads new sshd lines since the saved journal cursor.
func (e *Executor) scanSSHJournal(ctx context.Context) {
	cursor := filepath.Join(e.sshStateDir(), "journal.cursor")
	args := []string{"--no-pager", "-q", "-o", "short-iso", "--cursor-file=" + cursor, "-t", "sshd", "-t", "sshd-session"}
	if _, err := os.Stat(cursor); err != nil {
		args = append(args, "--since=-10min") // first run: recent lines only, not the whole history
	}
	_ = os.MkdirAll(e.sshStateDir(), 0o700)
	cctx, cancel := context.WithTimeout(ctx, 15*time.Second)
	defer cancel()
	out, err := e.run(cctx, "", baseEnv(), "journalctl", args...)
	if err != nil {
		return
	}
	accounts := map[string]string{}
	if st, err := e.loadSSHState(); err == nil {
		for id, g := range st.Grants {
			accounts[g.Account] = id
		}
	}
	for _, ev := range parseSSHJournal(string(out), accounts) {
		e.sshLog(ev)
	}
}
