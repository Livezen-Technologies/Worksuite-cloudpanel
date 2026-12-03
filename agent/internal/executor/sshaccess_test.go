package executor

import (
	"context"
	"encoding/base64"
	"encoding/binary"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/livezen-technologies/cloudpanel/agent/internal/policy"
	"github.com/livezen-technologies/cloudpanel/agent/internal/protocol"
)

// fakeSys stands in for sshd, systemctl, the account tools and journalctl.
type fakeSys struct {
	mu        sync.Mutex
	calls     [][]string
	users     map[string]string // account -> GECOS
	locked    map[string]bool
	sshdTest  error
	reloadErr error
	journal   string
	extraT    string // extra `sshd -T` lines (another CA, ...)
	root      string
}

func (f *fakeSys) run(_ context.Context, _ string, _ []string, name string, args ...string) ([]byte, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.calls = append(f.calls, append([]string{name}, args...))
	switch name {
	case "sshd":
		if len(args) == 1 && args[0] == "-T" {
			out := "port 22\npermitrootlogin prohibit-password\n" + f.extraT
			if _, err := os.Stat(filepath.Join(f.root, sshDropInRel)); err == nil {
				out += "trustedusercakeys /etc/ssh/worksuite_ca.pub\n"
			} else if f.extraT == "" {
				out += "trustedusercakeys none\n"
			}
			return []byte(out), nil
		}
		if len(args) == 1 && args[0] == "-t" {
			// Like real sshd: the bad option lives in our drop-in, so the
			// check passes again once the rollback has removed it.
			if _, err := os.Stat(filepath.Join(f.root, sshDropInRel)); f.sshdTest != nil && err == nil {
				return []byte("bad option"), f.sshdTest
			}
			return nil, nil
		}
	case "systemctl":
		if len(args) > 0 && args[0] == "is-active" {
			return nil, errors.New("inactive")
		}
		if len(args) > 0 && args[0] == "reload" {
			return nil, f.reloadErr
		}
	case "getent":
		if args[0] == "group" {
			return nil, nil
		}
		if args[0] == "passwd" {
			if g, ok := f.users[args[1]]; ok {
				return []byte(args[1] + ":x:1001:1001:" + g + ":/home/ws-access/" + args[1] + ":/bin/bash\n"), nil
			}
			return nil, errors.New("exit status 2")
		}
	case "useradd":
		acct := args[len(args)-1]
		for i, a := range args {
			if a == "-c" {
				f.users[acct] = args[i+1]
			}
		}
	case "usermod":
		if len(args) > 0 && args[0] == "-L" {
			f.locked[args[len(args)-1]] = true
		}
	case "pgrep":
		return []byte("2\n"), nil
	case "journalctl":
		return []byte(f.journal), nil
	}
	return nil, nil
}

func (f *fakeSys) called(name string, args ...string) bool {
	f.mu.Lock()
	defer f.mu.Unlock()
	want := strings.Join(append([]string{name}, args...), " ")
	for _, c := range f.calls {
		if strings.Join(c, " ") == want {
			return true
		}
	}
	return false
}

func (f *fakeSys) calledName(name string) bool {
	f.mu.Lock()
	defer f.mu.Unlock()
	for _, c := range f.calls {
		if c[0] == name {
			return true
		}
	}
	return false
}

const testGrant = "0f3c2a1b-1111-4222-8333-944455556666"
const testAccount = "ws-0f3c2a1b"

func testCAKey() string {
	var b []byte
	b = binary.BigEndian.AppendUint32(b, 11)
	b = append(b, "ssh-ed25519"...)
	b = binary.BigEndian.AppendUint32(b, 32)
	b = append(b, make([]byte, 32)...)
	return "ssh-ed25519 " + base64.StdEncoding.EncodeToString(b) + " WorkSuite CA"
}

func testKRL() string {
	return base64.StdEncoding.EncodeToString(append([]byte("SSHKRL\n\x00"), 0, 0, 0, 1))
}

func newSSHExec(t *testing.T) (*Executor, *fakeSys, *time.Time) {
	t.Helper()
	dir := t.TempDir()
	root := filepath.Join(dir, "root")
	if err := os.MkdirAll(filepath.Join(root, "etc/ssh/sshd_config.d"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(filepath.Join(root, "etc/sudoers.d"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(root, sshMainConfigRel), []byte("Include /etc/ssh/sshd_config.d/*.conf\nPermitRootLogin prohibit-password\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	f := &fakeSys{users: map[string]string{}, locked: map[string]bool{}, root: root}
	clock := now
	e := &Executor{HMACKey: key, Journal: &Journal{Path: filepath.Join(dir, "j.json")}, Report: (&fakePanel{results: map[string][]protocol.Result{}}).report,
		StateDir: filepath.Join(dir, "state"), SSHRoot: root, SSHLogDir: filepath.Join(dir, "log"), Run: f.run, Now: func() time.Time { return clock }}
	old := sshBannerProbe
	sshBannerProbe = func(context.Context, int) error { return nil }
	t.Cleanup(func() { sshBannerProbe = old })
	return e, f, &clock
}

func configurePayload() string {
	b, _ := json.Marshal(map[string]any{"ca_public_keys": []string{testCAKey()}, "krl": testKRL(), "group": "ws-access",
		"monitoring_command": "/usr/local/sbin/ws-monitor", "confirm_within_seconds": 120})
	return string(b)
}

func grantPayload(over map[string]any) string {
	p := map[string]any{"grant_id": testGrant, "account": testAccount, "principal": testAccount, "group": "ws-access",
		"access_level": "admin", "sudo": "all", "sftp_only": false, "force_command": nil,
		"expires_at": now.Add(time.Hour).Format(time.RFC3339), "source_cidrs": []string{"10.0.0.0/8"}, "krl": testKRL(),
		"audit": map[string]any{"target_user_id": "u-1", "approver_id": "u-2", "approved_profile": "sudo", "ticket_ref": "TCK-1\nforged"}}
	for k, v := range over {
		p[k] = v
	}
	b, _ := json.Marshal(p)
	return string(b)
}

func mustConfigure(t *testing.T, e *Executor) {
	t.Helper()
	if r, err := e.Handle(context.Background(), cmd("cfg-1", "ssh.configure", configurePayload(), now)); err != nil {
		t.Fatal(err, r.Message)
	}
}

func readLogEvents(t *testing.T, e *Executor) []map[string]any {
	t.Helper()
	b, err := os.ReadFile(filepath.Join(e.SSHLogDir, now.Format("2006-01-02")+".jsonl"))
	if err != nil {
		t.Fatal(err)
	}
	var out []map[string]any
	for _, l := range strings.Split(strings.TrimSpace(string(b)), "\n") {
		var m map[string]any
		if err := json.Unmarshal([]byte(l), &m); err != nil {
			t.Fatalf("not JSON Lines: %q", l)
		}
		out = append(out, m)
	}
	return out
}

func TestSSHCommandsAreKnownTypes(t *testing.T) {
	for _, typ := range []string{"ssh.configure", "ssh.grant", "ssh.revoke"} {
		if !Types[typ] {
			t.Fatalf("%s missing from the closed type list", typ)
		}
	}
}

func TestSSHConfigureWritesDropInConfirmsAndLeavesMainConfig(t *testing.T) {
	e, f, _ := newSSHExec(t)
	mainBefore, _ := os.ReadFile(filepath.Join(f.root, sshMainConfigRel))
	mustConfigure(t, e)
	drop, err := os.ReadFile(filepath.Join(f.root, sshDropInRel))
	if err != nil || !strings.Contains(string(drop), "TrustedUserCAKeys /etc/ssh/worksuite_ca.pub") || !strings.Contains(string(drop), "Match Group ws-access") {
		t.Fatalf("drop-in %q %v", drop, err)
	}
	if strings.Contains(strings.ToLower(string(drop)), "permitrootlogin") {
		t.Fatal("the drop-in must never touch root login")
	}
	ca, _ := os.ReadFile(filepath.Join(f.root, sshCARel))
	if strings.Contains(string(ca), "WorkSuite CA") || !strings.HasPrefix(string(ca), "ssh-ed25519 ") {
		t.Fatalf("CA file keeps key and type only: %q", ca)
	}
	mainAfter, _ := os.ReadFile(filepath.Join(f.root, sshMainConfigRel))
	if string(mainAfter) != string(mainBefore) {
		t.Fatal("sshd_config changed")
	}
	if !f.called("sshd", "-t") || !f.called("systemctl", "reload", "ssh") {
		t.Fatalf("calls %v", f.calls)
	}
	if _, err := os.Stat(e.sshPendingPath()); !os.IsNotExist(err) {
		t.Fatal("a confirmed configure leaves no pending rollback")
	}
	if mon, err := os.Stat(filepath.Join(f.root, "usr/local/sbin/ws-monitor")); err != nil || mon.Mode().Perm() != 0o755 {
		t.Fatalf("monitor wrapper %v", err)
	}
	evs := readLogEvents(t, e)
	if evs[len(evs)-1]["event"] != "node_configured" {
		t.Fatalf("events %v", evs)
	}
	fi, _ := os.Stat(filepath.Join(e.SSHLogDir, now.Format("2006-01-02")+".jsonl"))
	di, _ := os.Stat(e.SSHLogDir)
	if fi.Mode().Perm() != 0o640 || di.Mode().Perm() != 0o750 {
		t.Fatalf("log perms %v %v", fi.Mode().Perm(), di.Mode().Perm())
	}
}

func TestSSHConfigureRollsBackWhenSshdRejectsIt(t *testing.T) {
	e, f, _ := newSSHExec(t)
	prev := []byte("ssh-ed25519 AAAAold\n")
	if err := os.WriteFile(filepath.Join(f.root, sshCARel), prev, 0o644); err != nil {
		t.Fatal(err)
	}
	f.sshdTest = errors.New("exit status 255")
	r, err := e.Handle(context.Background(), cmd("cfg-2", "ssh.configure", configurePayload(), now))
	if err == nil || !strings.Contains(r.Message, "rolled back") {
		t.Fatalf("want a rolled-back failure, got %v %q", err, r.Message)
	}
	if _, err := os.Stat(filepath.Join(f.root, sshDropInRel)); !os.IsNotExist(err) {
		t.Fatal("drop-in must be removed by the rollback")
	}
	if got, _ := os.ReadFile(filepath.Join(f.root, sshCARel)); string(got) != string(prev) {
		t.Fatalf("CA file not restored: %q", got)
	}
}

func TestSSHConfigureRefusesWhatItCannotDoSafely(t *testing.T) {
	cases := map[string]func(e *Executor, f *fakeSys){
		"no include": func(e *Executor, f *fakeSys) {
			_ = os.WriteFile(filepath.Join(f.root, sshMainConfigRel), []byte("PermitRootLogin yes\n"), 0o644)
		},
		"sshd not answering": func(e *Executor, f *fakeSys) {
			sshBannerProbe = func(context.Context, int) error { return errors.New("refused") }
		},
		"another CA": func(e *Executor, f *fakeSys) { f.extraT = "trustedusercakeys /etc/ssh/other_ca.pub\n" },
	}
	for name, setup := range cases {
		t.Run(name, func(t *testing.T) {
			e, f, _ := newSSHExec(t)
			setup(e, f)
			if _, err := e.Handle(context.Background(), cmd("cfg-x", "ssh.configure", configurePayload(), now)); err == nil {
				t.Fatal("must refuse")
			}
			if _, err := os.Stat(filepath.Join(f.root, sshDropInRel)); !os.IsNotExist(err) {
				t.Fatal("nothing may be written when refusing")
			}
			if f.called("systemctl", "reload", "ssh") {
				t.Fatal("no reload when refusing")
			}
		})
	}
}

func TestSSHConfigureRejectsBadKeysAndKRL(t *testing.T) {
	e, f, _ := newSSHExec(t)
	for i, p := range []map[string]any{
		{"ca_public_keys": []string{"ssh-ed25519 AAAA$(reboot)"}, "krl": testKRL(), "group": "ws-access"},
		{"ca_public_keys": []string{"ssh-rsa " + strings.Repeat("A", 40)}, "krl": testKRL(), "group": "ws-access"},
		{"ca_public_keys": []string{testCAKey()}, "krl": base64.StdEncoding.EncodeToString([]byte("not a krl")), "group": "ws-access"},
		{"ca_public_keys": []string{testCAKey()}, "krl": testKRL(), "group": "wheel"},
		{"ca_public_keys": []string{testCAKey()}, "krl": testKRL(), "group": "ws-access", "monitoring_command": "/bin/sh"},
	} {
		b, _ := json.Marshal(p)
		if _, err := e.Handle(context.Background(), cmd("bad-"+string(rune('a'+i)), "ssh.configure", string(b), now)); err == nil {
			t.Fatalf("case %d accepted", i)
		}
	}
	if f.calledName("sshd") {
		t.Fatal("validation must happen before sshd is touched")
	}
}

func TestSSHGrantValidationRefusesBeforeAnySystemCall(t *testing.T) {
	e, f, _ := newSSHExec(t)
	mustConfigure(t, e)
	cases := []map[string]any{
		{"account": "root", "principal": "root"},
		{"account": "ws-0F3C2A1B", "principal": "ws-0F3C2A1B"},
		{"principal": "ws-00000000"},
		{"grant_id": "not-a-uuid"},
		{"group": "sudo"},
		{"access_level": "standard"}, // sudo "all" does not match a standard account
		{"access_level": "custom", "sudo": "policy"},
		{"access_level": "custom", "sudo": "policy", "sudo_commands": []string{"/bin/sh -c id; reboot"}},
		{"source_cidrs": []string{`10.0.0.1",command="/bin/sh`}},
		{"expires_at": now.Add(-time.Minute).Format(time.RFC3339)},
		{"expires_at": now.Add(72 * time.Hour).Format(time.RFC3339)},
		{"access_level": "monitoring", "sudo": "none", "force_command": "/bin/bash"},
		{"access_level": "standard", "sudo": "none", "emergency": true},
	}
	for i, over := range cases {
		id := "g-bad-" + string(rune('a'+i))
		if _, err := e.Handle(context.Background(), cmd(id, "ssh.grant", grantPayload(over), now)); err == nil {
			t.Fatalf("case %d (%v) accepted", i, over)
		}
	}
	if f.calledName("useradd") || f.calledName("usermod") || f.calledName("visudo") {
		t.Fatalf("no account tool may run on invalid input: %v", f.calls)
	}
}

func TestSSHGrantRefusesBeforeConfigure(t *testing.T) {
	e, f, _ := newSSHExec(t)
	if _, err := e.Handle(context.Background(), cmd("g-0", "ssh.grant", grantPayload(nil), now)); err == nil {
		t.Fatal("grant without ssh.configure must fail")
	}
	if f.calledName("useradd") {
		t.Fatal("no account before configure")
	}
}

func TestSSHGrantCreatesPersonalAccountPrincipalsAndSudo(t *testing.T) {
	e, f, _ := newSSHExec(t)
	mustConfigure(t, e)
	r, err := e.Handle(context.Background(), cmd("g-1", "ssh.grant", grantPayload(nil), now))
	if err != nil {
		t.Fatal(err, r.Message)
	}
	expiry := now.Add(25 * time.Hour).Format("2006-01-02")
	if !f.called("useradd", "-m", "-d", "/home/ws-access/"+testAccount, "-s", "/bin/bash", "-G", "ws-access",
		"-c", "WorkSuite access "+testGrant, "-p", "*", "-e", expiry, testAccount) {
		t.Fatalf("useradd call: %v", f.calls)
	}
	pr, _ := os.ReadFile(filepath.Join(f.root, sshPrincipalsRel, testAccount))
	if string(pr) != `restrict,pty,from="10.0.0.0/8" `+testAccount+"\n" {
		t.Fatalf("principals %q", pr)
	}
	su, err := os.ReadFile(filepath.Join(f.root, sshSudoersRel, testAccount))
	if err != nil || !strings.Contains(string(su), testAccount+" ALL=(ALL:ALL) NOPASSWD: ALL") || !strings.Contains(string(su), "log_input, log_output") {
		t.Fatalf("sudoers %q %v", su, err)
	}
	st, _ := e.loadSSHState()
	if g := st.Grants[testGrant]; g.Account != testAccount || !g.ExpiresAt.Equal(now.Add(time.Hour)) {
		t.Fatalf("dead-man state %+v", st)
	}
	var ev map[string]any
	for _, x := range readLogEvents(t, e) {
		if x["event"] == "node_account_provisioned" {
			ev = x
		}
	}
	if ev == nil || ev["approver_id"] != "u-2" || ev["profile"] != "sudo" || strings.Contains(ev["ticket_ref"].(string), "\n") {
		t.Fatalf("provisioned event %v", ev)
	}
	// An extension re-sends the grant: same account, new expiry, no second useradd.
	r, err = e.Handle(context.Background(), cmd("g-2", "ssh.grant", grantPayload(map[string]any{"expires_at": now.Add(2 * time.Hour).Format(time.RFC3339)}), now))
	if err != nil || r.Output.(map[string]any)["created"] != false {
		t.Fatalf("re-grant: %v %v", err, r.Output)
	}
}

func TestSSHGrantStandardHasNoSudoAndSFTPOnlyIsForced(t *testing.T) {
	e, f, _ := newSSHExec(t)
	mustConfigure(t, e)
	if _, err := e.Handle(context.Background(), cmd("g-s", "ssh.grant", grantPayload(map[string]any{"access_level": "standard", "sudo": "none", "sftp_only": true, "source_cidrs": []string{}}), now)); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(f.root, sshSudoersRel, testAccount)); !os.IsNotExist(err) {
		t.Fatal("a standard shell has no sudoers file")
	}
	if !f.called("useradd", "-m", "-d", "/home/ws-access/"+testAccount, "-s", "/usr/sbin/nologin", "-G", "ws-access,ws-sftp",
		"-c", "WorkSuite access "+testGrant, "-p", "*", "-e", now.Add(25*time.Hour).Format("2006-01-02"), testAccount) {
		t.Fatalf("sftp-only account: %v", f.calls)
	}
	pr, _ := os.ReadFile(filepath.Join(f.root, sshPrincipalsRel, testAccount))
	if string(pr) != "restrict "+testAccount+"\n" {
		t.Fatalf("principals %q", pr)
	}
}

func TestSSHRevokeLocksEndsSessionsAndKeepsHome(t *testing.T) {
	e, f, _ := newSSHExec(t)
	mustConfigure(t, e)
	if _, err := e.Handle(context.Background(), cmd("g-1", "ssh.grant", grantPayload(nil), now)); err != nil {
		t.Fatal(err)
	}
	b, _ := json.Marshal(map[string]any{"grant_id": testGrant, "account": testAccount, "serials": []int{3}, "reason": "revoked", "krl": testKRL()})
	r, err := e.Handle(context.Background(), cmd("r-1", "ssh.revoke", string(b), now))
	if err != nil {
		t.Fatal(err, r.Message)
	}
	out := r.Output.(map[string]any)
	if out["processes_killed"] != 2 || out["account_locked"] != true || out["home_kept"] != true {
		t.Fatalf("output %v", out)
	}
	if !f.called("usermod", "-L", "-e", "1", testAccount) || !f.called("pkill", "-KILL", "-u", testAccount) || !f.called("loginctl", "terminate-user", testAccount) {
		t.Fatalf("calls %v", f.calls)
	}
	if f.calledName("userdel") || f.calledName("rm") {
		t.Fatal("revoke must never delete the account or its home")
	}
	if pr, _ := os.ReadFile(filepath.Join(f.root, sshPrincipalsRel, testAccount)); len(pr) != 0 {
		t.Fatalf("principals not emptied: %q", pr)
	}
	if _, err := os.Stat(filepath.Join(f.root, sshSudoersRel, testAccount)); !os.IsNotExist(err) {
		t.Fatal("sudoers drop-in must be removed")
	}
	if st, _ := e.loadSSHState(); len(st.Grants) != 0 {
		t.Fatal("dead-man entry must be cleared")
	}
	// Idempotent: a second revoke succeeds.
	if _, err := e.Handle(context.Background(), cmd("r-2", "ssh.revoke", string(b), now)); err != nil {
		t.Fatal(err)
	}
}

func TestSSHRevokeNeverLocksSomeoneElsesAccount(t *testing.T) {
	e, f, _ := newSSHExec(t)
	f.users[testAccount] = "Bob, not ours"
	b, _ := json.Marshal(map[string]any{"grant_id": testGrant, "account": testAccount, "reason": "revoked"})
	if _, err := e.Handle(context.Background(), cmd("r-3", "ssh.revoke", string(b), now)); err == nil {
		t.Fatal("must report the foreign account")
	}
	if f.locked[testAccount] || f.calledName("pkill") {
		t.Fatal("a foreign account must not be locked or killed")
	}
}

func TestSSHDeadManLocksAtExpiryWithoutThePanel(t *testing.T) {
	e, f, clock := newSSHExec(t)
	mustConfigure(t, e)
	if _, err := e.Handle(context.Background(), cmd("g-1", "ssh.grant", grantPayload(nil), now)); err != nil {
		t.Fatal(err)
	}
	e.SshTick(context.Background(), now.Add(30*time.Minute))
	if f.locked[testAccount] {
		t.Fatal("locked before expiry")
	}
	*clock = now.Add(61 * time.Minute)
	e.SshTick(context.Background(), *clock)
	if !f.locked[testAccount] {
		t.Fatal("dead-man did not lock the account")
	}
	if st, _ := e.loadSSHState(); len(st.Grants) != 0 {
		t.Fatal("expired grant still armed")
	}
}

func TestSSHPendingConfigureRollsBackAfterDeadline(t *testing.T) {
	e, f, _ := newSSHExec(t)
	drop := filepath.Join(f.root, sshDropInRel)
	_ = os.WriteFile(drop, []byte("half applied"), 0o644)
	p, _ := json.Marshal(sshPending{Deadline: now.Add(time.Minute), Files: []fileSnap{{Path: drop}}})
	_ = os.MkdirAll(e.sshStateDir(), 0o700)
	_ = os.WriteFile(e.sshPendingPath(), p, 0o600)
	e.SshTick(context.Background(), now)
	if _, err := os.Stat(drop); err != nil {
		t.Fatal("rolled back before the deadline")
	}
	e.SshTick(context.Background(), now.Add(2*time.Minute))
	if _, err := os.Stat(drop); !os.IsNotExist(err) {
		t.Fatal("unconfirmed configure not rolled back")
	}
}

func TestSSHCommandsCanBeDisabledByPolicy(t *testing.T) {
	e, f, _ := newSSHExec(t)
	pol := filepath.Join(t.TempDir(), "policy.json")
	_ = os.WriteFile(pol, []byte(`{"disabled_types":["ssh.configure","ssh.grant","ssh.revoke"]}`), 0o600)
	e.Policy = &policy.Store{Path: pol}
	if _, err := e.Handle(context.Background(), cmd("p-1", "ssh.configure", configurePayload(), now)); err == nil {
		t.Fatal("policy must disable ssh.configure")
	}
	if f.calledName("sshd") {
		t.Fatal("disabled command ran")
	}
}

func TestParseSSHJournal(t *testing.T) {
	out := strings.Join([]string{
		"2026-10-27T12:01:02+0000 node sshd[812]: Accepted publickey for ws-0f3c2a1b from 203.0.113.9 port 50122 ssh2: ED25519-CERT SHA256:abcDEF123+/x ID wsg:" + testGrant + " ann@example.com (serial 7) CA ED25519 SHA256:caFP",
		"2026-10-27T12:05:00+0000 node sshd[812]: Disconnected from user ws-0f3c2a1b 203.0.113.9 port 50122",
		"2026-10-27T12:06:00+0000 node sshd[900]: User ws-0f3c2a1b from 203.0.113.9 not allowed because account is locked",
		"2026-10-27T12:07:00+0000 node sshd[901]: Accepted publickey for root from 198.51.100.1 port 1 ssh2: ED25519 SHA256:x",
	}, "\n")
	evs := parseSSHJournal(out, map[string]string{testAccount: testGrant})
	if len(evs) != 3 {
		t.Fatalf("events %v", evs)
	}
	a := evs[0]
	if a["event"] != "ssh_login_accepted" || a["grant_id"] != testGrant || a["serial"] != "7" || a["source_ip"] != "203.0.113.9" || a["cert_id"] != "wsg:"+testGrant {
		t.Fatalf("accepted %v", a)
	}
	for _, v := range a {
		if s, ok := v.(string); ok && strings.Contains(s, "@") {
			t.Fatalf("the e-mail in the certificate id must not be kept: %v", a)
		}
	}
	if evs[1]["event"] != "ssh_session_closed" || evs[2]["event"] != "ssh_login_failed" || evs[2]["grant_id"] != testGrant {
		t.Fatalf("events %v", evs)
	}
}

func TestSshOutboxShipsOnceAndKeepsSecretsOut(t *testing.T) {
	e, _, _ := newSSHExec(t)
	mustConfigure(t, e)
	evs, done := e.SshOutbox()
	if len(evs) == 0 || evs[0]["id"] == nil || evs[0]["ts"] == nil {
		t.Fatalf("outbox %v", evs)
	}
	raw, _ := json.Marshal(evs)
	if strings.Contains(string(raw), "SSHKRL") || strings.Contains(string(raw), testKRL()) || strings.Contains(string(raw), "AAAA") {
		t.Fatal("no KRL or key material in events")
	}
	done()
	if again, _ := e.SshOutbox(); len(again) != 0 {
		t.Fatal("delivered events must not ship again")
	}
}
