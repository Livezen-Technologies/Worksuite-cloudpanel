package executor

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
)

// SSH access (docs/ssh-access/PLAN.md §10 and §11): the node side of the panel's
// temporary SSH grants.
//
//   - ssh.configure trusts the panel's OpenSSH user CA through one sshd drop-in,
//     checked with `sshd -t`, verified after the reload and rolled back if sshd
//     stops answering. Root login, the main sshd_config and existing keys are
//     never touched (D3).
//   - ssh.grant creates one personal account per grant (ws-<8 hex>), its
//     principals file, an optional sudoers drop-in, and arms a dead-man expiry
//     kept on disk, so the account is locked at expiry even if the panel is down.
//   - ssh.revoke installs the revocation list, empties the principals file, ends
//     the account's sessions and locks the account. The account and its home
//     directory are kept (spec v2: never delete home data automatically).
//
// Every step runs a fixed program with a fixed argument list. Nothing from the
// payload reaches a shell, and every field is validated first.

const (
	sshGroup          = "ws-access"
	sshSFTPGroup      = "ws-sftp"
	sshDropInRel      = "etc/ssh/sshd_config.d/50-worksuite.conf"
	sshCARel          = "etc/ssh/worksuite_ca.pub"
	sshKRLRel         = "etc/ssh/worksuite_krl"
	sshPrincipalsRel  = "etc/ssh/worksuite_principals"
	sshMainConfigRel  = "etc/ssh/sshd_config"
	sshSudoersRel     = "etc/sudoers.d"
	sshHomeBase       = "/home/ws-access"
	sshMonitorDefault = "/usr/local/sbin/ws-monitor"
	sshMaxWindow      = 48 * time.Hour
	sshConfirmDefault = 120
)

var (
	reSSHAccount = regexp.MustCompile(`^ws-[0-9a-f]{8}$`)
	reUUID       = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)
	reCAKey      = regexp.MustCompile(`^(ssh-ed25519|ecdsa-sha2-nistp256|ecdsa-sha2-nistp384|ecdsa-sha2-nistp521) ([A-Za-z0-9+/]+={0,2})( [ -~]{0,200})?$`)
	reMonitorCmd = regexp.MustCompile(`^/usr/local/sbin/[a-z0-9][a-z0-9_-]{0,63}$`)
	reSudoCmd    = regexp.MustCompile(`^/[A-Za-z0-9/_.-]{1,200}( [A-Za-z0-9/_.@%+-]{1,100}){0,10}$`)
	reSSHReason  = regexp.MustCompile(`^[a-z_]{1,40}$`)
	reIncludeD   = regexp.MustCompile(`(?im)^\s*Include\s+\S*sshd_config\.d/\S*`)
)

// sshMu serialises every change to accounts, files and the grant state: commands
// run on the queue goroutine, the dead-man check on the runner tick.
var sshMu sync.Mutex

type sshConfigurePayload struct {
	CAPublicKeys      []string `json:"ca_public_keys"`
	KRL               string   `json:"krl"`
	Group             string   `json:"group"`
	MonitoringCommand string   `json:"monitoring_command"`
	ConfirmWithin     int      `json:"confirm_within_seconds"`
}

// sshAudit is who and what, for the date-named log. Identifiers only.
type sshAudit struct {
	TargetUserID     string `json:"target_user_id"`
	ActorID          string `json:"actor_id"`
	ApproverID       string `json:"approver_id"`
	RevokedBy        string `json:"revoked_by"`
	RequestedProfile string `json:"requested_profile"`
	ApprovedProfile  string `json:"approved_profile"`
	TicketRef        string `json:"ticket_ref"`
	KeyFingerprint   string `json:"key_fingerprint"`
	StartsAt         string `json:"starts_at"`
}

type sshGrantPayload struct {
	GrantID      string   `json:"grant_id"`
	Account      string   `json:"account"`
	Principal    string   `json:"principal"`
	Group        string   `json:"group"`
	AccessLevel  string   `json:"access_level"`
	Sudo         string   `json:"sudo"`
	SudoCommands []string `json:"sudo_commands"`
	SFTPOnly     bool     `json:"sftp_only"`
	ForceCommand *string  `json:"force_command"`
	ExpiresAt    string   `json:"expires_at"`
	SourceCIDRs  []string `json:"source_cidrs"`
	KRL          string   `json:"krl"`
	Emergency    bool     `json:"emergency"`
	Audit        sshAudit `json:"audit"`
}

type sshRevokePayload struct {
	GrantID string   `json:"grant_id"`
	Account string   `json:"account"`
	Serials []int64  `json:"serials"`
	Reason  string   `json:"reason"`
	KRL     string   `json:"krl"`
	Audit   sshAudit `json:"audit"`
}

// sshGrantState is what the dead-man check needs after a restart.
type sshGrantState struct {
	Account   string    `json:"account"`
	ExpiresAt time.Time `json:"expires_at"`
	Emergency bool      `json:"emergency,omitempty"`
	Level     string    `json:"access_level,omitempty"`
}

type sshState struct {
	Grants map[string]sshGrantState `json:"grants"`
	// Monitor is the forced command ssh.configure installed.
	Monitor string `json:"monitor,omitempty"`
}

func (e *Executor) sshRoot() string {
	if e.SSHRoot != "" {
		return e.SSHRoot
	}
	return "/"
}

// sshPath maps a system path (relative to /) under SSHRoot, so tests never touch the host.
func (e *Executor) sshPath(rel string) string {
	return filepath.Join(e.sshRoot(), strings.TrimPrefix(rel, "/"))
}

func (e *Executor) sshStateDir() string { return filepath.Join(e.StateDir, "ssh") }

func (e *Executor) loadSSHState() (sshState, error) {
	st := sshState{Grants: map[string]sshGrantState{}}
	b, err := os.ReadFile(filepath.Join(e.sshStateDir(), "grants.json"))
	if errors.Is(err, os.ErrNotExist) {
		return st, nil
	}
	if err != nil {
		return st, err
	}
	if err := json.Unmarshal(b, &st); err != nil {
		return st, fmt.Errorf("ssh state unreadable: %w", err)
	}
	if st.Grants == nil {
		st.Grants = map[string]sshGrantState{}
	}
	return st, nil
}

func (e *Executor) saveSSHState(st sshState) error {
	if err := os.MkdirAll(e.sshStateDir(), 0o700); err != nil {
		return err
	}
	b, err := json.MarshalIndent(st, "", "  ")
	if err != nil {
		return err
	}
	return writeFileAtomic(filepath.Join(e.sshStateDir(), "grants.json"), b, 0o600)
}

// writeFileAtomic writes next to the target and renames, so a reader never sees half a file.
func writeFileAtomic(path string, data []byte, mode os.FileMode) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		return err
	}
	tmp, err := os.CreateTemp(filepath.Dir(path), "."+filepath.Base(path)+".tmp-*")
	if err != nil {
		return err
	}
	name := tmp.Name()
	defer os.Remove(name)
	if _, err := tmp.Write(data); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Chmod(mode); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(name, path)
}

// ------------------------------------------------------------------ validation

// cleanField keeps printable text only, at most max runes: audit values go to a log, never to a program.
func cleanField(s string, max int) string {
	var b strings.Builder
	n := 0
	for _, r := range s {
		if r < 0x20 || r == 0x7f {
			continue
		}
		if n >= max {
			break
		}
		b.WriteRune(r)
		n++
	}
	return b.String()
}

func (a sshAudit) clean() sshAudit {
	return sshAudit{
		TargetUserID: cleanField(a.TargetUserID, 64), ActorID: cleanField(a.ActorID, 64), ApproverID: cleanField(a.ApproverID, 64),
		RevokedBy: cleanField(a.RevokedBy, 64), RequestedProfile: cleanField(a.RequestedProfile, 32), ApprovedProfile: cleanField(a.ApprovedProfile, 32),
		TicketRef: cleanField(a.TicketRef, 120), KeyFingerprint: cleanField(a.KeyFingerprint, 80), StartsAt: cleanField(a.StartsAt, 40),
	}
}

// validateCAKeys accepts 1–4 OpenSSH public keys whose blob really is of the named type.
// It returns them without comments, one per line.
func validateCAKeys(keys []string) ([]string, error) {
	if len(keys) == 0 || len(keys) > 4 {
		return nil, errors.New("ca_public_keys must hold one to four keys")
	}
	out := make([]string, 0, len(keys))
	for _, k := range keys {
		m := reCAKey.FindStringSubmatch(strings.TrimSpace(k))
		if m == nil {
			return nil, errors.New("ca_public_keys: not an OpenSSH ed25519/ECDSA public key")
		}
		blob, err := base64.StdEncoding.DecodeString(m[2])
		if err != nil || len(blob) < 4 {
			return nil, errors.New("ca_public_keys: key data is not valid base64")
		}
		n := binary.BigEndian.Uint32(blob[:4])
		if int(n) > len(blob)-4 || string(blob[4:4+n]) != m[1] {
			return nil, errors.New("ca_public_keys: key data does not match its type")
		}
		out = append(out, m[1]+" "+m[2])
	}
	return out, nil
}

// krlMagic starts every OpenSSH key revocation list.
var krlMagic = []byte("SSHKRL\n\x00")

func decodeKRL(b64 string) ([]byte, error) {
	b, err := base64.StdEncoding.DecodeString(b64)
	if err != nil {
		return nil, errors.New("krl is not valid base64")
	}
	if len(b) > 1<<20 || !bytes.HasPrefix(b, krlMagic) {
		return nil, errors.New("krl is not an OpenSSH key revocation list")
	}
	return b, nil
}

// canonicalCIDRs re-renders each address or range, so nothing but digits, dots,
// colons and a slash ever reaches the principals file.
func canonicalCIDRs(in []string) ([]string, error) {
	if len(in) > 50 {
		return nil, errors.New("too many source_cidrs")
	}
	out := make([]string, 0, len(in))
	for _, c := range in {
		c = strings.TrimSpace(c)
		if strings.Contains(c, "/") {
			_, n, err := net.ParseCIDR(c)
			if err != nil {
				return nil, fmt.Errorf("source_cidrs: %q is not a CIDR range", c)
			}
			out = append(out, n.String())
			continue
		}
		ip := net.ParseIP(c)
		if ip == nil {
			return nil, fmt.Errorf("source_cidrs: %q is not an IP address", c)
		}
		out = append(out, ip.String())
	}
	return out, nil
}

func (p *sshGrantPayload) validate(now time.Time, monitor string) (time.Time, []string, error) {
	if !reUUID.MatchString(p.GrantID) {
		return time.Time{}, nil, errors.New("invalid grant_id")
	}
	if !reSSHAccount.MatchString(p.Account) || p.Principal != p.Account {
		return time.Time{}, nil, errors.New("invalid account: expected ws-<8 hex> with the principal equal to the account")
	}
	if p.Group != sshGroup {
		return time.Time{}, nil, fmt.Errorf("invalid group %q", p.Group)
	}
	want := map[string]string{"monitoring": "none", "standard": "none", "admin": "all", "custom": "policy"}
	sudo, ok := want[p.AccessLevel]
	if !ok {
		return time.Time{}, nil, fmt.Errorf("invalid access_level %q", p.AccessLevel)
	}
	if p.Sudo != sudo {
		return time.Time{}, nil, fmt.Errorf("sudo %q does not match access level %s", p.Sudo, p.AccessLevel)
	}
	if p.Emergency && p.AccessLevel != "admin" {
		return time.Time{}, nil, errors.New("emergency access must be the admin level")
	}
	if p.Sudo == "policy" {
		if len(p.SudoCommands) == 0 || len(p.SudoCommands) > 50 {
			return time.Time{}, nil, errors.New("a custom sudo policy needs an explicit list of commands; none was given, so nothing is granted")
		}
		for _, c := range p.SudoCommands {
			if !reSudoCmd.MatchString(c) {
				return time.Time{}, nil, fmt.Errorf("sudo_commands: %q is not an absolute command with simple arguments", c)
			}
		}
	}
	if p.AccessLevel == "monitoring" {
		if p.ForceCommand == nil || *p.ForceCommand != monitor || monitor == "" {
			return time.Time{}, nil, errors.New("monitoring access needs the forced command installed by ssh.configure")
		}
	} else if p.ForceCommand != nil && *p.ForceCommand != "" {
		return time.Time{}, nil, errors.New("force_command is only for monitoring access")
	}
	exp, err := time.Parse(time.RFC3339, p.ExpiresAt)
	if err != nil {
		return time.Time{}, nil, errors.New("invalid expires_at")
	}
	if !exp.After(now) {
		return time.Time{}, nil, errors.New("expires_at has passed")
	}
	if exp.Sub(now) > sshMaxWindow {
		return time.Time{}, nil, errors.New("expires_at is too far ahead")
	}
	cidrs, err := canonicalCIDRs(p.SourceCIDRs)
	if err != nil {
		return time.Time{}, nil, err
	}
	return exp.UTC(), cidrs, nil
}

// ------------------------------------------------------------------ sshd helpers

// sshdSettings reads the effective configuration (`sshd -T`): key -> values.
func (e *Executor) sshdSettings(ctx context.Context) (map[string][]string, error) {
	out, err := e.run(ctx, "", baseEnv(), "sshd", "-T")
	if err != nil {
		return nil, fmt.Errorf("sshd -T failed: %s", tailString(strings.TrimSpace(string(out)), 400))
	}
	return parseSSHDSettings(string(out)), nil
}

func parseSSHDSettings(out string) map[string][]string {
	m := map[string][]string{}
	for _, line := range strings.Split(out, "\n") {
		k, v, ok := strings.Cut(strings.TrimSpace(line), " ")
		if !ok {
			continue
		}
		k = strings.ToLower(k)
		m[k] = append(m[k], strings.TrimSpace(v))
	}
	return m
}

func firstSetting(m map[string][]string, k string) string {
	if v := m[k]; len(v) > 0 {
		return v[0]
	}
	return ""
}

func sshdPort(m map[string][]string) int {
	if p, err := strconv.Atoi(firstSetting(m, "port")); err == nil && p > 0 && p < 65536 {
		return p
	}
	return 22
}

// sshBannerProbe proves sshd still answers on the loopback: the administrator's
// existing way in. Tests replace it.
var sshBannerProbe = func(ctx context.Context, port int) error {
	var last error
	for _, host := range []string{"127.0.0.1", "::1"} {
		d := net.Dialer{Timeout: 3 * time.Second}
		c, err := d.DialContext(ctx, "tcp", net.JoinHostPort(host, strconv.Itoa(port)))
		if err != nil {
			last = err
			continue
		}
		_ = c.SetReadDeadline(time.Now().Add(3 * time.Second))
		buf := make([]byte, 64)
		n, err := c.Read(buf)
		c.Close()
		if err == nil && strings.HasPrefix(string(buf[:n]), "SSH-") {
			return nil
		}
		last = fmt.Errorf("no SSH banner on %s:%d", host, port)
	}
	return last
}

// reloadSSHD reloads the daemon. A socket-activated sshd reads its configuration
// per connection and needs no reload.
func (e *Executor) reloadSSHD(ctx context.Context) error {
	if _, err := e.run(ctx, "", baseEnv(), "systemctl", "is-active", "--quiet", "ssh.socket"); err == nil {
		return nil
	}
	var msgs []string
	for _, unit := range []string{"ssh", "sshd"} {
		out, err := e.run(ctx, "", baseEnv(), "systemctl", "reload", unit)
		if err == nil {
			return nil
		}
		msgs = append(msgs, unit+": "+tailString(strings.TrimSpace(string(out)), 200))
	}
	return fmt.Errorf("could not reload sshd (%s)", strings.Join(msgs, "; "))
}

func (e *Executor) ensureGroup(ctx context.Context, name string) error {
	if _, err := e.run(ctx, "", baseEnv(), "getent", "group", name); err == nil {
		return nil
	}
	if out, err := e.run(ctx, "", baseEnv(), "groupadd", "--system", name); err != nil {
		return fmt.Errorf("groupadd %s: %s", name, tailString(strings.TrimSpace(string(out)), 200))
	}
	return nil
}

// sshdDropIn is the only sshd configuration the agent writes. The CA is trusted
// for principals listed in /etc/ssh/worksuite_principals/<user> only, so no
// certificate is accepted for root or any account without such a file.
func sshdDropIn() string {
	return `# Managed by the WorkSuite agent (ssh.configure). Do not edit: it is rewritten.
# Root login, the main sshd_config and existing authorized_keys are not touched.
TrustedUserCAKeys /etc/ssh/worksuite_ca.pub
RevokedKeys /etc/ssh/worksuite_krl
AuthorizedPrincipalsFile /etc/ssh/worksuite_principals/%u

Match Group ` + sshSFTPGroup + `
    ForceCommand internal-sftp -l INFO

Match Group ` + sshGroup + `
    AuthorizedKeysFile none
    PasswordAuthentication no
    KbdInteractiveAuthentication no
    AllowTcpForwarding no
    AllowAgentForwarding no
    AllowStreamLocalForwarding no
    X11Forwarding no
    PermitTunnel no
    PermitUserRC no
`
}

// sshMonitorScript is the forced command for restricted monitoring accounts:
// a fixed allow-list, no shell, no arguments from the caller.
func sshMonitorScript() string {
	return `#!/bin/sh
# WorkSuite restricted monitoring (installed by the agent). A fixed list of
# read-only commands; anything else is refused. No interactive shell.
set -f
case "${SSH_ORIGINAL_COMMAND:-help}" in
  help) echo "Allowed: ps, top, df, free, uptime, who" ;;
  ps) exec ps aux ;;
  top) exec top -b -n 1 ;;
  df) exec df -h ;;
  free) exec free -m ;;
  uptime) exec uptime ;;
  who) exec who ;;
  *) echo "Not allowed. Allowed: ps, top, df, free, uptime, who" >&2; exit 1 ;;
esac
`
}

// fileSnap remembers a file before a change, for the rollback.
type fileSnap struct {
	Path   string `json:"path"`
	Exists bool   `json:"exists"`
	Data   []byte `json:"data,omitempty"`
	Mode   uint32 `json:"mode,omitempty"`
}

func snapFile(path string) fileSnap {
	b, err := os.ReadFile(path)
	if err != nil {
		return fileSnap{Path: path}
	}
	mode := uint32(0o644)
	if fi, err := os.Stat(path); err == nil {
		mode = uint32(fi.Mode().Perm())
	}
	return fileSnap{Path: path, Exists: true, Data: b, Mode: mode}
}

func (f fileSnap) restore() error {
	if !f.Exists {
		if err := os.Remove(f.Path); err != nil && !os.IsNotExist(err) {
			return err
		}
		return nil
	}
	return writeFileAtomic(f.Path, f.Data, os.FileMode(f.Mode))
}

type sshPending struct {
	Deadline time.Time  `json:"deadline"`
	Files    []fileSnap `json:"files"`
}

func (e *Executor) sshPendingPath() string {
	return filepath.Join(e.sshStateDir(), "configure-pending.json")
}

// rollbackConfigure puts the files back as they were and reloads sshd.
func (e *Executor) rollbackConfigure(ctx context.Context, snaps []fileSnap) error {
	var errs []string
	for _, s := range snaps {
		if err := s.restore(); err != nil {
			errs = append(errs, err.Error())
		}
	}
	if out, err := e.run(ctx, "", baseEnv(), "sshd", "-t"); err != nil {
		errs = append(errs, "sshd -t after rollback: "+tailString(strings.TrimSpace(string(out)), 200))
	} else if err := e.reloadSSHD(ctx); err != nil {
		errs = append(errs, err.Error())
	}
	_ = os.Remove(e.sshPendingPath())
	if len(errs) > 0 {
		return errors.New(strings.Join(errs, "; "))
	}
	return nil
}

// ------------------------------------------------------------------ ssh.configure

func (e *Executor) sshConfigure(ctx context.Context, raw json.RawMessage) (any, error) {
	var p sshConfigurePayload
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	keys, err := validateCAKeys(p.CAPublicKeys)
	if err != nil {
		return nil, err
	}
	krl, err := decodeKRL(p.KRL)
	if err != nil {
		return nil, err
	}
	if p.Group != sshGroup {
		return nil, fmt.Errorf("invalid group %q", p.Group)
	}
	monitor := p.MonitoringCommand
	if monitor == "" {
		monitor = sshMonitorDefault
	}
	if !reMonitorCmd.MatchString(monitor) {
		return nil, errors.New("monitoring_command must be a file directly under /usr/local/sbin")
	}
	confirm := p.ConfirmWithin
	if confirm <= 0 || confirm > 600 {
		confirm = sshConfirmDefault
	}

	sshMu.Lock()
	defer sshMu.Unlock()

	// Preconditions. Each refusal leaves the server exactly as it was.
	mainCfg, err := os.ReadFile(e.sshPath(sshMainConfigRel))
	if err != nil {
		return nil, fmt.Errorf("cannot read sshd_config: %w", err)
	}
	if !reIncludeD.Match(mainCfg) {
		return nil, errors.New("sshd_config does not include /etc/ssh/sshd_config.d; the agent never edits the main file, so SSH access cannot be enforced here")
	}
	before, err := e.sshdSettings(ctx)
	if err != nil {
		return nil, err
	}
	ours := map[string]string{
		"trustedusercakeys":        "/etc/ssh/worksuite_ca.pub",
		"revokedkeys":              "/etc/ssh/worksuite_krl",
		"authorizedprincipalsfile": "/etc/ssh/worksuite_principals/%u",
	}
	for k, v := range ours {
		if cur := firstSetting(before, k); cur != "" && cur != "none" && cur != v {
			return nil, fmt.Errorf("sshd already sets %s to %s; refusing to replace another configuration", k, cur)
		}
	}
	port := sshdPort(before)
	if err := sshBannerProbe(ctx, port); err != nil {
		return nil, fmt.Errorf("sshd does not answer on port %d, so the existing administrator access cannot be confirmed; nothing changed (%v)", port, err)
	}

	if err := e.ensureGroup(ctx, sshGroup); err != nil {
		return nil, err
	}
	if err := e.ensureGroup(ctx, sshSFTPGroup); err != nil {
		return nil, err
	}

	dropIn, ca, krlPath, mon := e.sshPath(sshDropInRel), e.sshPath(sshCARel), e.sshPath(sshKRLRel), e.sshPath(monitor)
	snaps := []fileSnap{snapFile(dropIn), snapFile(ca), snapFile(krlPath), snapFile(mon)}
	if err := os.MkdirAll(e.sshStateDir(), 0o700); err != nil {
		return nil, err
	}
	pend, _ := json.Marshal(sshPending{Deadline: e.now().Add(time.Duration(confirm) * time.Second).UTC(), Files: snaps})
	if err := writeFileAtomic(e.sshPendingPath(), pend, 0o600); err != nil {
		return nil, err
	}
	fail := func(cause error) (any, error) {
		rbErr := e.rollbackConfigure(ctx, snaps)
		e.sshLog(map[string]any{"event": "node_configure_rolled_back", "result": "failed", "message": cause.Error()})
		if rbErr != nil {
			return nil, fmt.Errorf("%v; rollback: %v", cause, rbErr)
		}
		return nil, fmt.Errorf("%v (rolled back)", cause)
	}

	if err := os.MkdirAll(e.sshPath(sshPrincipalsRel), 0o755); err != nil {
		return fail(err)
	}
	if err := writeFileAtomic(ca, []byte(strings.Join(keys, "\n")+"\n"), 0o644); err != nil {
		return fail(err)
	}
	if err := writeFileAtomic(krlPath, krl, 0o644); err != nil {
		return fail(err)
	}
	if err := writeFileAtomic(mon, []byte(sshMonitorScript()), 0o755); err != nil {
		return fail(err)
	}
	if err := writeFileAtomic(dropIn, []byte(sshdDropIn()), 0o644); err != nil {
		return fail(err)
	}
	if out, err := e.run(ctx, "", baseEnv(), "sshd", "-t"); err != nil {
		return fail(fmt.Errorf("sshd -t rejected the configuration: %s", tailString(strings.TrimSpace(string(out)), 400)))
	}
	if err := e.reloadSSHD(ctx); err != nil {
		return fail(err)
	}
	// Confirm: sshd still answers, and the drop-in is what sshd actually uses.
	var probeErr error
	for i := 0; i < 5; i++ {
		if probeErr = sshBannerProbe(ctx, port); probeErr == nil {
			break
		}
		select {
		case <-ctx.Done():
			return fail(ctx.Err())
		case <-time.After(time.Second):
		}
	}
	if probeErr != nil {
		return fail(fmt.Errorf("sshd stopped answering after the reload: %v", probeErr))
	}
	after, err := e.sshdSettings(ctx)
	if err != nil {
		return fail(err)
	}
	if firstSetting(after, "trustedusercakeys") != ours["trustedusercakeys"] {
		return fail(errors.New("sshd does not use the WorkSuite CA after the reload (another setting wins)"))
	}
	_ = os.Remove(e.sshPendingPath()) // confirmed: no rollback
	st, err := e.loadSSHState()
	if err != nil {
		return nil, err
	}
	st.Monitor = monitor
	if err := e.saveSSHState(st); err != nil {
		return nil, err
	}
	e.sshLog(map[string]any{"event": "node_configured", "result": "ok", "message": fmt.Sprintf("%d CA key(s) trusted; sshd port %d answers", len(keys), port)})
	return map[string]any{"configured": true, "ca_keys": len(keys), "port": port, "drop_in": "/" + sshDropInRel}, nil
}

// sshCheckPendingConfigure rolls back a configure the agent never confirmed
// (for example the agent died between the reload and the check).
func (e *Executor) sshCheckPendingConfigure(ctx context.Context, now time.Time) {
	b, err := os.ReadFile(e.sshPendingPath())
	if err != nil {
		return
	}
	var p sshPending
	if json.Unmarshal(b, &p) != nil || now.Before(p.Deadline) {
		return
	}
	err = e.rollbackConfigure(ctx, p.Files)
	msg := "not confirmed in time; previous sshd configuration restored"
	if err != nil {
		msg += ": " + err.Error()
	}
	e.sshLog(map[string]any{"event": "node_configure_rolled_back", "result": "rolled_back", "message": msg})
}

// ------------------------------------------------------------------ accounts

// passwdEntry returns the account's passwd line fields, or nil when it does not exist.
func (e *Executor) passwdEntry(ctx context.Context, account string) []string {
	out, err := e.run(ctx, "", baseEnv(), "getent", "passwd", account)
	if err != nil {
		return nil
	}
	f := strings.Split(strings.TrimSpace(string(out)), ":")
	if len(f) < 7 || f[0] != account {
		return nil
	}
	return f
}

func gecosFor(grantID string) string { return "WorkSuite access " + grantID }

func (e *Executor) installKRL(b64 string) error {
	if b64 == "" {
		return nil
	}
	krl, err := decodeKRL(b64)
	if err != nil {
		return err
	}
	return writeFileAtomic(e.sshPath(sshKRLRel), krl, 0o644)
}

func principalsLine(account string, cidrs []string, sftpOnly bool, force string) string {
	opts := []string{"restrict"}
	if !sftpOnly {
		opts = append(opts, "pty")
	}
	if len(cidrs) > 0 {
		opts = append(opts, `from="`+strings.Join(cidrs, ",")+`"`)
	}
	if force != "" {
		opts = append(opts, `command="`+force+`"`)
	}
	return strings.Join(opts, ",") + " " + account + "\n"
}

func sudoersFor(p sshGrantPayload) string {
	var b strings.Builder
	b.WriteString("# WorkSuite SSH access " + p.GrantID + " (managed by the agent; removed on revoke or expiry)\n")
	b.WriteString("Defaults:" + p.Account + " log_input, log_output\n")
	if p.Sudo == "all" {
		b.WriteString(p.Account + " ALL=(ALL:ALL) NOPASSWD: ALL\n")
	} else {
		cmds := append([]string(nil), p.SudoCommands...)
		sort.Strings(cmds)
		b.WriteString(p.Account + " ALL=(root) NOPASSWD: " + strings.Join(cmds, ", ") + "\n")
	}
	return b.String()
}

func (e *Executor) sshGrant(ctx context.Context, raw json.RawMessage) (any, error) {
	var p sshGrantPayload
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	sshMu.Lock()
	defer sshMu.Unlock()
	st, err := e.loadSSHState()
	if err != nil {
		return nil, err
	}
	exp, cidrs, err := p.validate(e.now(), st.Monitor)
	if err != nil {
		return nil, err
	}
	audit := p.Audit.clean()
	logBase := func(ev string) map[string]any {
		return map[string]any{"event": ev, "grant_id": p.GrantID, "account": p.Account, "access_level": p.AccessLevel, "sudo": p.Sudo,
			"profile": audit.ApprovedProfile, "requested_profile": audit.RequestedProfile, "target_user_id": audit.TargetUserID,
			"actor_id": audit.ActorID, "approver_id": audit.ApproverID, "ticket_ref": audit.TicketRef, "key_fingerprint": audit.KeyFingerprint,
			"starts_at": audit.StartsAt, "expires_at": exp.Format(time.RFC3339), "emergency": p.Emergency}
	}
	failed := func(cause error) (any, error) {
		ev := logBase("node_provision_failed")
		ev["result"], ev["message"] = "failed", cause.Error()
		e.sshLog(ev)
		return nil, cause
	}
	if _, err := os.Stat(e.sshPath(sshDropInRel)); err != nil {
		return failed(errors.New("SSH access is not configured on this server; ssh.configure must succeed first"))
	}
	if err := e.installKRL(p.KRL); err != nil {
		return failed(err)
	}

	groups := sshGroup
	shell := "/bin/bash"
	if p.SFTPOnly {
		groups += "," + sshSFTPGroup
		shell = "/usr/sbin/nologin"
	}
	expiry := exp.Add(24 * time.Hour).Format("2006-01-02") // second line of defence, day granularity
	created := false
	if f := e.passwdEntry(ctx, p.Account); f != nil {
		if !strings.Contains(f[4], p.GrantID) {
			return failed(fmt.Errorf("account %s exists and does not belong to this access; refusing to touch it", p.Account))
		}
		if out, err := e.run(ctx, "", baseEnv(), "usermod", "-e", expiry, "-G", groups, "-s", shell, p.Account); err != nil {
			return failed(fmt.Errorf("usermod: %s", tailString(strings.TrimSpace(string(out)), 200)))
		}
	} else {
		if err := os.MkdirAll(e.sshPath(sshHomeBase), 0o755); err != nil {
			return failed(err)
		}
		home := sshHomeBase + "/" + p.Account
		if out, err := e.run(ctx, "", baseEnv(), "useradd", "-m", "-d", home, "-s", shell, "-G", groups,
			"-c", gecosFor(p.GrantID), "-p", "*", "-e", expiry, p.Account); err != nil {
			return failed(fmt.Errorf("useradd: %s", tailString(strings.TrimSpace(string(out)), 200)))
		}
		created = true
	}
	force := ""
	if p.ForceCommand != nil {
		force = *p.ForceCommand
	}
	if err := writeFileAtomic(filepath.Join(e.sshPath(sshPrincipalsRel), p.Account), []byte(principalsLine(p.Account, cidrs, p.SFTPOnly, force)), 0o644); err != nil {
		return failed(err)
	}
	sudoers := filepath.Join(e.sshPath(sshSudoersRel), p.Account)
	if p.Sudo == "none" {
		if err := os.Remove(sudoers); err != nil && !os.IsNotExist(err) {
			return failed(err)
		}
	} else {
		// The check runs on a file sudo ignores (its name has a dot), then it is renamed into place.
		tmp := filepath.Join(e.sshPath(sshSudoersRel), "."+p.Account+".check")
		if err := writeFileAtomic(tmp, []byte(sudoersFor(p)), 0o440); err != nil {
			return failed(err)
		}
		if out, err := e.run(ctx, "", baseEnv(), "visudo", "-cf", tmp); err != nil {
			_ = os.Remove(tmp)
			return failed(fmt.Errorf("visudo rejected the sudo rules: %s", tailString(strings.TrimSpace(string(out)), 200)))
		}
		if err := os.Rename(tmp, sudoers); err != nil {
			_ = os.Remove(tmp)
			return failed(err)
		}
	}
	st.Grants[p.GrantID] = sshGrantState{Account: p.Account, ExpiresAt: exp, Emergency: p.Emergency, Level: p.AccessLevel}
	if err := e.saveSSHState(st); err != nil {
		return failed(err)
	}
	evName := "node_account_updated"
	if created {
		evName = "node_account_provisioned"
	}
	ev := logBase(evName)
	ev["result"] = "ok"
	e.sshLog(ev)
	return map[string]any{"account": p.Account, "created": created, "expires_at": exp.Format(time.RFC3339), "sudo": p.Sudo}, nil
}

// ------------------------------------------------------------------ ssh.revoke

func (e *Executor) sshRevoke(ctx context.Context, raw json.RawMessage) (any, error) {
	var p sshRevokePayload
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if !reUUID.MatchString(p.GrantID) {
		return nil, errors.New("invalid grant_id")
	}
	if !reSSHAccount.MatchString(p.Account) {
		return nil, errors.New("invalid account")
	}
	reason := p.Reason
	if !reSSHReason.MatchString(reason) {
		reason = "revoked"
	}
	if p.KRL != "" {
		if _, err := decodeKRL(p.KRL); err != nil {
			return nil, err
		}
	}
	sshMu.Lock()
	defer sshMu.Unlock()
	return e.revokeLocked(ctx, p.GrantID, p.Account, p.KRL, reason, p.Audit.clean())
}

// revokeLocked ends one grant on the node: same steps for ssh.revoke and the
// dead-man expiry. Every step runs even when an earlier one failed; the account
// and its home directory are kept (locked), never deleted.
func (e *Executor) revokeLocked(ctx context.Context, grantID, account, krl, reason string, audit sshAudit) (map[string]any, error) {
	var errs []string
	if err := e.installKRL(krl); err != nil {
		errs = append(errs, "krl: "+err.Error())
	}
	principals := filepath.Join(e.sshPath(sshPrincipalsRel), account)
	if err := writeFileAtomic(principals, nil, 0o644); err != nil {
		errs = append(errs, "principals: "+err.Error())
	}
	killed := 0
	locked := false
	entry := e.passwdEntry(ctx, account)
	if entry != nil && !strings.Contains(entry[4], grantID) {
		errs = append(errs, "account "+account+" does not belong to this access; it was not locked")
		entry = nil
	}
	if entry != nil {
		if out, err := e.run(ctx, "", baseEnv(), "pgrep", "-c", "-u", account); err == nil {
			killed, _ = strconv.Atoi(strings.TrimSpace(string(out)))
		}
		// Lock first, so nothing new can start, then end what runs.
		if out, err := e.run(ctx, "", baseEnv(), "usermod", "-L", "-e", "1", account); err != nil {
			errs = append(errs, "usermod -L: "+tailString(strings.TrimSpace(string(out)), 200))
		} else {
			locked = true
		}
		_, _ = e.run(ctx, "", baseEnv(), "loginctl", "terminate-user", account)
		if out, err := e.run(ctx, "", baseEnv(), "pkill", "-KILL", "-u", account); err != nil && strings.TrimSpace(string(out)) != "" {
			errs = append(errs, "pkill: "+tailString(strings.TrimSpace(string(out)), 200))
		}
	}
	if err := os.Remove(filepath.Join(e.sshPath(sshSudoersRel), account)); err != nil && !os.IsNotExist(err) {
		errs = append(errs, "sudoers: "+err.Error())
	}
	if st, err := e.loadSSHState(); err == nil {
		delete(st.Grants, grantID)
		if err := e.saveSSHState(st); err != nil {
			errs = append(errs, "state: "+err.Error())
		}
	}
	base := map[string]any{"grant_id": grantID, "account": account, "message": reason, "revoked_by": audit.RevokedBy,
		"target_user_id": audit.TargetUserID, "profile": audit.ApprovedProfile, "ticket_ref": audit.TicketRef}
	if entry != nil {
		ev := cloneEvent(base)
		ev["event"], ev["processes_killed"] = "node_sessions_terminated", killed
		e.sshLog(ev)
	}
	if len(errs) > 0 {
		ev := cloneEvent(base)
		ev["event"], ev["result"], ev["message"] = "node_revoke_failed", "failed", strings.Join(errs, "; ")
		e.sshLog(ev)
		return map[string]any{"processes_killed": killed, "account_locked": locked, "home_kept": true}, errors.New(strings.Join(errs, "; "))
	}
	ev := cloneEvent(base)
	ev["event"], ev["result"], ev["home_kept"] = "node_account_locked", "ok", true
	if entry == nil {
		ev["message"] = reason + ": no WorkSuite account for this access exists on this server; nothing to lock"
	}
	e.sshLog(ev)
	return map[string]any{"processes_killed": killed, "account_locked": locked, "home_kept": true}, nil
}

func cloneEvent(m map[string]any) map[string]any {
	out := make(map[string]any, len(m)+4)
	for k, v := range m {
		out[k] = v
	}
	return out
}

// ------------------------------------------------------------------ dead-man and tick

// SshTick runs from the agent's runner loop (every 20 s): it locks every grant
// whose window has closed, panel or no panel, rolls back an unconfirmed
// configure, reads sshd sign-ins and prunes old logs.
func (e *Executor) SshTick(ctx context.Context, now time.Time) {
	if e.StateDir == "" {
		return
	}
	sshMu.Lock()
	e.sshCheckPendingConfigure(ctx, now)
	st, err := e.loadSSHState()
	if err == nil {
		ids := make([]string, 0, len(st.Grants))
		for id := range st.Grants {
			ids = append(ids, id)
		}
		sort.Strings(ids)
		for _, id := range ids {
			g := st.Grants[id]
			if now.Before(g.ExpiresAt) {
				continue
			}
			e.sshLog(map[string]any{"event": "node_expired_locally", "grant_id": id, "account": g.Account, "expires_at": g.ExpiresAt.Format(time.RFC3339),
				"message": "the access window closed; the agent locks the account itself"})
			_, _ = e.revokeLocked(ctx, id, g.Account, "", "expired_locally", sshAudit{})
		}
	}
	sshMu.Unlock()
	if _, err := os.Stat(e.sshPath(sshDropInRel)); err == nil {
		e.scanSSHJournal(ctx)
	}
	e.pruneSSHLogs(now)
}
