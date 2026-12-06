# Vendored WorkSuite UI 0.3.0

These are the release tarballs of [Livezen-Technologies/Worksuite-UI](https://github.com/Livezen-Technologies/Worksuite-UI)
**v0.3.0** (tag commit `3a11de3`), copied unchanged from
https://github.com/Livezen-Technologies/Worksuite-UI/releases/tag/v0.3.0 (checksums in `SHA256SUMS`).
They are vendored because the `@worksuite/*` packages are not on a registry yet: `package.json` points
`@worksuite/react` here and `overrides` points its dependencies at the sibling tarballs.

To update: download the next release's tarballs and `SHA256SUMS` into this folder, delete the old ones, update the
`file:` specs in `package.json` and run `npm install`. When the packages are published, replace the `file:` specs
with versions and delete this folder.
