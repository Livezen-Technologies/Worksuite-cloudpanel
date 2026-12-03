// release-sign: generate the agent release key, sign built agent binaries, verify a release (DEVOPS phase 1c).
// Run it on the operator's own machine, never on the panel host:
//
//	go run ./cmd/release-sign keygen -dir ~/secure/wscp-release-key
//	make VERSION=1.3.0 UPDATE_PUBLIC_KEY=$(cat ~/secure/wscp-release-key/release-ed25519.pub) all
//	go run ./cmd/release-sign sign -key ~/secure/wscp-release-key/release-ed25519.key -version 1.3.0 \
//	    -base https://panel.livezentech.com/agent/v1/download -dir dist
//	go run ./cmd/release-sign verify -pub "$(cat ~/secure/wscp-release-key/release-ed25519.pub)" -dir dist
//
// See docs/devops-agent/AGENT-SIGNING.md.
package main

import (
	"flag"
	"fmt"
	"os"

	"github.com/livezen-technologies/cloudpanel/agent/internal/release"
	"github.com/livezen-technologies/cloudpanel/agent/internal/update"
)

func main() {
	if len(os.Args) < 2 {
		usage()
	}
	switch os.Args[1] {
	case "keygen":
		fs := flag.NewFlagSet("keygen", flag.ExitOnError)
		dir := fs.String("dir", ".", "directory for release-ed25519.key and .pub")
		_ = fs.Parse(os.Args[2:])
		pub, err := release.Keygen(*dir)
		exit(err)
		fmt.Println("public key:", pub)
		fmt.Println("Keep release-ed25519.key offline and backed up; it never goes to the panel host.")
	case "sign":
		fs := flag.NewFlagSet("sign", flag.ExitOnError)
		key := fs.String("key", "", "release-ed25519.key")
		version := fs.String("version", "", "agent version x.y.z")
		base := fs.String("base", "", "https://<panel>/agent/v1/download")
		dir := fs.String("dir", "dist", "directory with dockermgr-agent-linux-* binaries")
		_ = fs.Parse(os.Args[2:])
		k, err := release.LoadKey(*key)
		exit(err)
		m, err := release.Sign(k, *dir, *version, *base)
		exit(err)
		fmt.Printf("signed %d binaries as %s with key %s → %s/release.json\n", len(m.Signature), m.Version, m.KeyID, *dir)
	case "verify":
		fs := flag.NewFlagSet("verify", flag.ExitOnError)
		pub := fs.String("pub", "", "base64 public key")
		dir := fs.String("dir", "dist", "directory with release.json and the binaries")
		_ = fs.Parse(os.Args[2:])
		pk, err := update.ParsePublicKey(*pub)
		exit(err)
		m, err := release.Verify(pk, *dir)
		exit(err)
		fmt.Printf("ok: %s, %d binaries, key %s\n", m.Version, len(m.Signature), m.KeyID)
	default:
		usage()
	}
}

func usage() {
	fmt.Fprintln(os.Stderr, "usage: release-sign keygen|sign|verify [flags]")
	os.Exit(2)
}

func exit(err error) {
	if err != nil {
		fmt.Fprintln(os.Stderr, "release-sign:", err)
		os.Exit(1)
	}
}
