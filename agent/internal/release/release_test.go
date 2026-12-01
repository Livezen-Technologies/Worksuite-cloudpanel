package release

import (
	"context"
	"crypto/ed25519"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/livezen-technologies/cloudpanel/agent/internal/update"
)

// The whole chain: keygen → sign → verify → the agent's own updater accepts it, and refuses a tampered binary.
func TestKeygenSignVerifyAndTheUpdaterAccepts(t *testing.T) {
	keyDir, dist := t.TempDir(), t.TempDir()
	pubB64, err := Keygen(keyDir)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := Keygen(keyDir); err == nil {
		t.Fatal("keygen must refuse to overwrite a key")
	}
	if st, _ := os.Stat(filepath.Join(keyDir, "release-ed25519.key")); st.Mode().Perm() != 0o600 {
		t.Fatalf("key mode %o", st.Mode().Perm())
	}
	bin := []byte("#!/bin/sh\necho 1.3.0\n")
	if err := os.WriteFile(filepath.Join(dist, "dockermgr-agent-linux-amd64"), bin, 0o755); err != nil {
		t.Fatal(err)
	}
	key, err := LoadKey(filepath.Join(keyDir, "release-ed25519.key"))
	if err != nil {
		t.Fatal(err)
	}
	if _, err := Sign(key, dist, "1.3", "https://panel.test/agent/v1/download"); err == nil {
		t.Fatal("a non x.y.z version must be refused")
	}
	m, err := Sign(key, dist, "1.3.0", "https://panel.test/agent/v1/download")
	if err != nil {
		t.Fatal(err)
	}
	if m.URL["amd64"] != "https://panel.test/agent/v1/download/dockermgr-agent-linux-amd64" || m.Signature["amd64"] == "" || m.SHA256["amd64"] == "" {
		t.Fatalf("%+v", m)
	}
	pub, err := update.ParsePublicKey(pubB64)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := Verify(pub, dist); err != nil {
		t.Fatal(err)
	}

	// The agent's updater accepts exactly this signature.
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.Write(bin) }))
	defer srv.Close()
	target := filepath.Join(t.TempDir(), "dockermgr-agent")
	if err := os.WriteFile(target, []byte("old"), 0o755); err != nil {
		t.Fatal(err)
	}
	u := &update.Updater{PublicKey: pub, BinaryPath: target, HTTP: srv.Client(), HealthCheck: func(context.Context, string) error { return nil }}
	if err := u.Apply(context.Background(), srv.URL, m.Signature["amd64"], m.SHA256["amd64"]); err != nil {
		t.Fatalf("the updater refused a good release: %v", err)
	}

	// Another key, or a changed binary, is refused.
	otherPub, _, _ := ed25519.GenerateKey(nil)
	if _, err := Verify(otherPub, dist); err == nil {
		t.Fatal("verify with the wrong key must fail")
	}
	if err := os.WriteFile(filepath.Join(dist, "dockermgr-agent-linux-amd64"), append(bin, '#'), 0o755); err != nil {
		t.Fatal(err)
	}
	if _, err := Verify(pub, dist); err == nil || !strings.Contains(err.Error(), "does not verify") {
		t.Fatalf("a tampered binary must fail: %v", err)
	}
}

func TestLoadKeyRefusesAWorldReadableKey(t *testing.T) {
	dir := t.TempDir()
	if _, err := Keygen(dir); err != nil {
		t.Fatal(err)
	}
	p := filepath.Join(dir, "release-ed25519.key")
	if err := os.Chmod(p, 0o644); err != nil {
		t.Fatal(err)
	}
	if _, err := LoadKey(p); err == nil {
		t.Fatal("a readable key must be refused")
	}
}
