# Vendored WorkSuite UI

These tarballs are `pnpm pack` of every package in
[Livezen-Technologies/Worksuite-UI](https://github.com/Livezen-Technologies/Worksuite-UI) at commit `7dcfea6` (PR #10)
(all 0.1.0). They are vendored because the `@worksuite/*` packages are not on a registry yet; `package.json`
points `@worksuite/react` here and `overrides` points its dependencies at the sibling tarballs.

To update: in Worksuite-UI run `pnpm install && pnpm build`, then for each `packages/*` and `adapters/react`
run `pnpm pack --pack-destination <this folder>`, update the commit above, and `npm install`.
When the packages are published, replace the `file:` specs with versions and delete this folder.
