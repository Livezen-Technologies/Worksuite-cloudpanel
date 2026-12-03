# WorkSuite UI (vendored)

Packed builds of the WorkSuite UI packages CloudPanel uses, installed with `file:` dependencies in `../../package.json`:

| Package | Used for |
| --- | --- |
| `@worksuite/auth-ui` | `TwoFactorSetup`, the 2-step verification setup wizard (`src/components/TwoFactorSetupDialog.tsx`) |
| `@worksuite/ui-components` | the wizard's Modal, Button, Alert and Checkbox; `/testing` jsdom polyfills in tests |
| `@worksuite/localization` | the wizard's strings (`ws.auth.tfa.*`, English and Arabic) and `I18nProvider` |
| `@worksuite/icons` | the wizard's icons |
| `@worksuite/shared-sdk` | a dependency of `auth-ui` |
| `@worksuite/design-tokens` | the `--ws-*` colour, radius and motion variables (`tokens.css`, imported in `src/index.css`) |

Source: [Livezen-Technologies/Worksuite-UI](https://github.com/Livezen-Technologies/Worksuite-UI), branch
`claude/gifted-pascal-4iu3yf` (PR #12) at commit `00fae25` (adds `TwoFactorSetup`'s `recoveryCodesStep`), version 0.1.0,
built with `npm pack` in each package.

To update: copy the new tarballs over these (same file names), remove the `@worksuite/*` `integrity` entries from
`package-lock.json`, `rm -rf node_modules/@worksuite node_modules/.vite`, and `npm install`.

The panel does not import `@worksuite/design-tokens/theme.css`: its `dark` variant, base styles and the `fg`,
`danger` and radius names would restyle the panel. `src/index.css` adds what the wizard needs instead (see the
"WorkSuite UI" section there), and `.ws-ui` around the wizard restores WorkSuite values where names collide.
