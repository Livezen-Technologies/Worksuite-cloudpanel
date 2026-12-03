package stats

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/livezen-technologies/cloudpanel/agent/internal/docker"
)

func TestSample(t *testing.T) {
	d := t.TempDir()
	os.MkdirAll(filepath.Join(d, "net"), 0o755)
	os.WriteFile(filepath.Join(d, "meminfo"), []byte("MemTotal: 1000 kB\nMemAvailable: 250 kB\n"), 0o644)
	os.WriteFile(filepath.Join(d, "net/dev"), []byte("Inter-|\n face |\n    lo: 99 0 0 0 0 0 0 0 99 0 0 0 0 0 0 0\n  eth0: 100 0 0 0 0 0 0 0 200 0 0 0 0 0 0 0\n"), 0o644)
	os.WriteFile(filepath.Join(d, "stat"), []byte("cpu  100 0 100 800 0 0 0 0 0 0\n"), 0o644)
	s := &Sampler{ProcRoot: d, DiskPath: d}
	st := s.Sample()
	if st.RAMPct != 75 || st.NetRx != 100 || st.NetTx != 200 || st.CPUPct != 20 {
		t.Fatalf("%+v", st)
	}
	os.WriteFile(filepath.Join(d, "stat"), []byte("cpu  150 0 150 900 0 0 0 0 0 0\n"), 0o644)
	if st := s.Sample(); st.CPUPct != 50 {
		t.Fatalf("delta cpu %v", st.CPUPct)
	}
	if st.DiskPct <= 0 {
		t.Fatalf("disk %v", st.DiskPct)
	}
}

func TestInventory(t *testing.T) {
	mux := http.NewServeMux()
	j := func(v any) http.HandlerFunc {
		return func(w http.ResponseWriter, r *http.Request) { json.NewEncoder(w).Encode(v) }
	}
	mux.Handle("GET /containers/json", j([]map[string]any{{"Id": "c1", "Names": []string{"/web"}, "Image": "nginx", "State": "running", "Created": 1700000000, "Ports": []map[string]any{{"IP": "0.0.0.0", "PrivatePort": 80, "PublicPort": 8080, "Type": "tcp"}}}}))
	mux.Handle("GET /containers/c1/json", j(map[string]any{"Id": "c1", "State": map[string]any{"Health": map[string]any{"Status": "healthy"}}}))
	mux.Handle("GET /containers/c1/stats", j(map[string]any{
		"cpu_stats":    map[string]any{"cpu_usage": map[string]any{"total_usage": 300}, "system_cpu_usage": 2000, "online_cpus": 1},
		"precpu_stats": map[string]any{"cpu_usage": map[string]any{"total_usage": 100}, "system_cpu_usage": 1000},
		"memory_stats": map[string]any{"usage": 3 << 20, "stats": map[string]any{"inactive_file": 1 << 20}},
	}))
	mux.Handle("GET /images/json", j([]map[string]any{{"Id": "sha256:1", "RepoTags": []string{"nginx:1"}, "Size": 1 << 20}}))
	mux.Handle("GET /networks", j([]map[string]any{{"Id": "n1", "Name": "bridge", "Driver": "bridge"}}))
	mux.Handle("GET /volumes", j(map[string]any{"Volumes": []map[string]any{{"Name": "v1", "Driver": "local"}}}))
	srv := httptest.NewServer(mux)
	defer srv.Close()
	dc := &docker.Client{HTTP: srv.Client(), Base: srv.URL}
	inv, err := CollectInventory(context.Background(), dc)
	if err != nil {
		t.Fatal(err)
	}
	c := inv.Containers[0]
	if c.Name != "web" || c.Health != "healthy" || c.CPUPct != 20 || c.MemMB != 2 || c.Ports[0] != "0.0.0.0:8080->80/tcp" {
		t.Fatalf("%+v", c)
	}
	if len(inv.Images) != 1 || len(inv.Networks) != 1 || len(inv.Volumes) != 1 {
		t.Fatalf("%+v", inv)
	}
}

// A host whose data lives on a second array must report both filesystems, and
// report each array once: before per-mount reporting the panel showed only the
// root figure, so a node with 2.2 TB looked like it had 498 GB.
func TestDisksReportsEveryArrayOnce(t *testing.T) {
	d := t.TempDir()
	root := filepath.Join(d, "root")
	data := filepath.Join(d, "data")
	bind := filepath.Join(d, "bind")
	dkr := filepath.Join(d, "dockervol")
	for _, p := range []string{root, data, bind, dkr} {
		if err := os.MkdirAll(p, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	mounts := "proc /proc proc rw 0 0\n" +
		"tmpfs /run tmpfs rw 0 0\n" +
		"/dev/loop0 /snap/core squashfs ro 0 0\n" +
		"overlay /var/lib/docker/overlay2/abc/merged overlay rw 0 0\n" +
		"/dev/md3 " + root + " ext4 rw 0 0\n" +
		"/dev/md10 " + data + " ext4 rw 0 0\n" +
		"/dev/md3 " + bind + " ext4 rw 0 0\n" +
		"/dev/sdz /var/lib/docker/volumes ext4 rw 0 0\n"
	os.WriteFile(filepath.Join(d, "mounts"), []byte(mounts), 0o644)

	got := (&Sampler{ProcRoot: d}).Disks()
	if len(got) != 2 {
		t.Fatalf("want 2 filesystems, got %d: %+v", len(got), got)
	}
	devs := map[string]string{}
	for _, x := range got {
		if devs[x.Device] != "" {
			t.Fatalf("device %s reported twice", x.Device)
		}
		devs[x.Device] = x.Mount
		if x.SizeMB <= 0 || x.UsedPct < 0 || x.UsedPct > 100 {
			t.Fatalf("implausible %+v", x)
		}
		if x.FSType != "ext4" {
			t.Fatalf("fstype %q", x.FSType)
		}
	}
	if devs["/dev/md3"] == "" || devs["/dev/md10"] == "" {
		t.Fatalf("both arrays expected, got %v", devs)
	}
	if devs["/dev/md3"] == bind {
		t.Fatalf("the bind mount won over the real mount point")
	}
	// Largest first, so the panel can show the biggest array at a glance.
	if got[0].SizeMB < got[1].SizeMB {
		t.Fatalf("not sorted by size: %+v", got)
	}
}

func TestSampleCarriesDisks(t *testing.T) {
	d := t.TempDir()
	os.MkdirAll(filepath.Join(d, "net"), 0o755)
	os.WriteFile(filepath.Join(d, "meminfo"), []byte("MemTotal: 1000 kB\nMemAvailable: 250 kB\n"), 0o644)
	os.WriteFile(filepath.Join(d, "net/dev"), []byte(""), 0o644)
	os.WriteFile(filepath.Join(d, "stat"), []byte("cpu  100 0 100 800 0 0 0 0 0 0\n"), 0o644)
	os.WriteFile(filepath.Join(d, "mounts"), []byte("/dev/md3 "+d+" ext4 rw 0 0\n"), 0o644)
	if st := (&Sampler{ProcRoot: d, DiskPath: d}).Sample(); len(st.Disks) != 1 {
		t.Fatalf("disks not sampled: %+v", st.Disks)
	}
}

func TestUnescapeMount(t *testing.T) {
	if got := unescapeMount(`/mnt/my\040disk`); got != "/mnt/my disk" {
		t.Fatalf("got %q", got)
	}
	if got := unescapeMount("/mnt/plain"); got != "/mnt/plain" {
		t.Fatalf("got %q", got)
	}
}

// A one-shot stats answer has no precpu_stats: CPU comes from the previous
// sample this agent kept, and the first sample reads 0.
func TestCPUSinceUsesThePreviousSample(t *testing.T) {
	s := &docker.StatsSample{}
	s.CPUStats.CPUUsage.TotalUsage, s.CPUStats.SystemUsage, s.CPUStats.OnlineCPUs = 100, 1000, 1
	if got := cpuSince("x1", s); got != 0 {
		t.Fatalf("first sample %v", got)
	}
	s.CPUStats.CPUUsage.TotalUsage, s.CPUStats.SystemUsage = 300, 2000
	if got := round(cpuSince("x1", s)); got != 20 {
		t.Fatalf("second sample %v", got)
	}
}

// Stats are asked for one-shot, and a list Docker cannot answer goes out as
// null (the panel keeps the last one), never as an empty list.
func TestInventoryOneShotAndUnknownLists(t *testing.T) {
	mux := http.NewServeMux()
	oneShot := ""
	mux.HandleFunc("GET /containers/json", func(w http.ResponseWriter, r *http.Request) {
		json.NewEncoder(w).Encode([]map[string]any{{"Id": "c9", "Names": []string{"/web"}, "Image": "nginx", "State": "running", "Created": 1700000000}})
	})
	mux.HandleFunc("GET /containers/c9/json", func(w http.ResponseWriter, r *http.Request) {
		json.NewEncoder(w).Encode(map[string]any{"Id": "c9", "State": map[string]any{}})
	})
	mux.HandleFunc("GET /containers/c9/stats", func(w http.ResponseWriter, r *http.Request) {
		oneShot = r.URL.Query().Get("one-shot")
		json.NewEncoder(w).Encode(map[string]any{"memory_stats": map[string]any{"usage": 1 << 20}})
	})
	mux.HandleFunc("GET /images/json", func(w http.ResponseWriter, r *http.Request) { http.Error(w, "busy", 500) })
	mux.HandleFunc("GET /networks", func(w http.ResponseWriter, r *http.Request) { json.NewEncoder(w).Encode([]map[string]any{}) })
	mux.HandleFunc("GET /volumes", func(w http.ResponseWriter, r *http.Request) { http.Error(w, "busy", 500) })
	srv := httptest.NewServer(mux)
	defer srv.Close()
	dc := &docker.Client{HTTP: srv.Client(), Base: srv.URL}
	inv, err := CollectInventory(context.Background(), dc)
	if err != nil {
		t.Fatal(err)
	}
	if oneShot != "true" {
		t.Fatalf("one-shot=%q", oneShot)
	}
	if inv.Images != nil || inv.Volumes != nil || inv.Networks == nil {
		t.Fatalf("images %v volumes %v networks %v", inv.Images, inv.Volumes, inv.Networks)
	}
}

// DEVOPS 1c: a restart loop and an OOM kill are visible to the panel (restart count, exit code, OOMKilled).
func TestInventoryReportsRestartsExitCodeAndOOM(t *testing.T) {
	mux := http.NewServeMux()
	j := func(v any) http.HandlerFunc {
		return func(w http.ResponseWriter, r *http.Request) { json.NewEncoder(w).Encode(v) }
	}
	mux.Handle("GET /containers/json", j([]map[string]any{{"Id": "db1", "Names": []string{"/db-ent-pmm-db"}, "Image": "mariadb:11", "State": "restarting", "Created": 1700000000}}))
	mux.Handle("GET /containers/db1/json", j(map[string]any{"Id": "db1", "RestartCount": 7,
		"State": map[string]any{"Status": "restarting", "ExitCode": 137, "OOMKilled": true, "StartedAt": "2026-11-29T18:59:01.123456789Z", "FinishedAt": "0001-01-01T00:00:00Z"}}))
	mux.Handle("GET /images/json", j([]map[string]any{}))
	mux.Handle("GET /networks", j([]map[string]any{}))
	mux.Handle("GET /volumes", j(map[string]any{"Volumes": []map[string]any{}}))
	srv := httptest.NewServer(mux)
	defer srv.Close()
	inv, err := CollectInventory(context.Background(), &docker.Client{HTTP: srv.Client(), Base: srv.URL})
	if err != nil {
		t.Fatal(err)
	}
	c := inv.Containers[0]
	if c.RestartCount == nil || *c.RestartCount != 7 || c.ExitCode == nil || *c.ExitCode != 137 || c.OOMKilled == nil || !*c.OOMKilled {
		t.Fatalf("%+v", c)
	}
	if c.StartedAt != "2026-11-29T18:59:01Z" || c.FinishedAt != "" {
		t.Fatalf("times %q %q", c.StartedAt, c.FinishedAt)
	}
}

// Agent 1.66: an exited one-shot reports its exit code, finish time and restart policy, and an empty Docker policy
// is sent as "no" (so the panel can resolve "exited 0, never restarted" instead of reading the policy as unknown).
func TestInventoryReportsExitCodeAndRestartPolicyOfAStoppedContainer(t *testing.T) {
	mux := http.NewServeMux()
	j := func(v any) http.HandlerFunc {
		return func(w http.ResponseWriter, r *http.Request) { json.NewEncoder(w).Encode(v) }
	}
	mux.Handle("GET /containers/json", j([]map[string]any{
		{"Id": "a1", "Names": []string{"/goofy_lalande"}, "Image": "alpine:3", "State": "exited", "Created": 1700000000},
		{"Id": "b2", "Names": []string{"/onlyoffice"}, "Image": "onlyoffice/documentserver", "State": "exited", "Created": 1700000000},
	}))
	mux.Handle("GET /containers/a1/json", j(map[string]any{"Id": "a1", "RestartCount": 0,
		"State":      map[string]any{"Status": "exited", "ExitCode": 0, "OOMKilled": false, "StartedAt": "2026-12-01T10:00:00Z", "FinishedAt": "2026-12-01T10:00:05.5Z"},
		"HostConfig": map[string]any{"RestartPolicy": map[string]any{"Name": ""}}}))
	mux.Handle("GET /containers/b2/json", j(map[string]any{"Id": "b2", "RestartCount": 3,
		"State":      map[string]any{"Status": "exited", "ExitCode": 143, "OOMKilled": false, "StartedAt": "2026-12-01T09:00:00Z", "FinishedAt": "2026-12-01T11:00:00Z"},
		"HostConfig": map[string]any{"RestartPolicy": map[string]any{"Name": "unless-stopped"}}}))
	mux.Handle("GET /images/json", j([]map[string]any{}))
	mux.Handle("GET /networks", j([]map[string]any{}))
	mux.Handle("GET /volumes", j(map[string]any{"Volumes": []map[string]any{}}))
	srv := httptest.NewServer(mux)
	defer srv.Close()
	inv, err := CollectInventory(context.Background(), &docker.Client{HTTP: srv.Client(), Base: srv.URL})
	if err != nil {
		t.Fatal(err)
	}
	byName := map[string]int{}
	for i, c := range inv.Containers {
		byName[c.Name] = i
	}
	a := inv.Containers[byName["goofy_lalande"]]
	if a.ExitCode == nil || *a.ExitCode != 0 || a.OOMKilled == nil || *a.OOMKilled || a.RestartCount == nil || *a.RestartCount != 0 {
		t.Fatalf("one-shot %+v", a)
	}
	if a.RestartPolicy != "no" || a.FinishedAt != "2026-12-01T10:00:05Z" {
		t.Fatalf("one-shot policy %q finished %q", a.RestartPolicy, a.FinishedAt)
	}
	b := inv.Containers[byName["onlyoffice"]]
	if b.ExitCode == nil || *b.ExitCode != 143 || b.RestartPolicy != "unless-stopped" || b.RestartCount == nil || *b.RestartCount != 3 {
		t.Fatalf("service %+v", b)
	}
	// The wire format: the fields are present for an exit code of 0 and OOMKilled false (pointers, not omitted).
	raw, _ := json.Marshal(a)
	for _, k := range []string{`"exit_code":0`, `"oom_killed":false`, `"restart_count":0`, `"restart_policy":"no"`, `"finished_at":"2026-12-01T10:00:05Z"`} {
		if !strings.Contains(string(raw), k) {
			t.Fatalf("payload %s lacks %s", raw, k)
		}
	}
}

func TestRestartPolicyName(t *testing.T) {
	for in, want := range map[string]string{"": "no", " ": "no", "no": "no", "always": "always", "on-failure": "on-failure", "unless-stopped": "unless-stopped"} {
		if got := restartPolicyName(in); got != want {
			t.Fatalf("%q → %q, want %q", in, got, want)
		}
	}
}
