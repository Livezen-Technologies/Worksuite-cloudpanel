# Vendored WorkSuite UI 0.7.9

**0.7.9 (2026-12-11):** every tarball here is now 0.7.9, packed with `pnpm pack:all` from Worksuite-UI `main`
(`6f678a4`): 0.7.8 fixes the prebuilt bundles' cloud domain at runtime (`data-cloud-domain` / `window.__WS_CLOUD_DOMAIN__`)
and 0.7.9 polishes the app launcher (short labels, distinct hover / pressed / current states, keyboard-only focus ring,
one tile system). Same package set as 0.7.7; the sha256 of each is in `SHA256SUMS`. The 0.7.7 note below is kept.

- **0.7.7 (CloudPanel 1.77.0):** every tarball replaced with 0.7.7, packed with `pnpm pack:all` from Worksuite-UI
  branch `claude/full-width-shell` (PR #47, full-width, responsive dashboards), plus `worksuite-shell` and
  `worksuite-brand` (0.7.7's header); hashes in `SHA256SUMS`. The notes below describe 0.3.0.

These are the release tarballs of [Livezen-Technologies/Worksuite-UI](https://github.com/Livezen-Technologies/Worksuite-UI)
**v0.3.0** (tag commit `3a11de3`), copied unchanged from
https://github.com/Livezen-Technologies/Worksuite-UI/releases/tag/v0.3.0 (checksums in `SHA256SUMS`).
They are vendored because the `@worksuite/*` packages are not on a registry yet: `package.json` points
`@worksuite/react` here and `overrides` points its dependencies at the sibling tarballs.

To update: download the next release's tarballs and `SHA256SUMS` into this folder, delete the old ones, update the
`file:` specs in `package.json` and run `npm install`. When the packages are published, replace the `file:` specs
with versions and delete this folder.
