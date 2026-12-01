package executor

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"os/exec"
	"path/filepath"
	"sort"
	"strings"
	"syscall"
	"time"
)

// DEVOPS phase 1c (agent 1.3.0): two read-only commands for the panel's DevOps checks and MCP tools.
//
//   host.disk_usage  the largest directories under a fixed list of roots (sizes only, never file contents),
//                    so "the disk is filling" comes with "and this is what grows" (the Download Center's
//                    /var/backups on 2026-11-22).
//   app.probe        one probe from a catalogue compiled into the agent, run in a container with a fixed argv
//                    as a fixed non-root user. The panel names the probe; it cannot send a command. This is how
//                    the panel asks a WorkSuite container `spark migrate:pending --json` without cron.exec.

// DiskUsageRoots are the only places host.disk_usage may measure.
var DiskUsageRoots = []string{"/var/backups", "/var/lib/docker", "/var/log", "/opt", "/srv", "/var/www", "/home", "/tmp"}

// Probe is one entry of the fixed catalogue.
type Probe struct {
	User    string
	WorkDir string
	Argv    []string
	Timeout time.Duration
}

// Probes is the whole catalogue. Adding a probe means a new agent release, reviewed like any other code.
var Probes = map[string]Probe{
	"worksuite.migrate_pending":   {User: "www-data", WorkDir: "/var/www/html", Argv: []string{"php", "spark", "migrate:pending", "--json"}, Timeout: 2 * time.Minute},
	"worksuite.enterprise_status": {User: "www-data", WorkDir: "/var/www/html", Argv: []string{"php", "spark", "enterprise:status", "--json"}, Timeout: 2 * time.Minute},
	"php.version":                 {User: "nobody", WorkDir: "/", Argv: []string{"php", "-v"}, Timeout: 30 * time.Second},
}

type diskUsagePayload struct {
	Roots []string `json:"roots"`
	Depth int      `json:"depth"`
	Top   int      `json:"top"`
}

type dirSize struct {
	Path   string  `json:"path"`
	SizeMB float64 `json:"size_mb"`
}

// maxDiskEntries bounds one walk so a root with millions of small files cannot hold the agent.
const maxDiskEntries = 2_000_000

func (e *Executor) diskUsage(ctx context.Context, raw json.RawMessage) (any, error) {
	var p diskUsagePayload
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.Depth <= 0 || p.Depth > 3 {
		p.Depth = 2
	}
	if p.Top <= 0 || p.Top > 50 {
		p.Top = 15
	}
	roots := p.Roots
	if len(roots) == 0 {
		roots = DiskUsageRoots
	}
	for _, r := range roots {
		if !allowedRoot(r) {
			return nil, fmt.Errorf("root %q is not one host.disk_usage may measure", r)
		}
	}
	cctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	defer cancel()

	out := make([]map[string]any, 0, len(roots))
	for _, root := range roots {
		res, err := measure(cctx, root, p.Depth, p.Top)
		if errors.Is(err, fs.ErrNotExist) {
			continue
		}
		if err != nil {
			out = append(out, map[string]any{"root": root, "error": err.Error()})
			continue
		}
		out = append(out, res)
	}
	return map[string]any{"roots": out}, nil
}

func allowedRoot(r string) bool {
	if r == "" || !filepath.IsAbs(r) || filepath.Clean(r) != r {
		return false
	}
	for _, a := range DiskUsageRoots {
		if r == a {
			return true
		}
	}
	return false
}

// measure sums file sizes under root, per directory down to depth, on root's own filesystem, never following
// symlinks. It reports the largest directories and whether the walk was cut short.
func measure(ctx context.Context, root string, depth, top int) (map[string]any, error) {
	st, err := os.Lstat(root)
	if err != nil {
		return nil, err
	}
	if !st.IsDir() {
		return nil, fmt.Errorf("%s is not a directory", root)
	}
	dev := deviceOf(st)
	sizes := map[string]int64{}
	var total int64
	entries := 0
	truncated := false
	walkErr := filepath.WalkDir(root, func(path string, d fs.DirEntry, err error) error {
		if err != nil {
			return nil // unreadable entries are skipped, not fatal
		}
		if ctx.Err() != nil || entries >= maxDiskEntries {
			truncated = true
			return filepath.SkipAll
		}
		entries++
		if d.Type()&fs.ModeSymlink != 0 {
			return nil
		}
		info, err := d.Info()
		if err != nil {
			return nil
		}
		if d.IsDir() {
			if path != root && deviceOf(info) != dev {
				return filepath.SkipDir // another filesystem mounted inside
			}
			return nil
		}
		if !info.Mode().IsRegular() {
			return nil
		}
		n := allocated(info)
		total += n
		rel, _ := filepath.Rel(root, filepath.Dir(path))
		parts := []string{}
		if rel != "." {
			parts = strings.Split(rel, string(filepath.Separator))
		}
		for i := 1; i <= depth && i <= len(parts); i++ {
			sizes[filepath.Join(append([]string{root}, parts[:i]...)...)] += n
		}
		return nil
	})
	if walkErr != nil {
		return nil, walkErr
	}
	list := make([]dirSize, 0, len(sizes))
	for p, n := range sizes {
		list = append(list, dirSize{Path: p, SizeMB: round1(float64(n) / (1 << 20))})
	}
	sort.Slice(list, func(i, j int) bool {
		if list[i].SizeMB != list[j].SizeMB {
			return list[i].SizeMB > list[j].SizeMB
		}
		return list[i].Path < list[j].Path
	})
	if len(list) > top {
		list = list[:top]
	}
	return map[string]any{"root": root, "total_mb": round1(float64(total) / (1 << 20)), "largest": list, "entries": entries, "truncated": truncated}, nil
}

func deviceOf(fi fs.FileInfo) uint64 {
	if s, ok := fi.Sys().(*syscall.Stat_t); ok {
		return uint64(s.Dev) //nolint:unconvert // int32 on darwin, uint64 on linux
	}
	return 0
}

// allocated is the space a file takes on disk (sparse files and Docker's overlay layers count what they use).
func allocated(fi fs.FileInfo) int64 {
	if s, ok := fi.Sys().(*syscall.Stat_t); ok && s.Blocks > 0 {
		return int64(s.Blocks) * 512
	}
	return fi.Size()
}

func round1(v float64) float64 { return float64(int64(v*10+0.5)) / 10 }

type probePayload struct {
	Container string `json:"container"`
	Probe     string `json:"probe"`
}

func (e *Executor) appProbe(ctx context.Context, raw json.RawMessage) (any, error) {
	var p probePayload
	// Strict: a probe takes a container and a probe name, nothing else (no command can ride along).
	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&p); err != nil {
		return nil, fmt.Errorf("invalid payload: %w", err)
	}
	if !reRef.MatchString(p.Container) {
		return nil, errors.New("invalid container name")
	}
	pr, ok := Probes[p.Probe]
	if !ok {
		names := make([]string, 0, len(Probes))
		for k := range Probes {
			names = append(names, k)
		}
		sort.Strings(names)
		return nil, fmt.Errorf("unknown probe %q (known: %s)", p.Probe, strings.Join(names, ", "))
	}
	args := append([]string{"exec", "-u", pr.User, "-w", pr.WorkDir, p.Container}, pr.Argv...)
	cctx, cancel := context.WithTimeout(ctx, pr.Timeout)
	defer cancel()
	started := time.Now()
	out, err := e.Run(cctx, "", nil, "docker", args...)
	res := map[string]any{"probe": p.Probe, "exit_code": 0, "output": tailString(string(out), 64<<10), "duration_ms": time.Since(started).Milliseconds()}
	if err != nil {
		var exit *exec.ExitError
		switch {
		case errors.Is(cctx.Err(), context.DeadlineExceeded):
			res["exit_code"] = 124
			res["timed_out"] = true
		case errors.As(err, &exit):
			res["exit_code"] = exit.ExitCode()
		default:
			return nil, err
		}
	}
	return res, nil
}
