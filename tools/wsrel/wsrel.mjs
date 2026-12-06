#!/usr/bin/env node
/**
 * wsrel: the WorkSuite release tool.
 *
 * One file, Node >= 18, no dependencies. The source of truth is
 * Livezen-Technologies/worksuite-devstack, packages/wsrel/wsrel.mjs; repositories vendor it unchanged as
 * tools/wsrel/wsrel.mjs. Documentation: packages/wsrel/README.md. Schemas: packages/wsrel/schema/.
 *
 * Commands: status, bump, changelog, roadmap, gate, verify-deploy, record-deploy, manifest, check,
 * tests-touched, secret-scan, seed. Exit codes: 0 ok, 1 a check failed, 2 usage or configuration error.
 */
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

export const WSREL_VERSION = '1.1.0';
export const CONFIG_FILE = 'release.config.json';
export const SCHEMA_VERSION = 1;
export const EXIT = Object.freeze({ OK: 0, FAILED: 1, USAGE: 2 });

export class WsrelError extends Error {
  constructor(message, exitCode = EXIT.FAILED, details = []) {
    super(message);
    this.exitCode = exitCode;
    this.details = details;
  }
}
const usageError = (message, details) => new WsrelError(message, EXIT.USAGE, details);
const failure = (message, details) => new WsrelError(message, EXIT.FAILED, details);

const escapeRe = (s) => s.replace(/[.*+?^${}()|[\]\\/]/g, '\\$&');
const short = (sha) => (sha ? String(sha).slice(0, 7) : 'none');
const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const toPosix = (p) => p.split(path.sep).join('/');
const DATE_RE = /^\d{4}-\d{2}-\d{2}$/;
const validDate = (d) => DATE_RE.test(d) && !Number.isNaN(Date.parse(`${d}T00:00:00Z`)) &&
  new Date(`${d}T00:00:00Z`).toISOString().slice(0, 10) === d;

// ---------------------------------------------------------------------------------------------------------------
// Semantic versions
// ---------------------------------------------------------------------------------------------------------------

const SEMVER_RE = /^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+[0-9A-Za-z.-]+)?$/;

export function parseSemver(v) {
  if (typeof v !== 'string') return null;
  const m = SEMVER_RE.exec(v.trim());
  if (!m) return null;
  return { major: +m[1], minor: +m[2], patch: +m[3], pre: m[4] ? m[4].split('.') : [] };
}

export const isSemver = (v) => parseSemver(v) !== null;

export function compareSemver(a, b) {
  const x = parseSemver(a);
  const y = parseSemver(b);
  if (!x || !y) throw usageError(`not a semantic version: ${!x ? a : b}`);
  for (const k of ['major', 'minor', 'patch']) if (x[k] !== y[k]) return x[k] < y[k] ? -1 : 1;
  if (!x.pre.length && !y.pre.length) return 0;
  if (!x.pre.length) return 1;
  if (!y.pre.length) return -1;
  for (let i = 0; i < Math.max(x.pre.length, y.pre.length); i++) {
    const p = x.pre[i];
    const q = y.pre[i];
    if (p === undefined) return -1;
    if (q === undefined) return 1;
    const pn = /^\d+$/.test(p);
    const qn = /^\d+$/.test(q);
    if (pn && qn) {
      if (+p !== +q) return +p < +q ? -1 : 1;
    } else if (pn !== qn) return pn ? -1 : 1;
    else if (p !== q) return p < q ? -1 : 1;
  }
  return 0;
}

/** The version after `current` for `level` (patch, minor, major, or an explicit higher x.y.z). */
export function nextVersion(current, level) {
  const c = parseSemver(current);
  if (!c) throw usageError(`the current version "${current}" is not x.y.z`);
  if (isSemver(level)) {
    if (compareSemver(level, current) <= 0) throw usageError(`${level} is not above the current version ${current}`);
    return level;
  }
  if (level === 'major') return `${c.major + 1}.0.0`;
  if (level === 'minor') return `${c.major}.${c.minor + 1}.0`;
  if (level === 'patch') return c.pre.length ? `${c.major}.${c.minor}.${c.patch}` : `${c.major}.${c.minor}.${c.patch + 1}`;
  throw usageError(`bump takes patch, minor, major or a version x.y.z, not "${level}"`);
}

// ---------------------------------------------------------------------------------------------------------------
// Version files: plain (VERSION), JSON, YAML, TOML or a regular expression
// ---------------------------------------------------------------------------------------------------------------

/** Parses `a.b["c.d"][0]` into ['a', 'b', 'c.d', 0]. */
export function parseKeyPath(p) {
  const out = [];
  let i = 0;
  while (i < p.length) {
    if (p[i] === '.') { i++; continue; }
    if (p[i] === '[') {
      const m = /^\[\s*(?:"((?:[^"\\]|\\.)*)"|'([^']*)'|(\d+))\s*\]/.exec(p.slice(i));
      if (!m) throw usageError(`bad key path "${p}"`);
      out.push(m[1] !== undefined ? JSON.parse(`"${m[1]}"`) : m[2] !== undefined ? m[2] : Number(m[3]));
      i += m[0].length;
      continue;
    }
    const m = /^[^.[\]]+/.exec(p.slice(i));
    out.push(m[0]);
    i += m[0].length;
  }
  if (!out.length) throw usageError(`empty key path "${p}"`);
  return out;
}

/**
 * Normalises a version file reference. Accepted forms:
 *   "VERSION"                                   whole file
 *   "web/package.json#version"                  JSON / YAML / TOML by extension, key path after '#'
 *   { "file": "x.json", "jsonPath": "a.b" }     also yamlPath, tomlPath, path
 *   { "file": "Cargo.lock", "regex": "...", "flags": "gm" }   every capture group holds the version
 */
export function normalizeVersionRef(ref) {
  if (isObject(ref) && ref.kind && ref.label) return ref;
  let r = ref;
  if (typeof r === 'string') {
    const i = r.indexOf('#');
    r = i < 0 ? { file: r } : { file: r.slice(0, i), path: r.slice(i + 1) };
  }
  if (!isObject(r) || typeof r.file !== 'string' || !r.file) throw usageError('a version file entry needs a "file"');
  const out = { file: r.file };
  if (r.regex) {
    out.kind = 'regex';
    out.regex = r.regex;
    out.flags = r.flags || 'gm';
    try { new RegExp(out.regex, out.flags); } catch (e) { throw usageError(`bad regex for ${r.file}: ${e.message}`); }
    out.label = `${r.file} (regex)`;
    return out;
  }
  const p = r.jsonPath ?? r.yamlPath ?? r.tomlPath ?? r.path ?? null;
  if (p == null || p === '') {
    out.kind = 'plain';
    out.label = r.file;
    return out;
  }
  out.path = parseKeyPath(String(p));
  if (r.jsonPath) out.kind = 'json';
  else if (r.yamlPath) out.kind = 'yaml';
  else if (r.tomlPath) out.kind = 'toml';
  else {
    const ext = path.extname(r.file).toLowerCase();
    out.kind = ext === '.json' ? 'json' : ext === '.yaml' || ext === '.yml' ? 'yaml' : ext === '.toml' ? 'toml' : null;
    if (!out.kind) throw usageError(`cannot tell the format of ${r.file}: use jsonPath, yamlPath, tomlPath or regex`);
  }
  out.label = `${r.file}#${p}`;
  return out;
}

function yamlLocate(text, keys) {
  const lines = text.split('\n');
  let start = 0;
  let end = lines.length;
  let parentIndent = -1;
  let found = null;
  for (const key of keys) {
    let childIndent = null;
    found = null;
    for (let i = start; i < end; i++) {
      const raw = lines[i];
      const t = raw.trim();
      if (!t || t.startsWith('#') || t === '---') continue;
      const ind = raw.length - raw.trimStart().length;
      if (ind <= parentIndent) { end = i; break; }
      if (childIndent === null) childIndent = ind;
      if (ind !== childIndent) continue;
      const m = /^\s*(?:"([^"]*)"|'([^']*)'|([^\s:#'"][^:#]*?))\s*:(?:\s|$)/.exec(raw);
      const name = m && (m[1] ?? m[2] ?? m[3]);
      if (name === String(key)) { found = { line: i, indent: ind }; break; }
    }
    if (!found) return null;
    start = found.line + 1;
    parentIndent = found.indent;
  }
  return { lines, line: found.line };
}

const YAML_VALUE_RE = /^(\s*(?:"[^"]*"|'[^']*'|[^\s:#'"][^:#]*?)\s*:\s*)(?:"([^"]*)"|'([^']*)'|([^\s#]+))(.*)$/;

function tomlLocate(text, keys) {
  const lines = text.split('\n');
  const table = keys.slice(0, -1).join('.');
  const key = String(keys[keys.length - 1]);
  const re = new RegExp(`^(\\s*${escapeRe(key)}\\s*=\\s*)"([^"]*)"(.*)$`);
  let current = '';
  for (let i = 0; i < lines.length; i++) {
    const t = lines[i].trim();
    if (t.startsWith('[[')) { current = '\u0000'; continue; }
    const h = /^\[\s*([^[\]]+?)\s*\]\s*(?:#.*)?$/.exec(t);
    if (h) { current = h[1].replace(/\s*\.\s*/g, '.').replace(/["']/g, ''); continue; }
    if (current === table) {
      const m = re.exec(lines[i]);
      if (m) return { lines, line: i, m };
    }
  }
  return null;
}

function regexSpans(text, ref) {
  const flags = new Set(ref.flags.split(''));
  flags.add('g');
  flags.add('d');
  const re = new RegExp(ref.regex, [...flags].join(''));
  const spans = [];
  for (const m of text.matchAll(re)) {
    for (let g = 1; g < m.length; g++) {
      if (m[g] !== undefined && m.indices[g]) spans.push({ start: m.indices[g][0], end: m.indices[g][1], value: m[g] });
    }
    if (m[0] === '') break;
  }
  return spans;
}

function readFileFor(root, ref) {
  const file = path.join(root, ref.file);
  if (!fs.existsSync(file)) throw usageError(`version file ${ref.file} does not exist`);
  return fs.readFileSync(file, 'utf8');
}

/** Every value found for the reference (more than one only for a regex). */
export function readVersionRef(root, refIn) {
  const ref = normalizeVersionRef(refIn);
  const text = readFileFor(root, ref);
  const missing = () => usageError(`no version at ${ref.label}`);
  switch (ref.kind) {
    case 'plain': return [text.trim()];
    case 'json': {
      let v;
      try { v = JSON.parse(text); } catch (e) { throw usageError(`${ref.file} is not valid JSON: ${e.message}`); }
      for (const k of ref.path) {
        if (v === null || typeof v !== 'object' || !(k in v)) throw missing();
        v = v[k];
      }
      if (typeof v !== 'string') throw missing();
      return [v];
    }
    case 'yaml': {
      const loc = yamlLocate(text, ref.path);
      const m = loc && YAML_VALUE_RE.exec(loc.lines[loc.line]);
      if (!m) throw missing();
      return [m[2] ?? m[3] ?? m[4]];
    }
    case 'toml': {
      const loc = tomlLocate(text, ref.path);
      if (!loc) throw missing();
      return [loc.m[2]];
    }
    case 'regex': {
      const spans = regexSpans(text, ref);
      if (!spans.length) throw missing();
      return spans.map((s) => s.value);
    }
    default: throw usageError(`unknown version file kind ${ref.kind}`);
  }
}

export function writeVersionRef(root, refIn, version) {
  const ref = normalizeVersionRef(refIn);
  const file = path.join(root, ref.file);
  if (ref.kind === 'plain' && !fs.existsSync(file)) { fs.writeFileSync(file, `${version}\n`); return; }
  const text = readFileFor(root, ref);
  let out;
  switch (ref.kind) {
    case 'plain': out = `${version}\n`; break;
    case 'json': {
      const data = JSON.parse(text);
      let v = data;
      for (const k of ref.path.slice(0, -1)) {
        if (!isObject(v) && !Array.isArray(v)) throw usageError(`no version at ${ref.label}`);
        v = v[k];
      }
      if (v === null || typeof v !== 'object') throw usageError(`no version at ${ref.label}`);
      v[ref.path[ref.path.length - 1]] = version;
      const indent = /\n([ \t]+)"/.exec(text)?.[1] ?? '  ';
      out = JSON.stringify(data, null, indent) + (text.endsWith('\n') ? '\n' : '');
      break;
    }
    case 'yaml': {
      const loc = yamlLocate(text, ref.path);
      const m = loc && YAML_VALUE_RE.exec(loc.lines[loc.line]);
      if (!m) throw usageError(`no version at ${ref.label}`);
      const q = m[2] !== undefined ? '"' : m[3] !== undefined ? "'" : '';
      loc.lines[loc.line] = `${m[1]}${q}${version}${q}${m[5]}`;
      out = loc.lines.join('\n');
      break;
    }
    case 'toml': {
      const loc = tomlLocate(text, ref.path);
      if (!loc) throw usageError(`no version at ${ref.label}`);
      loc.lines[loc.line] = `${loc.m[1]}"${version}"${loc.m[3]}`;
      out = loc.lines.join('\n');
      break;
    }
    case 'regex': {
      const spans = regexSpans(text, ref);
      if (!spans.length) throw usageError(`no version at ${ref.label}`);
      out = text;
      for (const s of spans.sort((a, b) => b.start - a.start)) out = out.slice(0, s.start) + version + out.slice(s.end);
      break;
    }
    default: throw usageError(`unknown version file kind ${ref.kind}`);
  }
  fs.writeFileSync(file, out);
}

// ---------------------------------------------------------------------------------------------------------------
// Configuration
// ---------------------------------------------------------------------------------------------------------------

export const CHANGELOG_STYLES = ['keepachangelog', 'office'];
const CONFIG_KEYS = new Set(['$schema', 'app', 'name', 'repository', 'versionSource', 'alsoVersionFiles', 'bumpCommand',
  'changelog', 'roadmap', 'build', 'checks', 'environments', 'manifest', 'releases', 'secretScan', 'tests']);
const CHECK_KEYS = new Set(['cmd', 'builtin', 'required', 'why', 'needs', 'timeout_s', 'description']);
export const BUILTIN_CHECKS = ['secret_scan'];

export function findConfig(start) {
  let dir = path.resolve(start);
  for (;;) {
    const f = path.join(dir, CONFIG_FILE);
    if (fs.existsSync(f)) return f;
    const up = path.dirname(dir);
    if (up === dir) return null;
    dir = up;
  }
}

/** Validates and fills defaults. Throws a usage error (exit 2) listing every problem. */
export function normalizeConfig(raw) {
  const problems = [];
  const warnings = [];
  if (!isObject(raw)) throw usageError(`${CONFIG_FILE} must hold a JSON object`);
  for (const k of Object.keys(raw)) if (!CONFIG_KEYS.has(k)) warnings.push(`unknown key "${k}" in ${CONFIG_FILE}`);
  const cfg = { ...raw };
  if (typeof cfg.app !== 'string' || !/^[a-z0-9][a-z0-9._-]*$/.test(cfg.app)) problems.push('"app" must be a lower-case id such as "worksuite-hr"');
  if (cfg.name !== undefined && typeof cfg.name !== 'string') problems.push('"name" must be a string');
  cfg.name = cfg.name || cfg.app;
  if (cfg.repository !== undefined && cfg.repository !== null && typeof cfg.repository !== 'string') problems.push('"repository" must be a URL string');
  try { if (cfg.versionSource === undefined) problems.push('"versionSource" is required'); else normalizeVersionRef(cfg.versionSource); } catch (e) { problems.push(`versionSource: ${e.message}`); }
  cfg.alsoVersionFiles = cfg.alsoVersionFiles ?? [];
  if (!Array.isArray(cfg.alsoVersionFiles)) problems.push('"alsoVersionFiles" must be an array');
  else cfg.alsoVersionFiles.forEach((r, i) => { try { normalizeVersionRef(r); } catch (e) { problems.push(`alsoVersionFiles[${i}]: ${e.message}`); } });
  if (cfg.bumpCommand !== undefined && cfg.bumpCommand !== null && typeof cfg.bumpCommand !== 'string') problems.push('"bumpCommand" must be a string or null');
  cfg.bumpCommand = cfg.bumpCommand || null;
  const cl = isObject(cfg.changelog) ? { ...cfg.changelog } : {};
  if (cfg.changelog !== undefined && !isObject(cfg.changelog)) problems.push('"changelog" must be an object');
  cl.file = cl.file || 'CHANGELOG.md';
  cl.style = cl.style || 'keepachangelog';
  if (!CHANGELOG_STYLES.includes(cl.style)) problems.push(`changelog.style must be one of ${CHANGELOG_STYLES.join(', ')}`);
  if (cl.requireUnreleased === undefined) cl.requireUnreleased = cl.style === 'keepachangelog';
  if (cl.groups !== undefined && (!isObject(cl.groups) || Object.values(cl.groups).some((t) => t !== null && !CHANGE_TYPES.includes(t)))) {
    problems.push(`changelog.groups maps a group title to one of ${CHANGE_TYPES.join(', ')}, or null to leave it out of the changes`);
  }
  if (cl.strictSince !== undefined && cl.strictSince !== null && !isSemver(cl.strictSince)) problems.push('changelog.strictSince must be a version x.y.z');
  cfg.changelog = cl;
  if (cfg.roadmap === undefined || cfg.roadmap === null) cfg.roadmap = null;
  else if (!isObject(cfg.roadmap)) problems.push('"roadmap" must be an object or null');
  else cfg.roadmap = { file: cfg.roadmap.file || 'roadmap.yaml', render: cfg.roadmap.render ?? null };
  const b = isObject(cfg.build) ? { ...cfg.build } : {};
  b.numberFrom = b.numberFrom || 'counter';
  if (!['ci-run', 'counter'].includes(b.numberFrom)) problems.push('build.numberFrom must be "ci-run" or "counter"');
  b.offset = b.offset ?? 0;
  if (!Number.isInteger(b.offset) || b.offset < 0) problems.push('build.offset must be a whole number >= 0');
  cfg.build = b;
  if (!isObject(cfg.checks)) { problems.push('"checks" must be an object of named checks'); cfg.checks = {}; }
  const checks = {};
  for (const [name, c] of Object.entries(cfg.checks)) {
    if (!/^[a-z][a-z0-9_-]*$/.test(name)) problems.push(`check name "${name}" must be lower case (a-z, 0-9, _ and -)`);
    if (!isObject(c)) { problems.push(`checks.${name} must be an object`); continue; }
    for (const k of Object.keys(c)) if (!CHECK_KEYS.has(k)) warnings.push(`unknown key "${k}" in checks.${name}`);
    const n = { ...c, required: c.required === undefined ? true : c.required };
    if (typeof n.required !== 'boolean') problems.push(`checks.${name}.required must be true or false`);
    if (n.builtin !== undefined) {
      const which = n.builtin === true ? name : n.builtin;
      if (!BUILTIN_CHECKS.includes(which)) problems.push(`checks.${name}: unknown builtin "${which}" (known: ${BUILTIN_CHECKS.join(', ')})`);
      n.builtin = which;
      if (n.cmd) problems.push(`checks.${name} has both "cmd" and "builtin"`);
    } else if (typeof n.cmd !== 'string' || !n.cmd.trim()) problems.push(`checks.${name} needs a "cmd" (or "builtin": true)`);
    if (n.required === false && (typeof n.why !== 'string' || !n.why.trim())) problems.push(`checks.${name} is optional ("required": false) but has no "why"`);
    if (n.timeout_s !== undefined && (!Number.isFinite(n.timeout_s) || n.timeout_s <= 0)) problems.push(`checks.${name}.timeout_s must be a positive number`);
    checks[name] = n;
  }
  cfg.checks = checks;
  cfg.environments = cfg.environments ?? [];
  if (!Array.isArray(cfg.environments) || cfg.environments.some((e) => typeof e !== 'string' || !/^[a-z0-9][a-z0-9_-]*$/.test(e))) problems.push('"environments" must be an array of lower-case names');
  cfg.manifest = isObject(cfg.manifest) ? { ...cfg.manifest } : { out: null };
  cfg.manifest.out = cfg.manifest.out || null;
  cfg.releases = { dir: (isObject(cfg.releases) && cfg.releases.dir) || 'releases' };
  cfg.secretScan = { allowFile: '.wsrel-secrets-allow', exclude: [], ...(isObject(cfg.secretScan) ? cfg.secretScan : {}) };
  if (!Array.isArray(cfg.secretScan.exclude)) problems.push('secretScan.exclude must be an array of globs');
  cfg.tests = { testGlobs: [], sourceGlobs: [], ignoreGlobs: [], ...(isObject(cfg.tests) ? cfg.tests : {}) };
  for (const k of ['testGlobs', 'sourceGlobs', 'ignoreGlobs']) if (!Array.isArray(cfg.tests[k])) problems.push(`tests.${k} must be an array of globs`);
  if (problems.length) throw usageError(`${CONFIG_FILE} is not valid`, problems);
  return { cfg, warnings };
}

export function loadConfig({ cwd, root, config }) {
  let file;
  if (config) file = path.resolve(cwd, config);
  else if (root) file = path.join(path.resolve(cwd, root), CONFIG_FILE);
  else file = findConfig(cwd);
  if (!file || !fs.existsSync(file)) throw usageError(`no ${CONFIG_FILE} found (looked from ${root ? path.resolve(cwd, root) : cwd} upwards)`);
  let raw;
  try { raw = JSON.parse(fs.readFileSync(file, 'utf8')); } catch (e) { throw usageError(`${file} is not valid JSON: ${e.message}`); }
  const { cfg, warnings } = normalizeConfig(raw);
  return { cfg, warnings, file, root: config && root ? path.resolve(cwd, root) : path.dirname(file) };
}

// ---------------------------------------------------------------------------------------------------------------
// Changelog
// ---------------------------------------------------------------------------------------------------------------

export const CHANGE_TYPES = ['breaking', 'added', 'changed', 'fixed', 'removed', 'security'];
export const GROUP_TYPES = {
  keepachangelog: {
    breaking: 'breaking', 'breaking changes': 'breaking', added: 'added', changed: 'changed', deprecated: 'changed',
    fixed: 'fixed', removed: 'removed', security: 'security',
  },
  office: {
    breaking: 'breaking', 'breaking changes': 'breaking', 'new features': 'added', 'new feature': 'added',
    improvements: 'changed', changes: 'changed', changed: 'changed', fixes: 'fixed', 'bug fixes': 'fixed', fixed: 'fixed',
    removed: 'removed', security: 'security',
  },
};
const GROUP_TITLES = {
  keepachangelog: ['Breaking', 'Added', 'Changed', 'Deprecated', 'Fixed', 'Removed', 'Security'],
  office: ['New features', 'Improvements', 'Fixes', 'Breaking', 'Removed', 'Security'],
};
const RELEASE_HEAD_RE = /^\[?(unreleased|v?\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?)\]?(?:\s+(?:(—|–|-)\s+)?(\d{4}-\d{2}-\d{2}))?(\s+\[yanked\])?\s*$/i;

/** PR numbers mentioned in a changelog entry or commit message: `#123` or `.../pull/123`. */
export function findPrNumbers(text) {
  const set = new Set();
  for (const m of String(text).matchAll(/\/pull\/(\d+)/g)) set.add(+m[1]);
  for (const m of String(text).matchAll(/(?<![\w&/#])#(\d+)\b/g)) set.add(+m[1]);
  return [...set].sort((a, b) => a - b);
}

/**
 * Parses a changelog in the given style. Returns
 * { style, preamble, releases: [{ version, unreleased, date, separator, yanked, line, notes, groups: [{ title, type,
 *   line, notes, entries: [{ type, area, text, prs, line }] }] }], links, errors: [{line, message}], warnings }.
 */
export function parseChangelog(text, style = 'keepachangelog', opts = {}) {
  if (!GROUP_TYPES[style]) throw usageError(`unknown changelog style "${style}"`);
  const groupTypes = { ...GROUP_TYPES[style] };
  for (const [k, v] of Object.entries(opts.groups || {})) groupTypes[k.toLowerCase()] = v;
  const lines = String(text).split(/\r?\n/);
  const out = { style, preamble: [], releases: [], links: {}, errors: [], warnings: [] };
  let rel = null;
  const err = (i, message, version = rel?.version) => out.errors.push({ line: i + 1, message, version: version ?? null });
  let group = null;
  let area = null;
  let entry = null;
  let fence = false;
  for (let i = 0; i < lines.length; i++) {
    const line = lines[i];
    if (fence || /^\s*(```|~~~)/.test(line)) {
      if (/^\s*(```|~~~)/.test(line)) fence = !fence;
      if (entry) entry.text += `\n${line}`;
      continue;
    }
    let m;
    if ((m = /^##\s+(.+?)\s*$/.exec(line))) {
      group = null; area = null; entry = null;
      const h = RELEASE_HEAD_RE.exec(m[1]);
      if (!h) {
        const v = /\[?v?(\d+\.\d+\.\d+)\]?/.exec(m[1])?.[1] ?? null;
        err(i, `"${line}" is not a release heading (## [x.y.z] — YYYY-MM-DD, or ## [Unreleased])`, v);
        rel = { version: v, unreleased: false, date: null, separator: null, yanked: false, line: i + 1, notes: [], groups: [], invalid: true };
        if (v) out.releases.push(rel);
        continue;
      }
      const unreleased = h[1].toLowerCase() === 'unreleased';
      rel = {
        version: unreleased ? 'Unreleased' : h[1].replace(/^v/, ''), unreleased, date: h[3] || null,
        separator: h[2] || (h[3] ? ' ' : null), yanked: Boolean(h[4]), line: i + 1, notes: [], groups: [],
      };
      out.releases.push(rel);
      continue;
    }
    if ((m = /^###(?!#)\s+(.+?)\s*$/.exec(line))) {
      entry = null; area = null;
      if (!rel) { err(i, 'a ### group comes before any ## release heading'); continue; }
      const type = groupTypes[m[1].toLowerCase()];
      if (type === undefined) err(i, `unknown group "### ${m[1]}" (use ${GROUP_TITLES[style].join(', ')}, or map it in changelog.groups)`);
      group = { title: m[1], type: type ?? null, line: i + 1, notes: [], entries: [] };
      rel.groups.push(group);
      continue;
    }
    if ((m = /^####(?!#)\s+(.+?)\s*$/.exec(line))) {
      entry = null;
      if (!group) { err(i, 'a #### area comes before any ### group'); continue; }
      area = m[1];
      continue;
    }
    if ((m = /^\[([^\]]+)\]:\s*(\S+)/.exec(line))) {
      out.links[m[1].toLowerCase()] = m[2];
      entry = null;
      continue;
    }
    if ((m = /^[-*+]\s+(.*)$/.exec(line))) {
      if (!rel) { out.preamble.push(line); continue; }
      if (!group) { err(i, 'an entry comes before any ### group'); entry = null; continue; }
      entry = { type: group.type, area, text: m[1].trim(), prs: [], line: i + 1 };
      group.entries.push(entry);
      continue;
    }
    if (!line.trim()) continue;
    if (/^\s/.test(line) && entry) {
      const t = line.trim();
      if (/^([-*+]|\d+[.)])\s+/.test(t)) entry.text += `\n${line.replace(/\s+$/, '')}`;
      else entry.text += ` ${t}`;
      continue;
    }
    entry = null;
    if (/^#\s/.test(line) && !rel) { out.preamble.push(line); continue; }
    if (group) group.notes.push(line.trim());
    else if (rel) rel.notes.push(line.trim());
    else out.preamble.push(line);
  }
  const seen = new Set();
  let prev = null;
  out.releases.forEach((r, idx) => {
    if (r.unreleased) {
      if (idx !== 0) err(r.line - 1, '[Unreleased] must be the first release section', null);
    } else {
      if (seen.has(r.version)) err(r.line - 1, `${r.version} has two sections`, r.version);
      if (style === 'keepachangelog' && !r.date && !r.invalid) err(r.line - 1, `${r.version} has no date (## [${r.version}] — YYYY-MM-DD)`);
      if (r.date && !validDate(r.date)) err(r.line - 1, `${r.version} has an invalid date ${r.date}`, r.version);
      if (prev && compareSemver(r.version, prev) >= 0) err(r.line - 1, `${r.version} is listed below ${prev}: newest first`, r.version);
      prev = r.version;
      seen.add(r.version);
    }
    for (const g of r.groups) {
      if (!g.entries.length && !g.notes.length && g.type !== null) out.warnings.push({ line: g.line, message: `"### ${g.title}" under ${r.version} is empty` });
      for (const e of g.entries) e.prs = findPrNumbers(e.text);
    }
  });
  // Sections older than changelog.strictSince were written before the standard: report, do not fail.
  if (opts.strictSince && isSemver(opts.strictSince)) {
    const legacy = (e) => e.version && isSemver(e.version) && compareSemver(e.version, opts.strictSince) < 0;
    out.warnings.push(...out.errors.filter(legacy).map((e) => ({ line: e.line, message: `${e.message} (older than strictSince ${opts.strictSince})` })));
    out.errors = out.errors.filter((e) => !legacy(e));
  }
  return out;
}

export const findRelease = (parsed, version) => parsed.releases.find((r) => !r.unreleased && r.version === version) || null;
export const findUnreleased = (parsed) => parsed.releases.find((r) => r.unreleased) || null;
export const unreleasedHasEntries = (parsed) => Boolean(findUnreleased(parsed)?.groups.some((g) => g.type !== null && g.entries.length));

/** Flat list of a release's changes: [{ type, area, text, prs }]. */
export function releaseChanges(rel) {
  if (!rel) return [];
  const out = [];
  for (const g of rel.groups) {
    if (g.type === null) continue;
    for (const e of g.entries) out.push({ type: e.type || 'changed', area: e.area || null, text: e.text, prs: e.prs });
  }
  return out;
}

/** Changelog text with [Unreleased] turned into the dated release `version`. */
export function releaseUnreleasedText(text, style, version, date, opts = {}) {
  const eol = text.includes('\r\n') ? '\r\n' : '\n';
  const parsed = parseChangelog(text, style, opts);
  const u = findUnreleased(parsed);
  if (!u) throw failure('the changelog has no Unreleased section to release');
  const lines = text.split(/\r?\n/);
  const idx = u.line - 1;
  if (style === 'office') {
    lines[idx] = `## ${version}`;
    return lines.join(eol);
  }
  const sep = parsed.releases.find((r) => !r.unreleased && r.separator)?.separator ?? '—';
  const heading = sep === ' ' ? `## [${version}] ${date}` : `## [${version}] ${sep} ${date}`;
  lines.splice(idx, 1, '## [Unreleased]', '', heading);
  const li = lines.findIndex((l) => /^\[unreleased\]:\s*\S+/i.test(l));
  if (li >= 0) {
    const m = /^\[unreleased\]:\s*(\S*?\/compare\/)(\S+?)\.\.\.(\S+)\s*$/i.exec(lines[li]);
    if (m) {
      const prefix = m[2].startsWith('v') ? 'v' : '';
      lines.splice(li, 1, `[Unreleased]: ${m[1]}${prefix}${version}...${m[3]}`, `[${version}]: ${m[1]}${m[2]}...${prefix}${version}`);
    }
  }
  return lines.join(eol);
}

/** Validation for `wsrel changelog check` and `wsrel check`. */
export function changelogProblems(parsed, cfg, currentVersion) {
  const problems = parsed.errors.map((e) => `${cfg.changelog.file}:${e.line}: ${e.message}`);
  if (cfg.changelog.requireUnreleased && !findUnreleased(parsed)) problems.push(`${cfg.changelog.file} has no "## [Unreleased]" section`);
  if (currentVersion && !findRelease(parsed, currentVersion)) problems.push(`${cfg.changelog.file} has no section for the current version ${currentVersion}`);
  return problems;
}

// ---------------------------------------------------------------------------------------------------------------
// YAML subset (enough for roadmap.yaml)
// ---------------------------------------------------------------------------------------------------------------
// Supports: block mappings and sequences (including "- key: value" items), plain / single / double quoted scalars,
// integers, booleans, null, flow sequences of scalars ([a, "b"]), {} and [], literal (|) and folded (>) block scalars,
// plain scalars continued on deeper lines, comments, and a leading "---". Refuses anchors, aliases, tags, flow
// mappings, tabs and duplicate keys with a line number.

export class YamlError extends WsrelError {
  constructor(message, line) {
    super(line ? `line ${line}: ${message}` : message, EXIT.FAILED);
    this.line = line;
  }
}

const yamlLineInfo = new WeakMap();
/** Line numbers of a parsed mapping's keys ({ key: line, $start: line }). */
export const yamlLines = (obj) => (obj && typeof obj === 'object' && yamlLineInfo.get(obj)) || {};

const YAML_KEY_RE = /^("(?:[^"\\]|\\.)*"|'(?:[^']|'')*'|[^\s"'#[\]{},&*!|>%@`][^:#]*?)\s*:(?=\s|$)/;
const isSeqItem = (c) => c === '-' || c.startsWith('- ');

function stripYamlComment(s) {
  let q = null;
  for (let i = 0; i < s.length; i++) {
    const ch = s[i];
    if (q) {
      if (q === '"' && ch === '\\') { i++; continue; }
      if (ch === q) q = null;
    } else if (ch === '"' || ch === "'") {
      if (i === 0 || /[\s[,]/.test(s[i - 1])) q = ch;
    } else if (ch === '#' && (i === 0 || /\s/.test(s[i - 1]))) return s.slice(0, i).trimEnd();
  }
  return s.trimEnd();
}

function yamlQuoted(s, line) {
  if (s[0] === '"') {
    const m = /^"((?:[^"\\]|\\.)*)"$/.exec(s);
    if (!m) throw new YamlError(`unterminated or trailing text after a "quoted" string`, line);
    try {
      return JSON.parse(`"${m[1].replace(/\\x([0-9a-fA-F]{2})/g, '\\u00$1').replace(/\\\//g, '/').replace(/\\0/g, '\\u0000')}"`);
    } catch { throw new YamlError('bad escape in a "quoted" string', line); }
  }
  const m = /^'((?:[^']|'')*)'$/.exec(s);
  if (!m) throw new YamlError("unterminated or trailing text after a 'quoted' string", line);
  return m[1].replace(/''/g, "'");
}

function yamlScalar(s, line) {
  const v = s.trim();
  if (v === '') return null;
  if (v[0] === '"' || v[0] === "'") return yamlQuoted(v, line);
  if (v[0] === '[') {
    if (!v.endsWith(']')) throw new YamlError('a flow sequence must end on the same line with "]"', line);
    return yamlFlowSeq(v, line);
  }
  if (v[0] === '{') {
    if (/^\{\s*\}$/.test(v)) return {};
    throw new YamlError('flow mappings ({ a: b }) are not supported; use a block mapping', line);
  }
  if (v[0] === '&' || v[0] === '*' || v[0] === '!') throw new YamlError('anchors, aliases and tags are not supported', line);
  if (/^(null|Null|NULL|~)$/.test(v)) return null;
  if (/^(true|True|TRUE)$/.test(v)) return true;
  if (/^(false|False|FALSE)$/.test(v)) return false;
  if (/^[-+]?\d+$/.test(v) && Number.isSafeInteger(Number(v)) && !/^[-+]?0\d/.test(v)) return Number(v);
  return v;
}

function yamlFlowSeq(s, line) {
  const inner = s.slice(1, -1).trim();
  if (!inner) return [];
  const items = [];
  let cur = '';
  let q = null;
  for (let i = 0; i < inner.length; i++) {
    const ch = inner[i];
    if (q) {
      cur += ch;
      if (q === '"' && ch === '\\') { cur += inner[++i] ?? ''; continue; }
      if (ch === q) q = null;
    } else if (ch === '"' || ch === "'") { q = ch; cur += ch; }
    else if (ch === ',') { items.push(cur.trim()); cur = ''; }
    else if (ch === '[' || ch === '{') throw new YamlError('nested flow collections are not supported', line);
    else cur += ch;
  }
  if (q) throw new YamlError('unterminated quoted string in a flow sequence', line);
  if (cur.trim()) items.push(cur.trim());
  return items.map((x) => {
    if (x === '') throw new YamlError('empty item in a flow sequence', line);
    return yamlScalar(x, line);
  });
}

export function parseYaml(text) {
  const toks = [];
  const lines = String(text).split(/\r?\n/);
  let seenContent = false;
  for (let i = 0; i < lines.length; i++) {
    const raw = lines[i];
    const ws = /^[ \t]*/.exec(raw)[0];
    const blank = /^\s*$/.test(raw) || /^\s*#/.test(raw);
    if (!blank && ws.includes('\t')) throw new YamlError('tabs are not allowed in indentation', i + 1);
    if (!blank && /^(---|\.\.\.)(\s+#.*)?\s*$/.test(raw)) {
      if (raw.startsWith('---') && !seenContent) { toks.push({ blank: true, line: i + 1, raw, indent: 0 }); continue; }
      if (raw.startsWith('...')) break;
      throw new YamlError('only one YAML document is supported', i + 1);
    }
    if (!blank) seenContent = true;
    toks.push({ blank, line: i + 1, raw, indent: ws.length, content: blank ? '' : raw.slice(ws.length).replace(/\s+$/, '') });
  }
  const p = { toks, i: 0 };
  const first = yamlNext(p);
  if (!first) return null;
  const value = yamlNode(p, first.indent);
  const rest = yamlNext(p);
  if (rest) throw new YamlError('unexpected content (check the indentation)', rest.line);
  return value;
}

function yamlNext(p) {
  while (p.i < p.toks.length && p.toks[p.i].blank) p.i++;
  return p.toks[p.i];
}

function yamlNode(p, indent) {
  const t = yamlNext(p);
  if (isSeqItem(t.content)) return yamlSeq(p, indent);
  if (YAML_KEY_RE.test(t.content)) return yamlMap(p, indent);
  p.i++;
  return yamlPlainContinued(yamlScalar(stripYamlComment(t.content), t.line), p, indent - 1, t);
}

function yamlPlainContinued(value, p, indent, tok) {
  if (typeof value !== 'string' || /^["']/.test(tok?.content ?? '')) return value;
  let v = value;
  for (let n = yamlNext(p); n && n.indent > indent && !isSeqItem(n.content) && !YAML_KEY_RE.test(n.content); n = yamlNext(p)) {
    v += ` ${stripYamlComment(n.content)}`;
    p.i++;
  }
  return v;
}

function yamlSeq(p, indent) {
  const arr = [];
  for (;;) {
    const t = yamlNext(p);
    if (!t || t.indent < indent) break;
    if (t.indent > indent) throw new YamlError('unexpected indentation', t.line);
    if (!isSeqItem(t.content)) break;
    const rest = t.content === '-' ? '' : t.content.slice(1).replace(/^\s+/, '');
    const restIndent = t.indent + (t.content.length - rest.length);
    if (rest === '' || rest.startsWith('#')) {
      p.i++;
      const n = yamlNext(p);
      arr.push(n && n.indent > indent ? yamlNode(p, n.indent) : null);
    } else if (isSeqItem(rest) || YAML_KEY_RE.test(rest)) {
      p.toks[p.i] = { ...t, indent: restIndent, content: rest };
      arr.push(isSeqItem(rest) ? yamlSeq(p, restIndent) : yamlMap(p, restIndent));
    } else {
      p.i++;
      if (/^[|>][-+]?\d*$/.test(stripYamlComment(rest))) arr.push(yamlBlockScalar(p, indent, stripYamlComment(rest)));
      else arr.push(yamlPlainContinued(yamlScalar(stripYamlComment(rest), t.line), p, indent, { content: rest }));
    }
  }
  return arr;
}

function yamlMap(p, indent) {
  const obj = {};
  const info = {};
  yamlLineInfo.set(obj, info);
  for (;;) {
    const t = yamlNext(p);
    if (!t || t.indent < indent) break;
    if (t.indent > indent) throw new YamlError('unexpected indentation', t.line);
    if (isSeqItem(t.content)) break;
    const m = YAML_KEY_RE.exec(t.content);
    if (!m) throw new YamlError('expected "key: value"', t.line);
    const key = /^["']/.test(m[1]) ? yamlQuoted(m[1], t.line) : m[1];
    if (key === '__proto__') throw new YamlError('the key "__proto__" is not allowed', t.line);
    if (Object.prototype.hasOwnProperty.call(obj, key)) throw new YamlError(`duplicate key "${key}"`, t.line);
    if (info.$start === undefined) info.$start = t.line;
    info[key] = t.line;
    const rest = stripYamlComment(t.content.slice(m[0].length).trim());
    p.i++;
    if (rest === '') {
      const n = yamlNext(p);
      if (n && n.indent > indent) obj[key] = yamlNode(p, n.indent);
      else if (n && n.indent === indent && isSeqItem(n.content)) obj[key] = yamlSeq(p, indent);
      else obj[key] = null;
    } else if (/^[|>][-+]?\d*$/.test(rest)) obj[key] = yamlBlockScalar(p, indent, rest);
    else obj[key] = yamlPlainContinued(yamlScalar(rest, t.line), p, indent, { content: rest });
  }
  return obj;
}

function yamlBlockScalar(p, indent, header) {
  const folded = header[0] === '>';
  const chomp = header.includes('-') ? 'strip' : header.includes('+') ? 'keep' : 'clip';
  const raw = [];
  let blockIndent = null;
  while (p.i < p.toks.length) {
    const t = p.toks[p.i];
    const empty = /^\s*$/.test(t.raw);
    if (!empty && t.indent <= indent) break;
    if (!empty && blockIndent === null) blockIndent = t.indent;
    raw.push(empty ? '' : t.raw.slice(blockIndent));
    p.i++;
  }
  let end = raw.length;
  while (end > 0 && raw[end - 1] === '') end--;
  const body = raw.slice(0, end);
  let text;
  if (folded) {
    text = '';
    body.forEach((l, i) => {
      if (i === 0) text = l;
      else if (l === '' || body[i - 1] === '') text += `\n${l}`;
      else text += ` ${l}`;
    });
  } else text = body.join('\n');
  if (chomp === 'strip') return text;
  if (chomp === 'keep') return `${text}\n${raw.slice(end).map(() => '\n').join('')}`;
  return body.length ? `${text}\n` : '';
}

// ---------------------------------------------------------------------------------------------------------------
// Roadmap
// ---------------------------------------------------------------------------------------------------------------

export const ROADMAP_STATUSES = ['planned', 'in_progress', 'testing', 'released'];
export const ROADMAP_STATUS_TITLES = { planned: 'Planned', in_progress: 'In progress', testing: 'Testing', released: 'Released' };
export const ROADMAP_PRIORITIES = ['P0', 'P1', 'P2', 'P3'];
const ROADMAP_KEYS = new Set(['id', 'title', 'area', 'priority', 'target', 'status', 'released_in', 'links', 'notes']);

/** Validates a parsed roadmap. Returns { items, errors: [{line, id, message}], warnings }. */
export function validateRoadmap(doc, currentVersion) {
  const errors = [];
  const warnings = [];
  const err = (line, id, message) => errors.push({ line: line ?? null, id: id ?? null, message });
  if (doc === null) return { items: [], errors, warnings };
  if (!isObject(doc) || !('items' in doc)) {
    err(1, null, 'the roadmap must be a mapping with "items:"');
    return { items: [], errors, warnings };
  }
  const items = doc.items ?? [];
  if (!Array.isArray(items)) {
    err(yamlLines(doc).items, null, '"items" must be a list');
    return { items: [], errors, warnings };
  }
  const ids = new Set();
  items.forEach((it, idx) => {
    if (!isObject(it)) { err(null, null, `item ${idx + 1} is not a mapping`); return; }
    const L = yamlLines(it);
    const line = (k) => L[k] ?? L.$start;
    const id = typeof it.id === 'string' ? it.id : null;
    for (const k of Object.keys(it)) if (!ROADMAP_KEYS.has(k)) warnings.push({ line: line(k), id, message: `unknown key "${k}"` });
    if (!id || !/^[A-Za-z0-9][A-Za-z0-9._-]*$/.test(id)) err(line('id'), id, '"id" must be a stable id of letters, digits, ".", "_" and "-"');
    else if (ids.has(id)) err(line('id'), id, `duplicate id "${id}"`);
    else ids.add(id);
    if (typeof it.title !== 'string' || !it.title.trim()) err(line('title'), id, '"title" is required');
    if (it.area !== undefined && it.area !== null && typeof it.area !== 'string') err(line('area'), id, '"area" must be text');
    if (!ROADMAP_PRIORITIES.includes(it.priority)) err(line('priority'), id, `"priority" must be one of ${ROADMAP_PRIORITIES.join(', ')}`);
    const targetOk = it.target === 'unscheduled' || isSemver(it.target);
    if (!targetOk) err(line('target'), id, '"target" must be a version x.y.z or "unscheduled"');
    if (!ROADMAP_STATUSES.includes(it.status)) err(line('status'), id, `"status" must be one of ${ROADMAP_STATUSES.join(', ')}`);
    if (it.status === 'released') {
      if (!isSemver(it.released_in)) err(L.released_in ?? line('status'), id, 'a released item needs "released_in: x.y.z"');
      else if (isSemver(currentVersion) && compareSemver(it.released_in, currentVersion) > 0) err(line('released_in'), id, `released_in ${it.released_in} is above the current version ${currentVersion}`);
      if (isSemver(it.target) && isSemver(currentVersion) && compareSemver(it.target, currentVersion) > 0) err(line('target'), id, `a released item's target ${it.target} is above the current version ${currentVersion}`);
    } else if (it.released_in !== undefined && it.released_in !== null) err(line('released_in'), id, `"released_in" is only for released items (status is ${it.status})`);
    else if (isSemver(it.target) && isSemver(currentVersion) && compareSemver(it.target, currentVersion) <= 0) warnings.push({ line: line('target'), id, message: `target ${it.target} is not above the current version ${currentVersion} but the item is ${it.status}` });
    if (it.links !== undefined && it.links !== null && (!Array.isArray(it.links) || it.links.some((l) => typeof l !== 'string'))) err(line('links'), id, '"links" must be a list of URLs');
    if (it.notes !== undefined && it.notes !== null && typeof it.notes !== 'string') err(line('notes'), id, '"notes" must be text');
  });
  return { items, errors, warnings };
}

/** Plain JSON copy of roadmap items (no line info, missing optional fields as null / []). */
export function roadmapItemsJson(items) {
  return items.filter(isObject).map((it) => ({
    id: it.id, title: it.title, area: it.area ?? null, priority: it.priority, target: it.target === undefined ? null : String(it.target),
    status: it.status, released_in: it.released_in ?? null, links: Array.isArray(it.links) ? it.links : [], notes: it.notes ?? null,
  }));
}

export function roadmapCounts(items) {
  const counts = Object.fromEntries(ROADMAP_STATUSES.map((s) => [s, 0]));
  for (const it of items) if (counts[it.status] !== undefined) counts[it.status]++;
  return counts;
}

function sortRoadmap(items) {
  const target = (t) => (isSemver(t) ? t : null);
  return [...items].sort((a, b) => {
    const pa = ROADMAP_PRIORITIES.indexOf(a.priority);
    const pb = ROADMAP_PRIORITIES.indexOf(b.priority);
    if (pa !== pb) return pa - pb;
    const ta = target(a.released_in ?? a.target);
    const tb = target(b.released_in ?? b.target);
    if (ta && tb && ta !== tb) return compareSemver(ta, tb);
    if (Boolean(ta) !== Boolean(tb)) return ta ? -1 : 1;
    return String(a.id).localeCompare(String(b.id));
  });
}

const mdCell = (s) => String(s ?? '').replace(/\|/g, '\\|').replace(/\s*\n\s*/g, ' ').trim();

export function renderRoadmap(itemsIn, cfg) {
  const items = roadmapItemsJson(itemsIn);
  const counts = roadmapCounts(items);
  const out = [];
  out.push(`# ${cfg.name} roadmap`, '');
  out.push(`<!-- Generated by wsrel from ${cfg.roadmap?.file ?? 'roadmap.yaml'}. Edit that file, then run \`wsrel roadmap render\`. -->`, '');
  out.push(`${items.length} item${items.length === 1 ? '' : 's'}: ${ROADMAP_STATUSES.map((s) => `${counts[s]} ${ROADMAP_STATUS_TITLES[s].toLowerCase()}`).join(', ')}.`, '');
  for (const status of ROADMAP_STATUSES) {
    out.push(`## ${ROADMAP_STATUS_TITLES[status]}`, '');
    const list = sortRoadmap(items.filter((i) => i.status === status));
    if (!list.length) { out.push('_Nothing here._', ''); continue; }
    out.push(`| Priority | Item | Area | ${status === 'released' ? 'Released in' : 'Target'} | Notes |`, '| --- | --- | --- | --- | --- |');
    for (const it of list) {
      const links = it.links.map((l, n) => {
        const pr = /\/pull\/(\d+)/.exec(l);
        return `[${pr ? `#${pr[1]}` : `link ${n + 1}`}](${l})`;
      }).join(' ');
      const item = `**${mdCell(it.title)}** (\`${it.id}\`)${links ? ` ${links}` : ''}`;
      out.push(`| ${it.priority} | ${item} | ${mdCell(it.area)} | ${mdCell(status === 'released' ? it.released_in : it.target)} | ${mdCell(it.notes)} |`);
    }
    out.push('');
  }
  return `${out.join('\n').trimEnd()}\n`;
}

/** Roadmap text with the given items set to released in `version` (keeps comments and layout). */
export function markRoadmapReleased(text, doc, ids, version) {
  const lines = text.split('\n');
  const edits = [];
  for (const it of doc.items || []) {
    if (!isObject(it) || !ids.includes(it.id)) continue;
    const L = yamlLines(it);
    const statusLine = L.status - 1;
    lines[statusLine] = lines[statusLine].replace(/(status\s*:\s*)(["']?)[A-Za-z_]+\2/, '$1released');
    if (L.released_in) {
      lines[L.released_in - 1] = lines[L.released_in - 1].replace(/(released_in\s*:\s*).*$/, `$1${version}`);
    } else {
      const col = lines[statusLine].indexOf('status');
      edits.push({ after: statusLine, line: `${' '.repeat(col)}released_in: ${version}` });
    }
  }
  for (const e of edits.sort((a, b) => b.after - a.after)) lines.splice(e.after + 1, 0, e.line);
  return lines.join('\n');
}

// ---------------------------------------------------------------------------------------------------------------
// Git
// ---------------------------------------------------------------------------------------------------------------

export function git(root, args, { allowFail = false } = {}) {
  try {
    return execFileSync('git', args, { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: 64 * 1024 * 1024 }).replace(/\n$/, '');
  } catch (e) {
    if (allowFail) return null;
    throw failure(`git ${args.join(' ')} failed: ${String(e.stderr || e.message).trim()}`);
  }
}

export const headCommit = (root) => git(root, ['rev-parse', '--verify', '-q', 'HEAD'], { allowFail: true }) || null;
const isGitRepo = (root) => git(root, ['rev-parse', '--is-inside-work-tree'], { allowFail: true }) === 'true';
const resolveCommit = (root, ref) => (ref ? git(root, ['rev-parse', '--verify', '-q', `${ref}^{commit}`], { allowFail: true }) || null : null);

/** Tracked files changed in the working tree or index (untracked files are not counted). */
export function changedTrackedFiles(root) {
  const out = git(root, ['status', '--porcelain=v1', '-z', '--untracked-files=no'], { allowFail: true });
  if (out === null) return [];
  const files = [];
  const parts = out.split('\0').filter(Boolean);
  for (let i = 0; i < parts.length; i++) {
    const status = parts[i].slice(0, 2);
    files.push(parts[i].slice(3));
    if (status.includes('R') || status.includes('C')) i++;
  }
  return files;
}

/** Files that differ between two commits, or null when either is unknown. */
export function changedBetween(root, a, b) {
  const out = git(root, ['diff', '--name-only', '-z', a, b], { allowFail: true });
  return out === null ? null : out.split('\0').filter(Boolean);
}

export function commitsInRange(root, from, to = 'HEAD', limit = 200) {
  const range = from ? `${from}..${to}` : to;
  const out = git(root, ['log', '--no-color', `--max-count=${limit + 1}`, '--format=%H%x1f%an%x1f%aI%x1f%s%x1f%b%x1e', range], { allowFail: true });
  if (!out) return { commits: [], truncated: false };
  const commits = out.split('\x1e').map((s) => s.replace(/^\n/, '')).filter(Boolean).map((s) => {
    const [sha, author, date, subject, body] = s.split('\x1f');
    return { sha, author, date, subject, body: (body || '').trim() };
  });
  return { commits: commits.slice(0, limit), truncated: commits.length > limit };
}

const isAncestor = (root, a, b) => git(root, ['merge-base', '--is-ancestor', a, b], { allowFail: true }) !== null;

/**
 * The commits that make up a release: (from, to], without the previous release's own commits. Left out:
 *   - merge commits that brought the previous release in (`from` is reachable from a merged-in parent but not from the
 *     first parent: the previous pull request's merge);
 *   - commits that only touch release bookkeeping (`isRecordPath`: releases/ and manifest.out), such as
 *     "Record the gate".
 * `from` itself is never included (git range semantics). Returns { commits: [{ sha, subject, body }], truncated }.
 */
export function releaseCommits(root, from, to = 'HEAD', { isRecordPath = () => false, limit = 200 } = {}) {
  const range = from ? `${from}..${to}` : to;
  const max = limit * 2 + 1;
  const out = git(root, ['-c', 'core.quotePath=false', 'log', '--no-color', '--name-only', `--max-count=${max}`,
    '--format=%x1e%H%x1f%P%x1f%s%x1f%b%x1d', range], { allowFail: true });
  if (!out) return { commits: [], truncated: false };
  const raw = out.split('\x1e').filter((s) => s.trim()).map((s) => {
    const end = s.indexOf('\x1d');
    const [sha, parents, subject, body] = s.slice(0, end).split('\x1f');
    const files = s.slice(end + 1).split('\n').map((f) => f.trim()).filter(Boolean);
    return { sha, parents: parents ? parents.split(' ') : [], subject, body: (body || '').trim(), files };
  });
  const kept = raw.filter((c) => {
    if (c.parents.length > 1) {
      if (!from) return true;
      return !(!isAncestor(root, from, c.parents[0]) && c.parents.slice(1).some((p) => isAncestor(root, from, p)));
    }
    return !(c.files.length && c.files.every((f) => isRecordPath(f)));
  }).map(({ sha, subject, body }) => ({ sha, subject, body }));
  return { commits: kept.slice(0, limit), truncated: kept.length > limit || raw.length === max };
}

function gitRemoteRepository(root) {
  const url = git(root, ['remote', 'get-url', 'origin'], { allowFail: true });
  if (!url) return null;
  const m = /github\.com[/:]([^/]+)\/([^/]+?)(?:\.git)?\/?$/.exec(url);
  return m ? `https://github.com/${m[1]}/${m[2]}` : null;
}

// ---------------------------------------------------------------------------------------------------------------
// Test output parsers
// ---------------------------------------------------------------------------------------------------------------

const ANSI_RE = /\x1b\[[0-9;?]*[ -/]*[@-~]|\x1b\][^\x07]*\x07/g;
const addCounts = (a, b) => (a ? { passed: a.passed + b.passed, failed: a.failed + b.failed, skipped: a.skipped + b.skipped } : { ...b });

function wordCounts(text, map) {
  const r = { passed: 0, failed: 0, skipped: 0 };
  let any = false;
  for (const m of text.matchAll(/(\d+) ([a-z][a-z ]*?)(?=,|\||$|\s*\()/g)) {
    const k = map[m[2].trim()];
    if (k) { r[k] += +m[1]; any = true; }
  }
  return any ? r : null;
}

/** Each parser returns { passed, failed, skipped } or null when the output is not from that runner. */
export const TEST_PARSERS = {
  phpunit(out) {
    let res = null;
    for (const m of out.matchAll(/^OK \((\d+) tests?, \d+ assertions?\)/gm)) res = addCounts(res, { passed: +m[1], failed: 0, skipped: 0 });
    for (const m of out.matchAll(/^Tests: (\d+), Assertions: \d+(.*)$/gm)) {
      const f = {};
      for (const x of m[2].matchAll(/([A-Za-z][A-Za-z ]*?): (\d+)/g)) f[x[1].trim()] = +x[2];
      const failed = (f.Failures || 0) + (f.Errors || 0);
      const skipped = (f.Skipped || 0) + (f.Incomplete || 0);
      res = addCounts(res, { passed: Math.max(0, +m[1] - failed - skipped), failed, skipped });
    }
    return res;
  },
  vitest(out) {
    let res = null;
    for (const m of out.matchAll(/^\s*Tests\s{2,}(.+?)\s*\((\d+)\)\s*$/gm)) {
      const r = wordCounts(m[1], { passed: 'passed', failed: 'failed', skipped: 'skipped', todo: 'skipped' });
      if (r) res = addCounts(res, r);
    }
    return res;
  },
  jest(out) {
    let res = null;
    for (const m of out.matchAll(/^Tests:\s+(.+?),?\s*(\d+) total\s*$/gm)) {
      const r = wordCounts(m[1], { passed: 'passed', failed: 'failed', skipped: 'skipped', todo: 'skipped', pending: 'skipped' });
      if (r) res = addCounts(res, r);
    }
    return res;
  },
  playwright(out) {
    if (!/Running \d+ tests? using \d+ workers?/.test(out)) return null;
    const r = { passed: 0, failed: 0, skipped: 0 };
    const map = { passed: 'passed', flaky: 'passed', failed: 'failed', interrupted: 'failed', skipped: 'skipped', 'did not run': 'skipped' };
    let any = false;
    for (const m of out.matchAll(/^\s+(\d+) (passed|failed|flaky|skipped|interrupted|did not run)\b/gm)) { r[map[m[2]]] += +m[1]; any = true; }
    return any ? r : null;
  },
  cargo(out) {
    let res = null;
    for (const m of out.matchAll(/^test result: (?:ok|FAILED)\. (\d+) passed; (\d+) failed; (\d+) ignored;/gm)) res = addCounts(res, { passed: +m[1], failed: +m[2], skipped: +m[3] });
    return res;
  },
  bun(out) {
    if (!/^Ran \d+ tests? across \d+ files?/m.test(out)) return null;
    const r = { passed: 0, failed: 0, skipped: 0 };
    const map = { pass: 'passed', fail: 'failed', skip: 'skipped', todo: 'skipped' };
    for (const m of out.matchAll(/^\s*(\d+) (pass|fail|skip|todo)\s*$/gm)) r[map[m[2]]] += +m[1];
    return r;
  },
  node(out) {
    let res = null;
    let cur = null;
    for (const m of out.matchAll(/^(?:#|ℹ) (tests|pass|fail|cancelled|skipped|todo) (\d+)\s*$/gm)) {
      if (m[1] === 'tests') { if (cur) res = addCounts(res, cur); cur = { passed: 0, failed: 0, skipped: 0 }; continue; }
      cur = cur || { passed: 0, failed: 0, skipped: 0 };
      if (m[1] === 'pass') cur.passed += +m[2];
      else if (m[1] === 'fail' || m[1] === 'cancelled') cur.failed += +m[2];
      else cur.skipped += +m[2];
    }
    return cur ? addCounts(res, cur) : res;
  },
  go(out) {
    const r = { passed: 0, failed: 0, skipped: 0 };
    let any = false;
    for (const m of out.matchAll(/^\s*--- (PASS|FAIL|SKIP): /gm)) {
      any = true;
      r[m[1] === 'PASS' ? 'passed' : m[1] === 'FAIL' ? 'failed' : 'skipped']++;
    }
    return any ? r : null;
  },
  mocha(out) {
    const r = { passed: 0, failed: 0, skipped: 0 };
    let any = false;
    for (const m of out.matchAll(/^\s+(\d+) (passing|failing|pending)\b/gm)) {
      any = true;
      r[m[2] === 'passing' ? 'passed' : m[2] === 'failing' ? 'failed' : 'skipped'] += +m[1];
    }
    return any ? r : null;
  },
};

/** Sums counts from every runner found in the output. Returns { passed, failed, skipped, runners } or null. */
export function parseTestCounts(output) {
  const text = String(output).replace(ANSI_RE, '').replace(/\r/g, '');
  let total = null;
  const runners = [];
  for (const [name, fn] of Object.entries(TEST_PARSERS)) {
    const r = fn(text);
    if (r) { runners.push(name); total = addCounts(total, r); }
  }
  return total ? { ...total, runners } : null;
}

// ---------------------------------------------------------------------------------------------------------------
// Globs
// ---------------------------------------------------------------------------------------------------------------

function globBody(g) {
  let re = '';
  for (let i = 0; i < g.length; i++) {
    const c = g[i];
    if (c === '*') {
      if (g[i + 1] === '*') {
        const slash = g[i + 2] === '/';
        re += slash ? '(?:.*/)?' : '.*';
        i += slash ? 2 : 1;
      } else re += '[^/]*';
    } else if (c === '?') re += '[^/]';
    else if (c === '{') {
      const j = g.indexOf('}', i);
      if (j < 0) { re += '\\{'; continue; }
      re += `(?:${g.slice(i + 1, j).split(',').map(globBody).join('|')})`;
      i = j;
    } else re += escapeRe(c);
  }
  return re;
}

/** Glob to RegExp. `**` crosses folders, `*` and `?` do not, `{a,b}` alternates. A glob without "/" matches the file
 * name in any folder; a glob with "/" is relative to the repository root. */
export function globToRegExp(glob) {
  let g = glob.replace(/^\.\//, '');
  const anchored = g.replace(/\/$/, '').includes('/');
  if (g.startsWith('/')) g = g.slice(1);
  if (g.endsWith('/')) g += '**';
  return new RegExp(`^${anchored ? '' : '(?:.*/)?'}${globBody(g)}$`);
}

const globsMatcher = (globs) => {
  const res = globs.map(globToRegExp);
  return (f) => res.some((r) => r.test(f));
};

// ---------------------------------------------------------------------------------------------------------------
// Secret scan
// ---------------------------------------------------------------------------------------------------------------

function b64urlJson(s) {
  try { return JSON.parse(Buffer.from(s.replace(/-/g, '+').replace(/_/g, '/'), 'base64').toString('utf8')); } catch { return null; }
}

const CONFIG_FILE_RE = /\.(env|ini|conf|cfg|cnf|properties|ya?ml|toml|json|xml|neon)$/i;
const LOCK_FILE_RE = /(^|\/)(package-lock\.json|npm-shrinkwrap\.json|yarn\.lock|pnpm-lock\.yaml|composer\.lock|Cargo\.lock|bun\.lockb?|Gemfile\.lock|poetry\.lock|go\.sum)$/;
const TEMPLATE_FILE_RE = /\.(example|sample|template|dist|tpl|defaults)(\.[a-z]+)?$/i;
const isConfigFile = (f) => {
  const b = path.posix.basename(f);
  return (CONFIG_FILE_RE.test(b) || /^\.env(\.|$)/.test(b) || /^\.(npmrc|pypirc|netrc|pgpass|my\.cnf)$/.test(b)) && !LOCK_FILE_RE.test(f);
};
const FILE_REFERENCE_RE = /^[\w./-]+\.(?:svg|png|jpe?g|gif|ico|webp|json|ya?ml|toml|pem|key|crt|cer|p12|txt|md|html?)$/i;
const PASSWORD_PLACEHOLDER_RE = /^(?:\$.*|%.*|\{\{.*|<.*>|\(.*\)|.*\$\{.*|env\(.*|.*process\.env.*|.*getenv.*|true|false|yes|no|on|off|null|nil|none|~|x+|\*+|\.+|-+|_+|changeme|change[-_]?me|.*example.*|placeholder.*|your[-_ ].*|redacted|dummy|sample|todo|tbd|secret|password|token|test|testing|required|optional|string|\d{1,3})$/i;

/** Built-in rules. Each: { id, description, re (global, per line), files?(path), test?(match, lines, index) }. */
export const SECRET_RULES = [
  {
    id: 'private-key',
    description: 'private key (PEM)',
    re: /-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY(?: BLOCK)?-----/g,
    test: (m, lines, i) => {
      const after = lines[i].slice(m.index + m[0].length) + '\n' + lines.slice(i + 1, i + 4).join('\n');
      return /[A-Za-z0-9+/=]{40,}/.test(after.replace(/\\n/g, '\n'));
    },
  },
  { id: 'aws-access-key-id', description: 'AWS access key id', re: /\b(?:AKIA|ASIA|ABIA|ACCA)[0-9A-Z]{16}\b/g, test: (m) => !m[0].endsWith('EXAMPLE') },
  {
    id: 'aws-secret-access-key',
    description: 'AWS secret access key',
    re: /aws_?secret_?access_?key["']?\s*[:=]\s*["']?([A-Za-z0-9/+=]{40})(?![A-Za-z0-9/+=])/gi,
    test: (m) => !/EXAMPLE/.test(m[1]),
  },
  { id: 'gcp-service-account-key', description: 'Google Cloud service account key', re: /"private_key_id"\s*:\s*"[0-9a-f]{40}"/g },
  { id: 'gcp-api-key', description: 'Google API key', re: /\bAIza[0-9A-Za-z_-]{35}(?![0-9A-Za-z_-])/g },
  { id: 'github-token', description: 'GitHub token', re: /\b(?:gh[pousr]_[A-Za-z0-9]{36,255}|github_pat_[A-Za-z0-9_]{60,255})\b/g },
  { id: 'slack-token', description: 'Slack token', re: /\bxox[abposr]-\d{6,}-[0-9A-Za-z-]{10,}/g },
  { id: 'slack-webhook', description: 'Slack webhook URL', re: /https:\/\/hooks\.slack\.com\/services\/T[A-Z0-9]{6,}\/B[A-Z0-9]{6,}\/[A-Za-z0-9]{16,}/g },
  {
    id: 'jwt',
    description: 'JSON Web Token with a real-looking payload',
    re: /\beyJ[A-Za-z0-9_-]{8,}\.eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{16,}/g,
    test: (m) => {
      const [h, p] = m[0].split('.');
      const H = b64urlJson(h);
      const P = b64urlJson(p);
      if (!isObject(H) || !isObject(P) || !H.alg || String(H.alg).toLowerCase() === 'none') return false;
      if (!['sub', 'iss', 'aud', 'exp', 'iat', 'nbf', 'email', 'user_id', 'uid', 'jti', 'scope', 'role'].some((k) => k in P)) return false;
      if (P.sub === '1234567890' || /john doe|example|dummy|fake|placeholder/i.test(JSON.stringify(P))) return false;
      return true;
    },
  },
  {
    id: 'password-in-config',
    description: 'password or secret written into a config file',
    files: (f) => isConfigFile(f) && !TEMPLATE_FILE_RE.test(path.posix.basename(f)),
    re: /(?:^|[^A-Za-z0-9_])([A-Za-z0-9_.-]*(?:password|passwd|pwd|secret|secret[_-]?key(?:[_-]?base)?|(?:access|auth|api|bearer|refresh)[_-]?token|api[_-]?key|private[_-]?key|access[_-]?key))["']?\s*[:=]\s*(?:"([^"]*)"|'([^']*)'|([^\s"'#,;}\]]*))/gi,
    test: (m) => {
      const v = (m[2] ?? m[3] ?? m[4] ?? '').trim();
      if (m.input && m.input[m.index + m[0].indexOf(m[1]) - 1] === '{') return false; // ${VAR:-default}
      return v.length >= 4 && !PASSWORD_PLACEHOLDER_RE.test(v) && !FILE_REFERENCE_RE.test(v);
    },
    secret: (m) => `${m[1]}=${maskSecret((m[2] ?? m[3] ?? m[4] ?? '').trim())}`,
  },
];

const ENV_FILE_RULE = { id: 'env-file', description: 'committed .env file' };
const isEnvFile = (f) => {
  const b = path.posix.basename(f);
  return /^\.env(\..+)?$/.test(b) && !/\.(example|sample|template|dist|defaults)$/i.test(b);
};

function maskSecret(s) {
  const t = String(s);
  if (t.length <= 8) return `${t.slice(0, 2)}…`;
  return `${t.slice(0, 4)}…${t.slice(-2)} (${t.length} chars)`;
}

/** Parses `.wsrel-secrets-allow`: one `<glob>[@<rule>] <reason>` per line, # comments. */
export function parseAllowList(text) {
  const entries = [];
  const errors = [];
  String(text).split(/\r?\n/).forEach((raw, i) => {
    const line = raw.trim();
    if (!line || line.startsWith('#')) return;
    const m = /^(\S+)\s+(.+)$/.exec(line);
    const reason = m ? m[2].replace(/^#\s*/, '').trim() : '';
    if (!m || !reason) { errors.push(`line ${i + 1}: "${line}" needs a reason after the path`); return; }
    const at = m[1].lastIndexOf('@');
    const glob = at > 0 ? m[1].slice(0, at) : m[1];
    const rule = at > 0 ? m[1].slice(at + 1) : null;
    if (rule && rule !== ENV_FILE_RULE.id && !SECRET_RULES.some((r) => r.id === rule)) { errors.push(`line ${i + 1}: unknown rule "${rule}"`); return; }
    entries.push({ glob, rule, reason, line: i + 1, re: globToRegExp(glob), used: 0 });
  });
  return { entries, errors };
}

function listFiles(root) {
  if (isGitRepo(root)) {
    const out = git(root, ['ls-files', '-z', '--cached', '--others', '--exclude-standard'], { allowFail: true }) || '';
    return [...new Set(out.split('\0').filter(Boolean))];
  }
  const files = [];
  const walk = (dir) => {
    for (const e of fs.readdirSync(path.join(root, dir), { withFileTypes: true })) {
      if (e.name === '.git' || e.name === 'node_modules') continue;
      const rel = dir ? `${dir}/${e.name}` : e.name;
      if (e.isDirectory()) walk(rel);
      else if (e.isFile()) files.push(rel);
    }
  };
  walk('');
  return files;
}

/** Scans the repository's tracked and untracked (not ignored) files. Returns { files, findings, allowed, allowErrors, unusedAllow }. */
export function scanSecrets(root, cfg) {
  const allowFile = path.join(root, cfg.secretScan.allowFile);
  const allow = fs.existsSync(allowFile) ? parseAllowList(fs.readFileSync(allowFile, 'utf8')) : { entries: [], errors: [] };
  const exclude = globsMatcher(cfg.secretScan.exclude || []);
  const findings = [];
  let scanned = 0;
  for (const f of listFiles(root)) {
    if (exclude(f)) continue;
    const abs = path.join(root, f);
    let st;
    try { st = fs.lstatSync(abs); } catch { continue; }
    if (!st.isFile() || st.size > 5 * 1024 * 1024) continue;
    const buf = fs.readFileSync(abs);
    if (buf.subarray(0, 8000).includes(0)) continue;
    scanned++;
    const found = [];
    if (isEnvFile(f)) found.push({ rule: ENV_FILE_RULE.id, description: ENV_FILE_RULE.description, file: f, line: 1, preview: path.posix.basename(f) });
    const lines = buf.toString('utf8').split(/\r?\n/);
    for (const rule of SECRET_RULES) {
      if (rule.files && !rule.files(f)) continue;
      lines.forEach((line, i) => {
        if (line.length > 20000) return;
        for (const m of line.matchAll(rule.re)) {
          if (rule.test && !rule.test(m, lines, i)) continue;
          found.push({ rule: rule.id, description: rule.description, file: f, line: i + 1, preview: rule.secret ? rule.secret(m) : maskSecret(m[0].trim()) });
        }
      });
    }
    for (const x of found) {
      const a = allow.entries.find((e) => e.re.test(f) && (!e.rule || e.rule === x.rule));
      if (a) { a.used++; x.allowed = true; x.reason = a.reason; } else x.allowed = false;
      findings.push(x);
    }
  }
  return {
    files: scanned,
    findings: findings.filter((x) => !x.allowed),
    allowed: findings.filter((x) => x.allowed),
    allowErrors: allow.errors,
    unusedAllow: allow.entries.filter((e) => !e.used).map((e) => `${cfg.secretScan.allowFile}:${e.line}: ${e.glob}${e.rule ? `@${e.rule}` : ''}`),
  };
}

/** Replaces anything that looks like a secret in a log with [redacted]. */
export function redactSecrets(text) {
  const lines = String(text).split('\n');
  return lines.map((line, i) => {
    let out = line;
    for (const rule of SECRET_RULES) {
      if (rule.files) continue;
      const cur = out;
      for (const m of [...cur.matchAll(rule.re)].reverse()) {
        if (rule.test && !rule.test(m, [cur, ...lines.slice(i + 1)], 0)) continue;
        out = out.slice(0, m.index) + '[redacted]' + out.slice(m.index + m[0].length);
      }
    }
    return out;
  }).join('\n');
}

// ---------------------------------------------------------------------------------------------------------------
// tests-touched
// ---------------------------------------------------------------------------------------------------------------

export const DEFAULT_TEST_GLOBS = ['**/test/**', '**/tests/**', '**/__tests__/**', '**/spec/**', '**/specs/**', '**/e2e/**',
  '**/testdata/**', '**/fixtures/**', '**/*.test.*', '**/*.spec.*', '**/*_test.*', '**/test_*.py', '**/*Test.php',
  '**/*Test.java', '**/*Test.kt', '**/*Tests.swift', '**/*Tests.cs', '**/*.test', '**/conftest.py'];
export const DEFAULT_SOURCE_GLOBS = ['**/*.{php,js,mjs,cjs,jsx,ts,tsx,mts,cts,vue,svelte,rs,go,py,rb,java,kt,kts,swift,c,h,cc,cpp,hpp,cs,m,mm,sh,lua,dart,scala,ex,exs,sql}'];
export const DEFAULT_IGNORE_GLOBS = ['**/vendor/**', '**/node_modules/**', '**/dist/**', '**/build/**', '**/*.d.ts', '**/*.min.js', 'tools/wsrel/**'];
const RUST_TEST_MARKER_RE = /^\+.*(#\[(?:tokio::)?test\b|#\[cfg\(test\)\]|#\[rstest\b)/m;

/** Splits changed files into test, source and other. */
export function classifyFiles(files, testsCfg = {}) {
  const ignore = globsMatcher([...DEFAULT_IGNORE_GLOBS, ...(testsCfg.ignoreGlobs || [])]);
  const isTest = globsMatcher([...DEFAULT_TEST_GLOBS, ...(testsCfg.testGlobs || [])]);
  const isSource = globsMatcher([...DEFAULT_SOURCE_GLOBS, ...(testsCfg.sourceGlobs || [])]);
  const out = { tests: [], sources: [], other: [] };
  for (const f of files) {
    if (ignore(f)) out.other.push(f);
    else if (isTest(f)) out.tests.push(f);
    else if (isSource(f)) out.sources.push(f);
    else out.other.push(f);
  }
  return out;
}

export function findNoTestsMarker(text) {
  const m = /\[no-tests:\s*([^\]\n]*\S)\s*\]/i.exec(String(text || ''));
  return m ? m[1].trim() : null;
}

// ---------------------------------------------------------------------------------------------------------------
// Release records
// ---------------------------------------------------------------------------------------------------------------

export const CHECK_STATUSES = ['passed', 'failed', 'skipped', 'unknown'];
export const DEPLOY_STATUSES = ['pending', 'succeeded', 'failed', 'rolled_back'];

export function newRecord(app, version) {
  return {
    schemaVersion: SCHEMA_VERSION, app, version, build: null, date: null, commit: null, previous: null,
    changes: [], roadmap: [], commits: [], checks: {}, gate: null, deployments: [],
  };
}

const readJson = (file) => JSON.parse(fs.readFileSync(file, 'utf8'));
const writeJson = (file, data) => {
  fs.mkdirSync(path.dirname(file), { recursive: true });
  fs.writeFileSync(file, `${JSON.stringify(data, null, 2)}\n`);
};

export function requiredChecks(cfg) {
  return Object.entries(cfg.checks).filter(([, c]) => c.required !== false).map(([n]) => n);
}

/** The gate verdict over a record's check results for one commit. */
export function computeGate(cfg, record, head, { at, where, dirty }) {
  const required = requiredChecks(cfg);
  const failed = [];
  const missing = [];
  for (const name of required) {
    const r = record.checks?.[name];
    if (!r || !head || r.commit !== head) missing.push(name);
    else if (r.status !== 'passed') failed.push(name);
  }
  return { passed: Boolean(head) && !failed.length && !missing.length && !dirty, at, commit: head, where, dirty: Boolean(dirty), required, failed, missing };
}

// ---------------------------------------------------------------------------------------------------------------
// Context
// ---------------------------------------------------------------------------------------------------------------

function makeContext(io, args) {
  const { cfg, root, file, warnings } = loadConfig({ cwd: io.cwd, root: args.root, config: args.config });
  for (const w of warnings) io.err(`wsrel: warning: ${w}\n`);
  const ctx = {
    io, cfg, root, configFile: file, args,
    now: () => (io.env.WSREL_NOW ? new Date(io.env.WSREL_NOW) : new Date()),
    rel: (...p) => path.join(root, ...p),
    exists: (p) => fs.existsSync(path.join(root, p)),
    read: (p) => fs.readFileSync(path.join(root, p), 'utf8'),
    write: (p, text) => { fs.mkdirSync(path.dirname(path.join(root, p)), { recursive: true }); fs.writeFileSync(path.join(root, p), text); },
  };
  ctx.today = () => ctx.now().toISOString().slice(0, 10);
  ctx.iso = () => ctx.now().toISOString().replace(/\.\d{3}Z$/, 'Z');
  ctx.versionValues = () => {
    const refs = [cfg.versionSource, ...cfg.alsoVersionFiles].map(normalizeVersionRef);
    return refs.map((r) => ({ label: r.label, values: readVersionRef(root, r) }));
  };
  ctx.version = () => {
    const v = readVersionRef(root, cfg.versionSource)[0];
    if (!isSemver(v)) throw usageError(`the version in ${normalizeVersionRef(cfg.versionSource).label} is "${v}", not x.y.z`);
    return v;
  };
  ctx.changelogText = () => {
    if (!ctx.exists(cfg.changelog.file)) throw usageError(`${cfg.changelog.file} does not exist`);
    return ctx.read(cfg.changelog.file);
  };
  ctx.changelogOpts = { groups: cfg.changelog.groups, strictSince: cfg.changelog.strictSince };
  ctx.changelog = () => parseChangelog(ctx.changelogText(), cfg.changelog.style, ctx.changelogOpts);
  ctx.recordFile = (version) => path.join(root, cfg.releases.dir, `${version}.json`);
  ctx.readRecord = (version) => {
    const f = ctx.recordFile(version);
    if (!fs.existsSync(f)) return null;
    try { return readJson(f); } catch (e) { throw failure(`${path.relative(root, f)} is not valid JSON: ${e.message}`); }
  };
  ctx.writeRecord = (record) => writeJson(ctx.recordFile(record.version), record);
  ctx.allRecords = () => {
    const dir = path.join(root, cfg.releases.dir);
    if (!fs.existsSync(dir)) return [];
    return fs.readdirSync(dir).filter((f) => f.endsWith('.json')).map((f) => {
      try { return readJson(path.join(dir, f)); } catch (e) { throw failure(`${cfg.releases.dir}/${f} is not valid JSON: ${e.message}`); }
    }).sort((a, b) => {
      if (a.version === 'unreleased') return -1;
      if (b.version === 'unreleased') return 1;
      return isSemver(a.version) && isSemver(b.version) ? compareSemver(b.version, a.version) : 0;
    });
  };
  /** The record the gate and deployments use: releases/unreleased.json while [Unreleased] has entries. */
  ctx.active = () => {
    const unreleased = unreleasedHasEntries(ctx.changelog());
    const current = ctx.version();
    const version = unreleased ? 'unreleased' : current;
    let record = ctx.readRecord(version);
    if (!record) {
      record = newRecord(cfg.app, version);
      if (unreleased) record.base_version = current;
    }
    return { version, current, unreleased, record };
  };
  ctx.roadmap = () => {
    if (!cfg.roadmap) return null;
    if (!ctx.exists(cfg.roadmap.file)) throw failure(`${cfg.roadmap.file} does not exist (roadmap.file in ${CONFIG_FILE})`);
    const text = ctx.read(cfg.roadmap.file);
    try { return { text, doc: parseYaml(text) }; } catch (e) {
      if (e instanceof YamlError) throw failure(`${cfg.roadmap.file}: ${e.message}`);
      throw e;
    }
  };
  /** Paths a commit may change after the gate ran without making the gate stale. */
  ctx.isRecordPath = (f) => f.startsWith(`${cfg.releases.dir}/`) || (cfg.manifest.out && f === cfg.manifest.out);
  ctx.dirtyFiles = () => changedTrackedFiles(root).filter((f) => !ctx.isRecordPath(f));
  ctx.repository = () => cfg.repository || gitRemoteRepository(root);
  return ctx;
}

function nextBuildNumber(ctx, args) {
  if (args.build !== undefined) {
    const n = Number(args.build);
    if (!Number.isInteger(n) || n < 0) throw usageError('--build must be a whole number');
    return n;
  }
  const env = ctx.io.env;
  if (env.WSREL_BUILD && /^\d+$/.test(env.WSREL_BUILD)) return Number(env.WSREL_BUILD);
  const { numberFrom, offset } = ctx.cfg.build;
  if (numberFrom === 'ci-run' && env.GITHUB_RUN_NUMBER && /^\d+$/.test(env.GITHUB_RUN_NUMBER)) return offset + Number(env.GITHUB_RUN_NUMBER);
  const max = ctx.allRecords().reduce((m, r) => (Number.isInteger(r.build) ? Math.max(m, r.build) : m), offset);
  return max + 1;
}

function previousReleaseRef(ctx, version) {
  if (!version) return null;
  for (const tag of [`v${version}`, version, `${ctx.cfg.app}-v${version}`]) {
    const sha = resolveCommit(ctx.root, `refs/tags/${tag}`);
    if (sha) return sha;
  }
  const rec = ctx.readRecord(version);
  return rec?.commit ? resolveCommit(ctx.root, rec.commit) : null;
}

/**
 * Fills a record's `commits` and each change's PR and commit links from the changelog section `rel` and the release's
 * commits (`from`, `to`], as releaseCommits() picks them. Returns the commits.
 */
function fillHistory(ctx, record, rel, from, to = 'HEAD') {
  const { commits, truncated } = releaseCommits(ctx.root, from, to, { isRecordPath: ctx.isRecordPath });
  record.changes = changesWithCommits(rel, commits);
  record.commits = commits.map((k) => ({ sha: k.sha, subject: k.subject }));
  if (truncated) record.commits_truncated = true;
  else delete record.commits_truncated;
  return commits;
}

/**
 * Before the gate records results: refreshes the active record's commits and change links for
 * previous-release..HEAD, so the release's own commits (made after bump) are in the record. Seeded records keep the
 * range seed gave them. Returns a warning, or null.
 */
function refreshHistory(ctx, active, record, head) {
  if (!head || record.seeded) return null;
  const parsed = ctx.changelog();
  let rel;
  let previous;
  if (active.version === 'unreleased') {
    rel = findUnreleased(parsed);
    previous = active.current;
  } else {
    rel = findRelease(parsed, active.version);
    previous = record.previous ?? parsed.releases.find((r) => !r.unreleased && isSemver(r.version) && compareSemver(r.version, active.version) < 0)?.version ?? null;
  }
  if (!rel) return null;
  const from = previous ? previousReleaseRef(ctx, previous) : null;
  if (previous && !from) return `cannot find the commit of the previous release ${previous} (no tag v${previous} or ${previous}, no commit in its record); commits were not refreshed`;
  fillHistory(ctx, record, rel, from, head);
  return null;
}

function changesWithCommits(rel, commits) {
  return releaseChanges(rel).map((c) => {
    const matched = c.prs.length ? commits.filter((k) => findPrNumbers(`${k.subject}\n${k.body}`).some((n) => c.prs.includes(n))).map((k) => k.sha) : [];
    const change = { type: c.type, summary: c.text, prs: c.prs, commits: matched };
    if (c.area) change.area = c.area;
    return change;
  });
}

/** Evaluates whether the record's gate covers `head`. Returns { ok, state, reasons }. */
function evaluateGate(ctx, record, head) {
  const reasons = [];
  const g = record?.gate;
  if (!record || !g) return { ok: false, state: 'none', reasons: ['the gate has not run for this release (run wsrel gate)'] };
  let stale = false;
  if (!head) reasons.push('not a git checkout, so the HEAD commit is unknown');
  else if (g.commit !== head) {
    const changed = g.commit ? changedBetween(ctx.root, g.commit, head) : null;
    if (changed === null) { stale = true; reasons.push(`the gate ran on ${short(g.commit)}, which this checkout does not have`); }
    else {
      const other = changed.filter((f) => !ctx.isRecordPath(f));
      if (other.length) {
        stale = true;
        reasons.push(`the gate ran on ${short(g.commit)}; HEAD ${short(head)} changes ${other.length} file(s) since (${other.slice(0, 5).join(', ')}${other.length > 5 ? ', …' : ''}). Run wsrel gate again`);
      }
    }
  }
  if (g.dirty) reasons.push('the gate ran on a working tree with uncommitted changes');
  if (!g.passed) reasons.push(`the gate did not pass${g.failed?.length ? ` (failed: ${g.failed.join(', ')})` : ''}${g.missing?.length ? ` (missing: ${g.missing.join(', ')})` : ''}`);
  for (const name of requiredChecks(ctx.cfg)) {
    const r = record.checks?.[name];
    if (!r) reasons.push(`required check "${name}" has no result`);
    else if (r.commit !== g.commit) reasons.push(`required check "${name}" ran on ${short(r.commit)}, not on the gate commit ${short(g.commit)}`);
    else if (r.status !== 'passed') reasons.push(`required check "${name}" ${r.status}`);
  }
  const ok = reasons.length === 0;
  return { ok, state: ok ? 'passed' : stale ? 'stale' : 'failed', reasons };
}

function latestDeployments(records, environments) {
  const latest = {};
  for (const r of records) {
    for (const d of r.deployments || []) {
      const cur = latest[d.env];
      if (!cur || String(d.at) > String(cur.at)) latest[d.env] = { ...d, version: d.version ?? r.version };
    }
  }
  const envs = [...new Set([...environments, ...Object.keys(latest)])];
  return envs.map((env) => (latest[env]
    ? { env, status: latest[env].status, version: latest[env].version, build: latest[env].build ?? null, at: latest[env].at, by: latest[env].by ?? null, commit: latest[env].commit ?? null, url: latest[env].url ?? null }
    : { env, status: 'none', version: null, build: null, at: null, by: null, commit: null, url: null }));
}

// ---------------------------------------------------------------------------------------------------------------
// Commands
// ---------------------------------------------------------------------------------------------------------------

function emit(ctx, json, lines) {
  if (ctx.args.json) ctx.io.out(`${JSON.stringify(json, null, 2)}\n`);
  else if (lines.length) ctx.io.out(`${lines.join('\n')}\n`);
}

function cmdStatus(ctx) {
  const { cfg } = ctx;
  const version = ctx.version();
  const head = headCommit(ctx.root);
  const active = ctx.active();
  const records = ctx.allRecords();
  const current = ctx.readRecord(version);
  const parsed = ctx.changelog();
  const gate = evaluateGate(ctx, active.record.gate ? active.record : null, head);
  const deployments = latestDeployments(records, cfg.environments);
  let roadmap = null;
  if (cfg.roadmap && ctx.exists(cfg.roadmap.file)) {
    try { roadmap = roadmapCounts(validateRoadmap(ctx.roadmap().doc, version).items); } catch { roadmap = null; }
  }
  const date = current?.date ?? findRelease(parsed, version)?.date ?? null;
  const json = {
    app: cfg.app, name: cfg.name, version, build: current?.build ?? null, date, head,
    unreleased: active.unreleased, record: path.relative(ctx.root, ctx.recordFile(active.version)),
    gate: { state: gate.state, ok: gate.ok, commit: active.record.gate?.commit ?? null, at: active.record.gate?.at ?? null, where: active.record.gate?.where ?? null, reasons: gate.reasons },
    deployments, roadmap,
  };
  const lines = [
    `${cfg.name} (${cfg.app})`,
    `  version     ${version}${current?.build != null ? ` (build ${current.build})` : ''}${date ? `, released ${date}` : ''}${active.unreleased ? ' + unreleased changes' : ''}`,
    `  gate        ${gate.state}${active.record.gate ? ` for ${short(active.record.gate.commit)} (${active.record.gate.where}, ${active.record.gate.at})` : ''}${head ? `; HEAD ${short(head)}` : ''}`,
    ...gate.reasons.map((r) => `              - ${r}`),
    `  deployments ${deployments.length ? deployments.map((d) => `${d.env}: ${d.status}${d.version ? ` ${d.version}` : ''}${d.at ? ` (${d.at})` : ''}`).join('; ') : 'no environments configured'}`,
  ];
  if (roadmap) lines.push(`  roadmap     ${ROADMAP_STATUSES.map((s) => `${roadmap[s]} ${ROADMAP_STATUS_TITLES[s].toLowerCase()}`).join(', ')}`);
  emit(ctx, json, lines);
  return EXIT.OK;
}

function checkVersionAgreement(ctx) {
  const problems = [];
  let values;
  try { values = ctx.versionValues(); } catch (e) { return { problems: [e.message], values: [] }; }
  const source = values[0].values[0];
  if (!isSemver(source)) problems.push(`${values[0].label} holds "${source}", not a version x.y.z`);
  for (const v of values) {
    const bad = v.values.filter((x) => x !== source);
    if (bad.length) problems.push(`${v.label} holds ${[...new Set(bad)].join(', ')}, not ${source}`);
  }
  return { problems, values, version: source };
}

async function cmdBump(ctx, args) {
  const { cfg, root } = ctx;
  const level = args._[0];
  if (!level) throw usageError('usage: wsrel bump patch|minor|major|x.y.z [--date YYYY-MM-DD] [--build N]');
  const agree = checkVersionAgreement(ctx);
  if (agree.problems.length) throw failure('the version files disagree; fix them before bumping', agree.problems);
  const current = agree.version;
  const target = nextVersion(current, level);
  const date = args.date || ctx.today();
  if (!validDate(date)) throw usageError(`--date must be YYYY-MM-DD, not "${date}"`);
  let parsed = ctx.changelog();
  if (parsed.errors.length) throw failure(`${cfg.changelog.file} has errors`, changelogProblems(parsed, cfg, null));
  const hasUnreleased = unreleasedHasEntries(parsed);
  if (!hasUnreleased && !findRelease(parsed, target) && !args['allow-empty'] && !cfg.bumpCommand) {
    throw failure(`nothing to release: add entries under "## [Unreleased]" in ${cfg.changelog.file} first (or pass --allow-empty)`);
  }
  if (cfg.changelog.style === 'office' && !findUnreleased(parsed) && !findRelease(parsed, target) && !cfg.bumpCommand) {
    throw failure(`${cfg.changelog.file} has neither "## Unreleased" nor "## ${target}"; write the section first`);
  }
  let rm = null;
  if (cfg.roadmap && ctx.exists(cfg.roadmap.file)) {
    rm = ctx.roadmap();
    const v = validateRoadmap(rm.doc, null);
    if (v.errors.length) throw failure(`${cfg.roadmap.file} is not valid`, v.errors.map((e) => `${cfg.roadmap.file}:${e.line ?? '?'}: ${e.id ? `${e.id}: ` : ''}${e.message}`));
  }

  // Files bump writes before it knows whether the release has changes; restored if it has none.
  const snapshot = new Map();
  for (const f of new Set([...[cfg.versionSource, ...cfg.alsoVersionFiles].map((r) => normalizeVersionRef(r).file), cfg.changelog.file])) {
    snapshot.set(f, ctx.exists(f) ? ctx.read(f) : null);
  }
  const changedBefore = new Set(changedTrackedFiles(root));

  // 1. Version files.
  let version = target;
  if (cfg.bumpCommand) {
    const cmd = cfg.bumpCommand.replaceAll('{level}', isSemver(level) ? target : level).replaceAll('{version}', target).replaceAll('{date}', date);
    ctx.io.err(`wsrel: running ${cmd}\n`);
    const r = spawnSync(cmd, { cwd: root, shell: true, encoding: 'utf8', env: ctx.io.env });
    if (r.stdout) ctx.io.err(r.stdout);
    if (r.stderr) ctx.io.err(r.stderr);
    if (r.status !== 0) throw failure(`the bump command failed (exit ${r.status ?? r.signal}): ${cmd}`);
    version = ctx.version();
    if (version === current) throw failure(`the bump command did not change the version (still ${current})`);
    if (version !== target) ctx.io.err(`wsrel: warning: the bump command set ${version}, wsrel expected ${target}\n`);
    for (const ref of cfg.alsoVersionFiles) {
      if (readVersionRef(root, ref).some((x) => x !== version)) writeVersionRef(root, ref, version);
    }
  } else {
    for (const ref of [cfg.versionSource, ...cfg.alsoVersionFiles]) writeVersionRef(root, ref, version);
  }

  // 2. Changelog.
  let text = ctx.changelogText();
  parsed = parseChangelog(text, cfg.changelog.style, ctx.changelogOpts);
  if (!findRelease(parsed, version)) {
    if (!findUnreleased(parsed)) throw failure(`${cfg.changelog.file} has no Unreleased section and no section for ${version}`);
    text = releaseUnreleasedText(text, cfg.changelog.style, version, date, ctx.changelogOpts);
    ctx.write(cfg.changelog.file, text);
  } else if (cfg.changelog.requireUnreleased && !findUnreleased(parsed)) {
    const first = parsed.releases[0];
    const lines = text.split('\n');
    lines.splice(first.line - 1, 0, cfg.changelog.style === 'office' ? '## Unreleased' : '## [Unreleased]', '');
    text = lines.join('\n');
    ctx.write(cfg.changelog.file, text);
  }
  parsed = parseChangelog(text, cfg.changelog.style, ctx.changelogOpts);
  const rel = findRelease(parsed, version);

  // A release with no changes is almost always a mistake (an empty section, or a bump script that matched the wrong
  // "## [Unreleased]"): refuse it unless asked for.
  if (!releaseChanges(rel).length && !args['allow-empty']) {
    for (const [f, t] of snapshot) {
      if (t === null) fs.rmSync(ctx.rel(f), { force: true });
      else ctx.write(f, t);
    }
    const others = changedTrackedFiles(root).filter((f) => !changedBefore.has(f) && !snapshot.has(f));
    throw failure(`the ${version} section of ${cfg.changelog.file} has no changes, so nothing would be recorded; ` +
      'add entries (under "## [Unreleased]", as ### groups with - bullets) or pass --allow-empty. The version files and changelog were restored', others.length
      ? [`the bump command also changed ${others.join(', ')}: undo with git checkout -- <file>`]
      : []);
  }

  // 3. Roadmap.
  let marked = [];
  if (rm) {
    marked = (rm.doc?.items || []).filter((it) => isObject(it) && String(it.target) === version && it.status === 'testing').map((it) => it.id);
    if (marked.length) {
      const newText = markRoadmapReleased(rm.text, rm.doc, marked, version);
      ctx.write(cfg.roadmap.file, newText);
      rm = { text: newText, doc: parseYaml(newText) };
    }
    if (cfg.roadmap.render) ctx.write(cfg.roadmap.render, renderRoadmap(validateRoadmap(rm.doc, version).items, cfg));
  }

  // 4. Release record.
  if (ctx.readRecord(version)) throw failure(`${cfg.releases.dir}/${version}.json already exists`);
  const pending = ctx.readRecord('unreleased');
  const record = newRecord(cfg.app, version);
  Object.assign(record, {
    build: nextBuildNumber(ctx, args),
    date: rel?.date ?? date,
    previous: current,
    roadmap: rm ? (rm.doc?.items || []).filter((it) => isObject(it) && it.released_in === version).map((it) => it.id) : [],
    checks: pending?.checks ?? {},
    gate: pending?.gate ?? null,
    deployments: pending?.deployments ?? [],
  });
  // The release commit does not exist yet: gate, which runs on the committed release, refreshes these.
  fillHistory(ctx, record, rel, previousReleaseRef(ctx, current));
  ctx.writeRecord(record);
  if (pending) fs.rmSync(ctx.recordFile('unreleased'));

  emit(ctx, { ok: true, previous: current, version, build: record.build, date: record.date, changes: record.changes.length, roadmap: marked, record: path.relative(root, ctx.recordFile(version)) }, [
    `Released ${current} -> ${version} (build ${record.build}, ${record.date})`,
    `  ${record.changes.length} change(s) from ${cfg.changelog.file}; ${record.commits.length} commit(s) since ${current}`,
    marked.length ? `  roadmap: ${marked.join(', ')} marked released` : '  roadmap: no items were waiting in testing for this version',
    `  record: ${path.relative(root, ctx.recordFile(version))}`,
    '  Next: commit, run wsrel gate, commit the record.',
  ]);
  return EXIT.OK;
}

function cmdChangelog(ctx, args) {
  const sub = args._[0];
  if (sub === 'check') {
    const parsed = ctx.changelog();
    const problems = changelogProblems(parsed, ctx.cfg, ctx.version());
    const warnings = parsed.warnings.map((w) => `${ctx.cfg.changelog.file}:${w.line}: ${w.message}`);
    emit(ctx, { ok: !problems.length, problems, warnings }, [
      ...problems.map((p) => `✗ ${p}`), ...warnings.map((w) => `! ${w}`),
      problems.length ? `${ctx.cfg.changelog.file}: ${problems.length} problem(s)` : `${ctx.cfg.changelog.file}: ok (${parsed.releases.length} section(s))`,
    ]);
    return problems.length ? EXIT.FAILED : EXIT.OK;
  }
  if (sub === 'show') {
    const parsed = ctx.changelog();
    const want = args._[1];
    const releases = parsed.releases.filter((r) => !want || r.version.toLowerCase() === want.toLowerCase())
      .map((r) => ({ version: r.version, unreleased: r.unreleased, date: r.date, yanked: r.yanked, changes: releaseChanges(r) }));
    if (want && !releases.length) throw failure(`no section ${want} in ${ctx.cfg.changelog.file}`);
    emit(ctx, { style: parsed.style, releases, errors: parsed.errors }, releases.flatMap((r) => [
      `## ${r.version}${r.date ? ` (${r.date})` : ''}`, ...r.changes.map((c) => `  [${c.type}]${c.area ? ` ${c.area}:` : ''} ${c.text.split('\n')[0]}${c.prs.length ? ` (PR ${c.prs.map((n) => `#${n}`).join(', ')})` : ''}`),
    ]));
    return EXIT.OK;
  }
  throw usageError('usage: wsrel changelog check|show [version]');
}

function roadmapReport(ctx, version) {
  const rm = ctx.roadmap();
  const v = validateRoadmap(rm.doc, version);
  const fmt = (e) => `${ctx.cfg.roadmap.file}:${e.line ?? '?'}: ${e.id ? `${e.id}: ` : ''}${e.message}`;
  const problems = v.errors.map(fmt);
  if (!problems.length && ctx.cfg.roadmap.render) {
    const want = renderRoadmap(v.items, ctx.cfg);
    if (!ctx.exists(ctx.cfg.roadmap.render)) problems.push(`${ctx.cfg.roadmap.render} does not exist: run wsrel roadmap render`);
    else if (ctx.read(ctx.cfg.roadmap.render) !== want) problems.push(`${ctx.cfg.roadmap.render} is out of date: run wsrel roadmap render`);
  }
  return { v, problems, warnings: v.warnings.map(fmt) };
}

function cmdRoadmap(ctx, args) {
  const sub = args._[0];
  if (!ctx.cfg.roadmap) throw usageError(`no "roadmap" in ${CONFIG_FILE}`);
  const version = ctx.version();
  if (sub === 'check') {
    const { v, problems, warnings } = roadmapReport(ctx, version);
    emit(ctx, { ok: !problems.length, problems, warnings, counts: roadmapCounts(v.items) }, [
      ...problems.map((p) => `✗ ${p}`), ...warnings.map((w) => `! ${w}`),
      problems.length ? `${ctx.cfg.roadmap.file}: ${problems.length} problem(s)` : `${ctx.cfg.roadmap.file}: ok (${v.items.length} item(s))`,
    ]);
    return problems.length ? EXIT.FAILED : EXIT.OK;
  }
  if (sub === 'render') {
    const rm = ctx.roadmap();
    const v = validateRoadmap(rm.doc, version);
    if (v.errors.length) {
      throw failure(`${ctx.cfg.roadmap.file} is not valid`, v.errors.map((e) => `${ctx.cfg.roadmap.file}:${e.line ?? '?'}: ${e.id ? `${e.id}: ` : ''}${e.message}`));
    }
    const md = renderRoadmap(v.items, ctx.cfg);
    const out = args.out || ctx.cfg.roadmap.render;
    if (args.stdout || !out) { ctx.io.out(md); return EXIT.OK; }
    ctx.write(out, md);
    emit(ctx, { ok: true, file: out }, [`wrote ${out}`]);
    return EXIT.OK;
  }
  throw usageError('usage: wsrel roadmap check|render');
}

function runShell(cmd, { cwd, env, timeoutS, stream }) {
  return new Promise((resolve) => {
    const start = Date.now();
    const child = spawn(cmd, { cwd, env, shell: true, stdio: ['ignore', 'pipe', 'pipe'], detached: process.platform !== 'win32' });
    let buf = '';
    const MAX = 4 * 1024 * 1024;
    const onData = (d) => {
      const s = d.toString();
      if (stream) stream(s);
      buf += s;
      if (buf.length > MAX) buf = buf.slice(-MAX);
    };
    child.stdout.on('data', onData);
    child.stderr.on('data', onData);
    let timedOut = false;
    const kill = (sig) => { try { if (process.platform !== 'win32') process.kill(-child.pid, sig); else child.kill(sig); } catch { /* gone */ } };
    const timer = setTimeout(() => { timedOut = true; kill('SIGTERM'); setTimeout(() => kill('SIGKILL'), 5000).unref(); }, timeoutS * 1000);
    child.on('error', (e) => { buf += `\n${e.message}\n`; });
    child.on('close', (code, signal) => {
      clearTimeout(timer);
      resolve({ code: code ?? (signal ? 128 : 1), signal, output: buf, timedOut, duration: (Date.now() - start) / 1000 });
    });
  });
}

function logTail(output, maxLines = 40, maxChars = 4000) {
  const lines = redactSecrets(String(output).replace(ANSI_RE, '').replace(/\r/g, '')).trimEnd().split('\n');
  let tail = lines.slice(-maxLines).join('\n');
  if (tail.length > maxChars) tail = tail.slice(-maxChars);
  return tail;
}

async function cmdGate(ctx, args) {
  const { cfg, root, io } = ctx;
  const names = Object.keys(cfg.checks);
  if (!names.length) throw usageError(`no checks in ${CONFIG_FILE}`);
  const only = args.only ? String(args.only).split(',').map((s) => s.trim()).filter(Boolean) : null;
  if (only) for (const n of only) if (!cfg.checks[n]) throw usageError(`unknown check "${n}" (known: ${names.join(', ')})`);
  const where = args.where || (io.env.CI ? 'ci' : 'local');
  if (!['ci', 'local'].includes(where)) throw usageError('--where must be ci or local');
  const head = headCommit(root);
  const dirty = ctx.dirtyFiles();
  const active = ctx.active();
  const record = active.record;
  record.checks = record.checks || {};
  const quiet = args.json || args.quiet;
  const say = (s) => io.err(s);
  if (dirty.length) say(`wsrel: warning: uncommitted changes (${dirty.slice(0, 5).join(', ')}${dirty.length > 5 ? ', …' : ''}); the gate cannot pass on a dirty tree\n`);
  for (const name of names) {
    if (only && !only.includes(name)) continue;
    const c = cfg.checks[name];
    const base = { required: c.required !== false, at: ctx.iso(), where, commit: head };
    if (!c.required && args['skip-optional']) {
      record.checks[name] = { ...base, status: 'skipped', passed: null, failed: null, skipped: null, duration_s: 0, note: `skipped with --skip-optional (${c.why})`, log: '' };
      say(`- ${name}: skipped (optional)\n`);
      continue;
    }
    say(`\n▶ ${name}${c.cmd ? `: ${c.cmd}` : ' (built in)'}\n`);
    if (c.builtin === 'secret_scan') {
      const t0 = Date.now();
      const s = scanSecrets(root, cfg);
      const lines = [
        ...s.allowErrors.map((e) => `allow-list: ${e}`),
        ...s.findings.map((f) => `${f.file}:${f.line}: ${f.description} [${f.rule}] ${f.preview}`),
        ...s.allowed.map((f) => `allowed: ${f.file}:${f.line} [${f.rule}]: ${f.reason}`),
        ...s.unusedAllow.map((u) => `unused allow-list entry: ${u}`),
        `${s.files} file(s) scanned, ${s.findings.length} finding(s), ${s.allowed.length} allowed`,
      ];
      if (!quiet) say(`${lines.join('\n')}\n`);
      const ok = !s.findings.length && !s.allowErrors.length;
      record.checks[name] = { ...base, status: ok ? 'passed' : 'failed', passed: null, failed: null, skipped: null, findings: s.findings.length, allowed: s.allowed.length, files: s.files, duration_s: Math.round((Date.now() - t0) / 100) / 10, log: logTail(lines.join('\n')) };
    } else {
      const r = await runShell(c.cmd, { cwd: root, env: { ...io.env, WSREL_CHECK: name }, timeoutS: c.timeout_s || 3600, stream: quiet ? null : say });
      const counts = parseTestCounts(r.output);
      const res = {
        ...base, status: r.code === 0 && !r.timedOut ? 'passed' : 'failed', exit_code: r.code,
        passed: counts?.passed ?? null, failed: counts?.failed ?? null, skipped: counts?.skipped ?? null,
        duration_s: Math.round(r.duration * 10) / 10, log: logTail(r.output),
      };
      if (counts) res.runners = counts.runners;
      if (r.timedOut) res.note = `timed out after ${c.timeout_s || 3600} s`;
      else if (r.code === 127) res.note = 'command not found';
      if (c.needs) res.needs = c.needs;
      record.checks[name] = res;
    }
    const x = record.checks[name];
    say(`${x.status === 'passed' ? '✓' : '✗'} ${name}: ${x.status}${x.passed != null ? ` (${x.passed} passed, ${x.failed} failed, ${x.skipped} skipped)` : ''}${x.note ? ` [${x.note}]` : ''} in ${x.duration_s} s\n`);
  }
  record.gate = computeGate(cfg, record, head, { at: ctx.iso(), where, dirty: dirty.length > 0 });
  if (!record.commit && active.version !== 'unreleased' && head && !dirty.length) record.commit = head;
  // bump runs before the release commit exists: record the release's commits as they are now.
  const historyWarning = refreshHistory(ctx, active, record, head);
  if (historyWarning) say(`wsrel: warning: ${historyWarning}\n`);
  ctx.writeRecord(record);
  // Keep release.json in step with the record (manifest --check cannot run inside the gate: the record changes here).
  let manifestFile = null;
  if (cfg.manifest.out) {
    manifestFile = cfg.manifest.out;
    writeManifest(ctx, path.resolve(root, cfg.manifest.out), buildManifest(ctx, { redact: true }));
  }
  const g = record.gate;
  const summary = names.map((n) => {
    const r = record.checks[n];
    const fresh = r && r.commit === head;
    const status = !r ? 'missing' : fresh ? r.status : `stale (${short(r.commit)})`;
    return `  ${n.padEnd(14)} ${(cfg.checks[n].required === false ? 'optional' : 'required').padEnd(9)} ${status}${r?.passed != null && fresh ? `  ${r.passed}/${r.failed}/${r.skipped} passed/failed/skipped` : ''}`;
  });
  emit(ctx, { ok: g.passed, record: path.relative(root, ctx.recordFile(active.version)), manifest: manifestFile, commits: record.commits.length, gate: g, checks: record.checks }, [
    '', `Gate for ${short(head)} (${active.version}): ${g.passed ? 'PASSED' : 'FAILED'}`, ...summary,
    ...(g.failed.length ? [`  failed: ${g.failed.join(', ')}`] : []), ...(g.missing.length ? [`  missing: ${g.missing.join(', ')}`] : []),
    ...(g.dirty ? ['  the working tree has uncommitted changes'] : []),
    `  record: ${path.relative(root, ctx.recordFile(active.version))} (${record.commits.length} commit(s))`,
    ...(manifestFile ? [`  manifest: ${manifestFile} (redacted)`] : []),
    `  Next: commit ${cfg.releases.dir}/${manifestFile ? ` and ${manifestFile}` : ''} on its own.`,
  ]);
  return g.passed ? EXIT.OK : EXIT.FAILED;
}

function cmdVerifyDeploy(ctx, args) {
  const { cfg, root } = ctx;
  const env = args.env;
  if (!env) throw usageError('usage: wsrel verify-deploy --env <environment>');
  if (!cfg.environments.includes(env)) throw usageError(`unknown environment "${env}" (configured: ${cfg.environments.join(', ') || 'none'})`);
  const head = headCommit(root);
  const active = ctx.active();
  const reasons = [];
  if (active.unreleased && !args['allow-unreleased']) {
    reasons.push(`${cfg.changelog.file} has unreleased changes: bump the version first (or pass --allow-unreleased)`);
  } else {
    const record = ctx.readRecord(active.version);
    if (!record) reasons.push(`${cfg.releases.dir}/${active.version}.json does not exist`);
    else reasons.push(...evaluateGate(ctx, record, head).reasons);
  }
  const dirty = ctx.dirtyFiles();
  if (dirty.length) reasons.push(`the working tree has uncommitted changes (${dirty.slice(0, 5).join(', ')})`);
  const ok = reasons.length === 0;
  emit(ctx, { ok, env, version: active.current, head, reasons }, ok
    ? [`OK to deploy ${cfg.app} ${active.current} (${short(head)}) to ${env}: the gate passed for this commit.`]
    : [`Refusing to deploy ${cfg.app} ${active.current} (${short(head)}) to ${env}:`, ...reasons.map((r) => `  - ${r}`)]);
  return ok ? EXIT.OK : EXIT.FAILED;
}

function cmdRecordDeploy(ctx, args) {
  const { cfg, root, io } = ctx;
  if (!args.env || !args.status) throw usageError('usage: wsrel record-deploy --env <env> --status pending|succeeded|failed|rolled_back [--url URL] [--by NAME]');
  if (!cfg.environments.includes(args.env)) throw usageError(`unknown environment "${args.env}" (configured: ${cfg.environments.join(', ') || 'none'})`);
  if (!DEPLOY_STATUSES.includes(args.status)) throw usageError(`--status must be one of ${DEPLOY_STATUSES.join(', ')}`);
  let version = args.version;
  let record;
  if (version) {
    record = ctx.readRecord(version);
    if (!record) throw failure(`${cfg.releases.dir}/${version}.json does not exist`);
  } else {
    const active = ctx.active();
    version = active.version;
    record = active.record;
  }
  const by = args.by || io.env.GITHUB_ACTOR || git(root, ['config', 'user.name'], { allowFail: true }) || io.env.USER || io.env.USERNAME || null;
  const d = { env: args.env, status: args.status, at: ctx.iso(), by, commit: args.commit || headCommit(root), build: record.build ?? null, url: args.url || null };
  if (args.note) d.note = String(args.note);
  record.deployments = [...(record.deployments || []), d];
  ctx.writeRecord(record);
  emit(ctx, { ok: true, version, deployment: d }, [`recorded ${args.status} deployment of ${version} to ${args.env} (${path.relative(root, ctx.recordFile(version))})`]);
  return EXIT.OK;
}

/**
 * Removes what an admin screen does not need and a leak would expose: check logs, who deployed (`by`) and deployment
 * notes; every remaining string goes through the secret redaction used for logs.
 */
export function redactManifest(m) {
  const scrub = (v) => {
    if (typeof v === 'string') return redactSecrets(v);
    if (Array.isArray(v)) return v.map(scrub);
    if (isObject(v)) return Object.fromEntries(Object.entries(v).map(([k, x]) => [k, scrub(x)]));
    return v;
  };
  const out = scrub(m);
  for (const e of out.environments || []) e.by = null;
  for (const r of out.releases || []) {
    for (const c of Object.values(r.checks || {})) delete c.log;
    for (const d of r.deployments || []) { delete d.by; delete d.note; }
  }
  out.redacted = true;
  return out;
}

export function buildManifest(ctx, { redact = true } = {}) {
  const { cfg } = ctx;
  const version = ctx.version();
  const parsed = ctx.changelog();
  const records = ctx.allRecords();
  const current = records.find((r) => r.version === version) || null;
  let items = [];
  if (cfg.roadmap && ctx.exists(cfg.roadmap.file)) items = roadmapItemsJson(validateRoadmap(ctx.roadmap().doc, version).items);
  const m = {
    schemaVersion: SCHEMA_VERSION,
    generator: `wsrel ${WSREL_VERSION}`,
    app: cfg.app,
    name: cfg.name,
    repository: ctx.repository() || null,
    version,
    build: current?.build ?? null,
    date: current?.date ?? findRelease(parsed, version)?.date ?? null,
    commit: current?.commit ?? null,
    gate: current?.gate ?? null,
    environments: latestDeployments(records, cfg.environments),
    changelog: parsed.releases.map((r) => ({ version: r.version, unreleased: r.unreleased, date: r.date, yanked: r.yanked, changes: releaseChanges(r) })),
    roadmap: { items, counts: roadmapCounts(items) },
    releases: JSON.parse(JSON.stringify(records)),
    redacted: false,
  };
  return redact ? redactManifest(m) : m;
}

const manifestText = (m) => `${JSON.stringify(m, null, 2)}\n`;
function writeManifest(ctx, file, m) {
  fs.mkdirSync(path.dirname(file), { recursive: true });
  fs.writeFileSync(file, manifestText(m));
}

/** Folders whose files a web server or bundler usually publishes as they are. */
const PUBLIC_DIR_RE = /(^|\/)(public|static|www|htdocs|wwwroot|dist|build|out|_site)(\/|$)/;

function cmdManifest(ctx, args) {
  if (args.redact && args.full) throw usageError('--redact and --full exclude each other');
  const redact = !args.full;
  // --out is relative to where wsrel runs and may point anywhere (another app's storage folder, /tmp, …);
  // manifest.out in the config is relative to the repository root.
  const file = args.out ? path.resolve(ctx.io.cwd, String(args.out)) : ctx.cfg.manifest.out ? path.resolve(ctx.root, ctx.cfg.manifest.out) : null;
  const shown = file ? (path.relative(ctx.root, file).startsWith('..') ? file : toPosix(path.relative(ctx.root, file))) : null;
  if (args.check) {
    if (!file || args.stdout) {
      emit(ctx, { ok: true, file: null, checked: false }, ['no manifest.out configured and no --out: nothing to check']);
      return EXIT.OK;
    }
    const want = manifestText(buildManifest(ctx, { redact }));
    const same = fs.existsSync(file) && fs.readFileSync(file, 'utf8') === want;
    emit(ctx, { ok: same, file: shown, checked: true, redacted: redact }, [same ? `${shown} is up to date` : `${shown} is out of date: run wsrel manifest${args.full ? ' --full' : ''} (wsrel gate refreshes it too)`]);
    return same ? EXIT.OK : EXIT.FAILED;
  }
  const m = buildManifest(ctx, { redact });
  if (args.stdout || !file) { ctx.io.out(manifestText(m)); return EXIT.OK; }
  writeManifest(ctx, file, m);
  emit(ctx, { ok: true, file: shown, version: m.version, releases: m.releases.length, redacted: redact }, [
    `wrote ${shown} (${m.version}, ${m.releases.length} release record(s), ${m.changelog.length} changelog section(s)${redact ? ', redacted' : ', full: for internal use only'})`,
    ...(PUBLIC_DIR_RE.test(toPosix(path.relative(ctx.root, file))) ? [`! ${shown} looks like a public folder: release.json is admin-only; serve it from an authenticated API route`] : []),
  ]);
  return EXIT.OK;
}

function cmdCheck(ctx) {
  const { cfg } = ctx;
  const results = [];
  const add = (name, problems, warnings = []) => results.push({ name, ok: !problems.length, problems, warnings });
  const agree = checkVersionAgreement(ctx);
  add('version files agree', agree.problems);
  const version = agree.version;
  let parsed = null;
  try {
    parsed = ctx.changelog();
    add('changelog', changelogProblems(parsed, cfg, isSemver(version) ? version : null), parsed.warnings.map((w) => `${cfg.changelog.file}:${w.line}: ${w.message}`));
  } catch (e) { add('changelog', [e.message]); }
  if (cfg.roadmap) {
    try {
      const r = roadmapReport(ctx, isSemver(version) ? version : null);
      add('roadmap', r.problems, r.warnings);
    } catch (e) { add('roadmap', [e.message]); }
  }
  if (isSemver(version)) {
    const p = [];
    try {
      const rec = ctx.readRecord(version);
      if (!rec) p.push(`${cfg.releases.dir}/${version}.json does not exist (wsrel bump creates it; wsrel seed records an existing release)`);
      else {
        if (rec.app !== cfg.app) p.push(`${cfg.releases.dir}/${version}.json is for app "${rec.app}", not "${cfg.app}"`);
        if (rec.version !== version) p.push(`${cfg.releases.dir}/${version}.json says version ${rec.version}`);
        if (!Array.isArray(rec.changes) || !isObject(rec.checks || {}) || !Array.isArray(rec.deployments || [])) p.push(`${cfg.releases.dir}/${version}.json does not follow the record schema`);
      }
      for (const r of ctx.allRecords()) {
        if (r.version !== 'unreleased' && !isSemver(r.version)) p.push(`a record in ${cfg.releases.dir}/ has version "${r.version}"`);
      }
    } catch (e) { p.push(e.message); }
    add('release record', p);
  }
  if (cfg.manifest.out && PUBLIC_DIR_RE.test(toPosix(cfg.manifest.out))) {
    add('release.json location', [], [`manifest.out ${cfg.manifest.out} looks like a public or static folder: release.json is admin-only; write it where an authenticated API route reads it`]);
  }
  const allowFile = ctx.rel(cfg.secretScan.allowFile);
  if (fs.existsSync(allowFile)) add('secret allow-list', parseAllowList(fs.readFileSync(allowFile, 'utf8')).errors.map((e) => `${cfg.secretScan.allowFile}: ${e}`));
  const ok = results.every((r) => r.ok);
  emit(ctx, { ok, version, results }, [
    ...results.flatMap((r) => [`${r.ok ? '✓' : '✗'} ${r.name}`, ...r.problems.map((x) => `    ${x}`), ...r.warnings.map((x) => `    ! ${x}`)]),
    ok ? `${cfg.app} ${version}: release checks pass` : `${cfg.app}: release checks failed`,
  ]);
  return ok ? EXIT.OK : EXIT.FAILED;
}

function readPrBody(ctx, args) {
  if (args.body !== undefined) return String(args.body);
  if (args['body-file']) return fs.readFileSync(path.resolve(ctx.io.cwd, args['body-file']), 'utf8');
  if (ctx.io.env.PR_BODY) return ctx.io.env.PR_BODY;
  const ev = ctx.io.env.GITHUB_EVENT_PATH;
  if (ev && fs.existsSync(ev)) {
    try { return readJson(ev).pull_request?.body || ''; } catch { return ''; }
  }
  return '';
}

function cmdTestsTouched(ctx, args) {
  const { root, cfg } = ctx;
  if (!args.base) throw usageError('usage: wsrel tests-touched --base <ref> [--body TEXT | --body-file FILE]');
  const base = resolveCommit(root, args.base);
  if (!base) throw usageError(`cannot find the base "${args.base}" (fetch it first: git fetch origin <branch>)`);
  const mergeBase = git(root, ['merge-base', base, 'HEAD'], { allowFail: true }) || base;
  const files = changedBetween(root, mergeBase, 'HEAD') || [];
  const cls = classifyFiles(files, cfg.tests);
  // Rust keeps unit tests next to the code: a source change that adds #[test] counts as a test change.
  for (const f of [...cls.sources]) {
    if (!f.endsWith('.rs')) continue;
    const diff = git(root, ['diff', '-U0', mergeBase, 'HEAD', '--', f], { allowFail: true }) || '';
    if (RUST_TEST_MARKER_RE.test(diff)) cls.tests.push(f);
  }
  const body = readPrBody(ctx, args);
  const { commits } = commitsInRange(root, mergeBase, 'HEAD', 500);
  let marker = findNoTestsMarker(body);
  let markerFrom = marker ? 'pull request body' : null;
  if (!marker) {
    for (const c of commits) {
      const m = findNoTestsMarker(`${c.subject}\n${c.body}`);
      if (m) { marker = m; markerFrom = `commit ${short(c.sha)}`; break; }
    }
  }
  let ok;
  let message;
  if (!cls.sources.length) { ok = true; message = 'no source files changed'; }
  else if (cls.tests.length) { ok = true; message = `${cls.sources.length} source file(s) and ${cls.tests.length} test file(s) changed`; }
  else if (marker) { ok = true; message = `no test files changed; allowed by [no-tests: ${marker}] in the ${markerFrom}`; }
  else { ok = false; message = `${cls.sources.length} source file(s) changed but no tests did. Add tests, or say why in the PR body or a commit message: [no-tests: reason]`; }
  emit(ctx, { ok, base: args.base, mergeBase, sources: cls.sources, tests: cls.tests, other: cls.other, noTests: marker, noTestsFrom: markerFrom, message }, [
    `${ok ? '✓' : '✗'} ${message}`,
    ...(!ok ? cls.sources.slice(0, 20).map((f) => `    ${f}`) : []),
  ]);
  return ok ? EXIT.OK : EXIT.FAILED;
}

function cmdSecretScan(ctx) {
  const s = scanSecrets(ctx.root, ctx.cfg);
  const ok = !s.findings.length && !s.allowErrors.length;
  emit(ctx, { ok, ...s }, [
    ...s.allowErrors.map((e) => `✗ allow-list: ${e}`),
    ...s.findings.map((f) => `✗ ${f.file}:${f.line}: ${f.description} [${f.rule}] ${f.preview}`),
    ...s.allowed.map((f) => `  allowed ${f.file}:${f.line} [${f.rule}]: ${f.reason}`),
    ...s.unusedAllow.map((u) => `! unused allow-list entry ${u}`),
    `${s.files} file(s) scanned, ${s.findings.length} finding(s), ${s.allowed.length} allowed`,
  ]);
  return ok ? EXIT.OK : EXIT.FAILED;
}

function cmdSeed(ctx, args) {
  const { cfg, root } = ctx;
  const version = args.version || ctx.version();
  if (!isSemver(version)) throw usageError(`--version must be x.y.z, not "${version}"`);
  if (ctx.readRecord(version) && !args.force) throw failure(`${cfg.releases.dir}/${version}.json already exists (--force replaces it)`);
  const parsed = ctx.changelog();
  const rel = findRelease(parsed, version);
  if (!rel) throw failure(`${cfg.changelog.file} has no section for ${version}`);
  const older = parsed.releases.filter((r) => !r.unreleased && compareSemver(r.version, version) < 0).map((r) => r.version);
  const previous = older[0] ?? null;
  let commit = args.commit ? resolveCommit(root, args.commit) : null;
  if (args.commit && !commit) throw usageError(`cannot find commit ${args.commit}`);
  if (!commit) commit = previousReleaseRef(ctx, version);
  if (!commit) {
    const src = normalizeVersionRef(cfg.versionSource);
    const sha = git(root, ['log', '-1', '--format=%H', `-S${version}`, '--', src.file], { allowFail: true });
    commit = sha || headCommit(root);
  }
  const date = rel.date || args.date || (commit ? git(root, ['log', '-1', '--format=%cs', commit], { allowFail: true }) : null) || ctx.today();
  let from = null;
  if (args.from !== undefined) {
    from = resolveCommit(root, String(args.from));
    if (!from) throw usageError(`cannot find --from ${args.from}`);
    if (commit && !isAncestor(root, from, commit)) throw usageError(`--from ${args.from} is not an ancestor of the release commit ${short(commit)}`);
  } else from = previousReleaseRef(ctx, previous);
  let roadmap = [];
  if (cfg.roadmap && ctx.exists(cfg.roadmap.file)) roadmap = (ctx.roadmap().doc?.items || []).filter((it) => isObject(it) && it.released_in === version).map((it) => it.id);
  const record = newRecord(cfg.app, version);
  Object.assign(record, {
    build: args.build !== undefined ? nextBuildNumber(ctx, args) : null,
    date, commit, previous,
    changes: [],
    roadmap,
    commits: [],
    checks: Object.fromEntries(Object.entries(cfg.checks).map(([n, c]) => [n, { status: 'unknown', required: c.required !== false, passed: null, failed: null, skipped: null, note: 'recorded before the release gate existed' }])),
    gate: null,
    deployments: [],
    seeded: true,
  });
  if (commit) fillHistory(ctx, record, rel, from, commit);
  else record.changes = changesWithCommits(rel, []);
  ctx.writeRecord(record);
  emit(ctx, { ok: true, record: path.relative(root, ctx.recordFile(version)), version, commit, from, date, changes: record.changes.length, commits: record.commits.length }, [
    `wrote ${path.relative(root, ctx.recordFile(version))}: ${record.changes.length} change(s), ${record.commits.length} commit(s), commit ${short(commit)}, ${date}`,
  ]);
  return EXIT.OK;
}

const HELP = `wsrel ${WSREL_VERSION}: the WorkSuite release tool

Usage: wsrel <command> [options]

  status                         version, build, gate state for HEAD, deployments, roadmap counts
  bump patch|minor|major|x.y.z   release: version files, changelog heading, roadmap, releases/<v>.json
       [--date YYYY-MM-DD] [--build N] [--allow-empty]
  changelog check|show [v]       validate the changelog / print parsed sections
  roadmap check|render           validate roadmap.yaml / write the markdown board
  gate [--only a,b] [--skip-optional] [--where ci|local]
                                 run the checks, record results and the release's commits, refresh manifest.out;
                                 exit 1 unless every required check passed
  verify-deploy --env E [--allow-unreleased]
                                 exit 1 unless the gate passed for exactly this commit
  record-deploy --env E --status pending|succeeded|failed|rolled_back [--url U] [--by NAME] [--version V]
  manifest [--out FILE | --stdout] [--check] [--redact | --full]
                                 write release.json for the admin-only Releases screens (redacted unless --full)
  check                          fast checks without running tests (version files, changelog, roadmap, record)
  tests-touched --base REF [--body TEXT | --body-file F]
                                 fail when source files changed but no tests did (unless [no-tests: reason])
  secret-scan                    run the built-in secret scan on its own
  seed [--version V] [--commit SHA] [--from REF] [--date D] [--force]
                                 record an existing release in releases/<v>.json (checks "unknown")

Global options: --root DIR, --config FILE, --json, --help, --version
Exit codes: 0 ok, 1 a check failed, 2 usage or configuration error.
Docs: https://github.com/Livezen-Technologies/worksuite-devstack/tree/main/packages/wsrel
`;

const COMMON_FLAGS = ['root', 'config', 'json', 'help'];
export const COMMANDS = {
  status: { run: cmdStatus, flags: [] },
  bump: { run: cmdBump, flags: ['date', 'build', 'allow-empty'] },
  changelog: { run: cmdChangelog, flags: [] },
  roadmap: { run: cmdRoadmap, flags: ['out', 'stdout'] },
  gate: { run: cmdGate, flags: ['only', 'skip-optional', 'where', 'quiet'] },
  'verify-deploy': { run: cmdVerifyDeploy, flags: ['env', 'allow-unreleased'] },
  'record-deploy': { run: cmdRecordDeploy, flags: ['env', 'status', 'url', 'by', 'version', 'commit', 'note'] },
  manifest: { run: cmdManifest, flags: ['out', 'stdout', 'check', 'redact', 'full'] },
  check: { run: cmdCheck, flags: [] },
  'tests-touched': { run: cmdTestsTouched, flags: ['base', 'body', 'body-file'] },
  'secret-scan': { run: cmdSecretScan, flags: [] },
  seed: { run: cmdSeed, flags: ['version', 'commit', 'from', 'date', 'force', 'build'] },
};
const BOOL_FLAGS = new Set(['json', 'help', 'skip-optional', 'allow-empty', 'allow-unreleased', 'stdout', 'check', 'force', 'quiet', 'version', 'redact', 'full']);

export function parseArgs(argv, valueFlags = new Set()) {
  const out = { _: [] };
  for (let i = 0; i < argv.length; i++) {
    const a = argv[i];
    if (a === '--') { out._.push(...argv.slice(i + 1)); break; }
    if (a === '-h') { out.help = true; continue; }
    if (a.startsWith('--')) {
      const eq = a.indexOf('=');
      const k = eq > 0 ? a.slice(2, eq) : a.slice(2);
      if (eq > 0) out[k] = a.slice(eq + 1);
      else if (BOOL_FLAGS.has(k) && !valueFlags.has(k)) out[k] = true;
      else {
        const v = argv[i + 1];
        if (v === undefined || v.startsWith('--')) throw usageError(`--${k} needs a value`);
        out[k] = v;
        i++;
      }
      continue;
    }
    out._.push(a);
  }
  return out;
}

/** Runs wsrel with `argv` (without "node wsrel.mjs"). Returns the exit code. */
export async function run(argv, ioIn = {}) {
  const io = {
    cwd: ioIn.cwd || process.cwd(),
    env: ioIn.env || process.env,
    out: ioIn.out || ((s) => process.stdout.write(s)),
    err: ioIn.err || ((s) => process.stderr.write(s)),
  };
  let args = { _: [] };
  try {
    // "record-deploy --version" and "seed --version" take a value; elsewhere --version prints wsrel's version.
    const valueFlags = new Set(argv.includes('record-deploy') || argv.includes('seed') ? ['version'] : []);
    args = parseArgs(argv, valueFlags);
    const [name, ...rest] = args._;
    if (args.version === true && !valueFlags.has('version')) { io.out(`wsrel ${WSREL_VERSION}\n`); return EXIT.OK; }
    if (!name || name === 'help' || args.help) { io.out(HELP); return EXIT.OK; }
    const spec = COMMANDS[name];
    if (!spec) throw usageError(`unknown command "${name}" (wsrel help lists them)`);
    const allowed = new Set([...COMMON_FLAGS, ...spec.flags]);
    for (const k of Object.keys(args)) if (k !== '_' && !allowed.has(k)) throw usageError(`unknown option --${k} for ${name}`);
    args._ = rest;
    const ctx = makeContext(io, args);
    return (await spec.run(ctx, args)) ?? EXIT.OK;
  } catch (e) {
    if (e instanceof WsrelError) {
      if (args.json) io.out(`${JSON.stringify({ ok: false, error: e.message, details: e.details }, null, 2)}\n`);
      else io.err(`wsrel: ${e.message}\n${e.details.map((d) => `  - ${d}\n`).join('')}`);
      return e.exitCode;
    }
    io.err(`wsrel: internal error: ${e && e.stack ? e.stack : e}\n`);
    return EXIT.USAGE;
  }
}

const isMain = (() => {
  try { return process.argv[1] && fs.realpathSync(process.argv[1]) === fs.realpathSync(fileURLToPath(import.meta.url)); } catch { return false; }
})();
if (isMain) {
  run(process.argv.slice(2)).then((code) => { process.exitCode = code; });
}
