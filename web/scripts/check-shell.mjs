#!/usr/bin/env node
// Keeps CloudPanel on the shared WorkSuite UI shell: no app-local header, sidebar, launcher, user menu,
// command palette or theme toggle, no other icon library, and no @worksuite/admin-shell.
// Colour rules (raw hex, Tailwind palette classes) are not enforced yet: see the baseline in docs/design-system.md.
import { readdirSync, readFileSync, statSync } from "node:fs";
import { join, relative } from "node:path";

const root = new URL("../src/", import.meta.url).pathname;
const rules = [
  [/from\s+["'](lucide-react|@heroicons\/[^"']+|react-icons[^"']*|@fortawesome\/[^"']+)["']/, "import icons from @worksuite/react (Icons), not directly from an icon library"],
  [/from\s+["']@worksuite\/admin-shell["']/, "@worksuite/admin-shell is replaced by @worksuite/react (AppShell)"],
  [/\b(function|const|class)\s+(Shell|AppLauncher|Launcher|GlobalHeader|TopBar|Header|Sidebar|SideNav|Rail|UserMenu|NotificationBell|CommandPalette|ThemeToggle|LoginPage|SignIn(Page|Form|Screen)?)\b/, "use the shared AppShell / auth-ui component instead of an app-local one"],
  [/from\s+["'][.\/]+(lib\/)?theme["']|["']dmp\.theme["']|["']lz-site-theme["']/, "the theme comes from the WorkSuite ThemeProvider (header and user menu), not an app-local toggle"],
];
const files = [];
const walk = (d) => readdirSync(d).forEach((f) => { const p = join(d, f); statSync(p).isDirectory() ? walk(p) : /\.(tsx?|css)$/.test(f) && files.push(p); });
walk(root);
let failures = 0;
for (const f of files) {
  readFileSync(f, "utf8").split("\n").forEach((line, i) => {
    for (const [re, msg] of rules) {
      if (re.test(line)) {
        failures++;
        console.error(`${relative(root, f)}:${i + 1}: ${msg}\n    ${line.trim()}`);
      }
    }
  });
}
// WorkSuite UI 0.3.0: the app must render the shared @worksuite/react AppShell (its layouts import it).
const shellUsers = files.filter((f) => /import\s*\{[^}]*AppShell[^}]*\}\s*from\s*["']@worksuite\/react["']/.test(readFileSync(f, "utf8")));
if (!shellUsers.length) {
  failures++;
  console.error("no file imports AppShell from @worksuite/react: the app must use the shared WorkSuite UI shell");
}
if (failures) {
  console.error(`\n${failures} shell consistency problem(s).`);
  process.exit(1);
}
console.log(`check-shell: ${files.length} files on the shared WorkSuite shell`);
