// Package release signs agent releases (DEVOPS phase 1c). The private key never goes near the panel host: an
// operator generates it once on their own machine (Keygen), builds the agent with the public key compiled in
// (make UPDATE_PUBLIC_KEY=…), signs the built binaries (Sign) and publishes release.json beside them. The agent
// verifies the ed25519 signature over the binary bytes before it swaps itself (internal/update).
package release

import (
	"crypto/ed25519"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
)

// Manifest is release.json, the shape the panel's ServerService::updatePayload() reads.
type Manifest struct {
	Version   string            `json:"version"`
	URL       map[string]string `json:"url"`
	SHA256    map[string]string `json:"sha256"`
	Signature map[string]string `json:"signature"`
	KeyID     string            `json:"key_id"`
}

var (
	reVersion = regexp.MustCompile(`^[0-9]+\.[0-9]+\.[0-9]+$`)
	reBinary  = regexp.MustCompile(`^dockermgr-agent-linux-(amd64|arm64)$`)
)

// Keygen writes <dir>/release-ed25519.key (the 64-byte private key, base64, mode 0600) and
// <dir>/release-ed25519.pub (the public key, base64). It refuses to overwrite an existing key.
func Keygen(dir string) (pub string, err error) {
	keyPath := filepath.Join(dir, "release-ed25519.key")
	if _, err := os.Stat(keyPath); err == nil {
		return "", fmt.Errorf("%s exists: refusing to overwrite a release key", keyPath)
	}
	pk, sk, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		return "", err
	}
	if err := os.WriteFile(keyPath, []byte(base64.StdEncoding.EncodeToString(sk)+"\n"), 0o600); err != nil {
		return "", err
	}
	pub = base64.StdEncoding.EncodeToString(pk)
	return pub, os.WriteFile(filepath.Join(dir, "release-ed25519.pub"), []byte(pub+"\n"), 0o644)
}

// LoadKey reads a private key written by Keygen.
func LoadKey(path string) (ed25519.PrivateKey, error) {
	st, err := os.Stat(path)
	if err != nil {
		return nil, err
	}
	if st.Mode().Perm()&0o077 != 0 {
		return nil, fmt.Errorf("%s is readable by others (mode %o): chmod 600 it", path, st.Mode().Perm())
	}
	b, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	raw, err := base64.StdEncoding.DecodeString(strings.TrimSpace(string(b)))
	if err != nil || len(raw) != ed25519.PrivateKeySize {
		return nil, errors.New("not an ed25519 private key written by keygen")
	}
	return ed25519.PrivateKey(raw), nil
}

// KeyID is a short fingerprint of a public key, so a manifest says which key signed it.
func KeyID(pub ed25519.PublicKey) string {
	h := sha256.Sum256(pub)
	return hex.EncodeToString(h[:6])
}

// Sign hashes and signs every dockermgr-agent-linux-<arch> binary in dir and writes dir/release.json.
func Sign(key ed25519.PrivateKey, dir, version, downloadBase string) (*Manifest, error) {
	if !reVersion.MatchString(version) {
		return nil, fmt.Errorf("version %q is not x.y.z", version)
	}
	if !strings.HasPrefix(downloadBase, "https://") {
		return nil, errors.New("the download base must be an https:// URL")
	}
	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil, err
	}
	m := &Manifest{Version: version, URL: map[string]string{}, SHA256: map[string]string{}, Signature: map[string]string{},
		KeyID: KeyID(key.Public().(ed25519.PublicKey))}
	names := []string{}
	for _, e := range entries {
		if reBinary.MatchString(e.Name()) {
			names = append(names, e.Name())
		}
	}
	sort.Strings(names)
	if len(names) == 0 {
		return nil, fmt.Errorf("no dockermgr-agent-linux-<arch> binaries in %s", dir)
	}
	for _, n := range names {
		arch := reBinary.FindStringSubmatch(n)[1]
		data, err := os.ReadFile(filepath.Join(dir, n))
		if err != nil {
			return nil, err
		}
		sum := sha256.Sum256(data)
		m.SHA256[arch] = hex.EncodeToString(sum[:])
		m.Signature[arch] = base64.StdEncoding.EncodeToString(ed25519.Sign(key, data))
		m.URL[arch] = strings.TrimRight(downloadBase, "/") + "/" + n
	}
	b, err := json.MarshalIndent(m, "", "  ")
	if err != nil {
		return nil, err
	}
	return m, os.WriteFile(filepath.Join(dir, "release.json"), append(b, '\n'), 0o644)
}

// Verify checks every binary in dir against dir/release.json with the public key: what the agent will check.
func Verify(pub ed25519.PublicKey, dir string) (*Manifest, error) {
	b, err := os.ReadFile(filepath.Join(dir, "release.json"))
	if err != nil {
		return nil, err
	}
	var m Manifest
	if err := json.Unmarshal(b, &m); err != nil {
		return nil, fmt.Errorf("release.json: %w", err)
	}
	if len(m.Signature) == 0 {
		return nil, errors.New("release.json carries no signature")
	}
	for arch, sig := range m.Signature {
		data, err := os.ReadFile(filepath.Join(dir, "dockermgr-agent-linux-"+arch))
		if err != nil {
			return nil, err
		}
		raw, err := base64.StdEncoding.DecodeString(sig)
		if err != nil || !ed25519.Verify(pub, data, raw) {
			return nil, fmt.Errorf("%s: the signature does not verify with this key", arch)
		}
		sum := sha256.Sum256(data)
		if m.SHA256[arch] != hex.EncodeToString(sum[:]) {
			return nil, fmt.Errorf("%s: sha256 differs from release.json", arch)
		}
	}
	return &m, nil
}
