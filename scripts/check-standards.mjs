#!/usr/bin/env node
/**
 * WorkSuite UI development standards check.
 *
 *   node scripts/check-standards.mjs                 # this repository (fails CI on violations)
 *   node scripts/check-standards.mjs ../worksuite-desktop/src --report   # migration report for an app
 *
 * Rules (from the WorkSuite UI mandatory standards):
 *   raw-hex          No hardcoded hex colors in components; use semantic tokens.
 *   raw-palette      No raw Tailwind palette classes (bg-blue-600, text-gray-500…); use bg-primary, text-fg-muted…
 *   icon-library     Lucide (through @worksuite/icons) is the only icon set.
 *   hardcoded-url    No hardcoded WorkSuite application URLs; use the application registry.
 *   local-auth       No app-local login endpoints; sign in through OneAuth.
 *
 * UI-kit rules (opt-in with `--kit`; ported from WorkSuite Enterprise's uiKit.ratchet.mjs, see documentation/enterprise-port.md):
 *   browser-dialog   window.alert / confirm / prompt; use ConfirmDialog or Modal.
 *   native-date      <input type="date|datetime-local|time|month|week">; use DateField.
 *   tiny-text        text-[9px] … text-[11.5px]; text people read is text-xs or larger.
 *   focus-ring       focus:ring-*; use the kit's focus-visible outline.
 *   button-classes   hand-rolled BTN* class-string constants; use Button or buttonClasses().
 *   arbitrary-colour bg-[#…], text-[rgb(…)] and the like; use semantic tokens.
 *   hand-overlay     "fixed inset-0" overlays; use Modal or Drawer.
 *
 * Suppress a deliberate exception with a `ws-standards-ignore` comment on (or just above) the line, or wrap a
 * block in `ws-standards-ignore-start` … `ws-standards-ignore-end` (e.g. third-party brand marks).
 */
import { readdirSync, readFileSync, statSync } from "node:fs";
import { extname, join, relative } from "node:path";

const args = process.argv.slice(2);
const report = args.includes("--report");
const kit = args.includes("--kit");
const roots = args.filter((a) => !a.startsWith("--"));
const targets = roots.length ? roots : ["packages", "adapters/alpinejs/src", "adapters/react/src", "adapters/tauri/src", "adapters/pwa/src", "templates", "storybook/stories"];

const EXT = new Set([".ts", ".tsx", ".js", ".jsx", ".css", ".vue", ".php"]);
const SKIP_DIRS = new Set(["node_modules", "dist", "vendor", "storybook-static", ".git", "coverage", "build", "out"]);
const SKIP_FILES = [/\.test\.[tj]sx?$/, /\.spec\.[tj]sx?$/, /\.d\.ts$/, /\.min\.(js|css)$/];

/** Files that legitimately define raw values. */
const ALLOW = [/packages\/design-tokens\/src\//, /packages\/design-tokens\/scripts\//];

const PALETTE = "slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose";
const rules = [
  { id: "raw-hex", re: /#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b(?![\w-])/g, test: (line) => /(["'`(:\s])#[0-9a-fA-F]{3,8}\b/.test(line) && !/(href|id|url|anchor|#\/|&#)/i.test(line.match(/.{0,12}#[0-9a-fA-F]{3,8}/)?.[0] ?? "") },
  { id: "raw-palette", re: new RegExp(`\\b(?:bg|text|border|ring|fill|stroke|from|to|via|outline|divide|placeholder|accent|caret|decoration|shadow)-(?:${PALETTE})-(?:50|[1-9]00|950)\\b`, "g") },
  { id: "icon-library", re: /from\s+["'](?:@heroicons\/react[^"']*|react-icons[^"']*|@hugeicons\/[^"']*|@tabler\/icons-react|@fortawesome\/[^"']*|lucide-react)["']/g },
  { id: "hardcoded-url", re: /https?:\/\/(?!auth\.worksuitecloud\.com)[a-z0-9-]+\.worksuitecloud\.com[^\s"'`)]*/g },
  { id: "local-auth", re: /["'`]\/(?:api\/)?auth\/(?:login|register|mfa|passkeys?)["'`]/g },
];

/** Enterprise's UI-kit ratchets, opt-in: they flag patterns the shared components replace. */
const kitRules = [
  { id: "browser-dialog", re: /\bwindow\.(?:alert|confirm|prompt)\(/g },
  { id: "native-date", re: /<input\b(?:=>|[^>])*?\btype=(?:"|'|\{\s*['"])(?:date|datetime-local|time|month|week)\b/g },
  { id: "tiny-text", re: /\btext-\[(?:9|9\.5|10|10\.5|11|11\.5)px\]/g },
  { id: "focus-ring", re: /\bfocus:ring-/g },
  { id: "button-classes", re: /\b(?:const|let)\s+BTN(?:_[A-Z0-9_]+)?\s*=\s*['"`]/g },
  { id: "arbitrary-colour", re: /(?<![\w-])[a-z-]+-\[(?:#|rgba?\(|hsla?\(|oklch\()[^\]]*\]/g },
  { id: "hand-overlay", re: /\bfixed inset-0\b/g },
];
if (kit) rules.push(...kitRules);

/** lucide-react is allowed inside @worksuite/icons only. */
const ruleAllowed = (id, file) => (id === "icon-library" && file.includes("packages/icons/")) || ALLOW.some((r) => r.test(file));

function* walk(dir) {
  let st;
  try {
    st = statSync(dir);
  } catch {
    return;
  }
  if (st.isFile()) {
    yield dir;
    return;
  }
  for (const name of readdirSync(dir)) {
    if (SKIP_DIRS.has(name)) continue;
    const p = join(dir, name);
    const s = statSync(p);
    if (s.isDirectory()) yield* walk(p);
    else if (EXT.has(extname(name)) && !SKIP_FILES.some((r) => r.test(name))) yield p;
  }
}

const findings = [];
const counts = Object.fromEntries(rules.map((r) => [r.id, 0]));
for (const target of targets) {
  for (const file of walk(target)) {
    const rel = relative(process.cwd(), file);
    const text = readFileSync(file, "utf8");
    const fileIgnored = /ws-standards-ignore-file/.test(text.slice(0, 400));
    if (fileIgnored) continue;
    const lines = text.split("\n");
    let inBlock = false;
    lines.forEach((line, i) => {
      if (/ws-standards-ignore-start/.test(line)) inBlock = true;
      if (/ws-standards-ignore-end/.test(line)) inBlock = false;
      if (inBlock || /ws-standards-ignore/.test(line) || /ws-standards-ignore(?!-)/.test(lines[i - 1] ?? "")) return;
      for (const rule of rules) {
        if (ruleAllowed(rule.id, rel)) continue;
        const matches = line.match(rule.re);
        if (!matches) continue;
        if (rule.test && !rule.test(line)) continue;
        counts[rule.id] += matches.length;
        if (findings.length < 400) findings.push(`${rel}:${i + 1}  ${rule.id}  ${matches[0]}`);
      }
    });
  }
}

const total = Object.values(counts).reduce((a, b) => a + b, 0);
if (report) {
  console.log(`WorkSuite UI standards report for ${targets.join(", ")}`);
  for (const [id, n] of Object.entries(counts)) console.log(`  ${id.padEnd(16)} ${n}`);
  console.log(`  ${"total".padEnd(16)} ${total}`);
  if (args.includes("--verbose")) console.log(findings.join("\n"));
  process.exit(0);
}
if (total) {
  console.error(findings.join("\n"));
  console.error(`\n${total} standards violation(s). See documentation/standards.md.`);
  process.exit(1);
}
console.log("WorkSuite UI standards: no violations.");
