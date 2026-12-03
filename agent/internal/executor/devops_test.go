package executor

import (
	"context"
	"encoding/json"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

func TestAppProbeRunsOnlyCataloguedArgvAsAFixedUser(t *testing.T) {
	var got []string
	fail := false
	e := &Executor{Run: func(_ context.Context, _ string, _ []string, name string, args ...string) ([]byte, error) {
		got = append([]string{name}, args...)
		if fail {
			return []byte(`{"status":"pending","pending":29}`), exec.Command("sh", "-c", "exit 1").Run()
		}
		return []byte(`{"status":"ok","pending":0}`), nil
	}}
	out, err := e.appProbe(context.Background(), json.RawMessage(`{"container":"app-ent-pmm","probe":"worksuite.migrate_pending"}`))
	if err != nil || out.(map[string]any)["exit_code"] != 0 {
		t.Fatalf("%v %v", out, err)
	}
	if strings.Join(got, " ") != "docker exec -u www-data -w /var/www/html app-ent-pmm php spark migrate:pending --json" {
		t.Fatalf("argv %v", got)
	}
	fail = true
	out, err = e.appProbe(context.Background(), json.RawMessage(`{"container":"app-ent-pmm","probe":"worksuite.migrate_pending"}`))
	if err != nil || out.(map[string]any)["exit_code"] != 1 || !strings.Contains(out.(map[string]any)["output"].(string), `"pending":29`) {
		t.Fatalf("pending migrations are a result: %v %v", out, err)
	}
	for _, bad := range []string{
		`{"container":"app","probe":"sh"}`,
		`{"container":"app","probe":"worksuite.migrate_pending; rm -rf /"}`,
		`{"container":"app;id","probe":"php.version"}`,
		`{"container":"app","probe":"php.version","command":"id"}`,
	} {
		got = nil
		if _, err := e.appProbe(context.Background(), json.RawMessage(bad)); err == nil {
			t.Errorf("%s must be refused", bad)
		}
		if got != nil {
			t.Errorf("%s ran %v", bad, got)
		}
	}
}

func TestDiskUsageRefusesRootsOutsideTheList(t *testing.T) {
	e := &Executor{}
	for _, bad := range []string{`{"roots":["/"]}`, `{"roots":["/etc"]}`, `{"roots":["/var/backups/../../etc"]}`, `{"roots":["var/log"]}`} {
		if _, err := e.diskUsage(context.Background(), json.RawMessage(bad)); err == nil {
			t.Errorf("%s must be refused", bad)
		}
	}
}

func TestMeasureFindsTheLargestDirectoryAndStaysOutOfSymlinks(t *testing.T) {
	root := t.TempDir()
	write := func(rel string, n int) {
		p := filepath.Join(root, rel)
		if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, make([]byte, n), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	write("update-center/packages-2026-11-21.tar.gz", 3<<20)
	write("update-center/packages-2026-11-22.tar.gz", 3<<20)
	write("lic-manager/db.sql.gz", 1<<20)
	outside := t.TempDir()
	if err := os.WriteFile(filepath.Join(outside, "huge"), make([]byte, 8<<20), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(outside, filepath.Join(root, "link")); err != nil {
		t.Fatal(err)
	}

	res, err := measure(context.Background(), root, 2, 10)
	if err != nil {
		t.Fatal(err)
	}
	largest := res["largest"].([]dirSize)
	if len(largest) < 2 || largest[0].Path != filepath.Join(root, "update-center") || largest[0].SizeMB < 5.9 {
		t.Fatalf("largest %+v", largest)
	}
	if res["total_mb"].(float64) > 7.5 {
		t.Fatalf("the symlinked directory was counted: %v", res["total_mb"])
	}
}
