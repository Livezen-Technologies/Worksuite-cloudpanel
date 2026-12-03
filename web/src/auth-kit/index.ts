/**
 * The WorkSuite auth kit: the components OneAuth's own pages are built from, exportable to any WorkSuite app
 * on React 19 + Tailwind v4 that must still draw a local (break-glass) page. No Next.js, no data fetching,
 * no `@/` imports — copy or vendor the folder and import `tokens.css`. See README.md.
 */
export { AuthLayout, AuthCard, AuthBrandPanel, AuthFooter, DEFAULT_LEGAL, DEFAULT_PANEL, type LegalLink, type BrandPanelCopy } from './AuthLayout';
export { AppBrandHeader, type AppBrand } from './AppBrandHeader';
export { Field, PasswordField, StrengthMeter, Checkbox, inputCls, type FieldProps, type PasswordFieldProps } from './Fields';
export { OtpInput } from './OtpInput';
export { Button, Spinner, Divider, PasskeyButton, PasskeyIcon, SocialButtons, providerIcon, providerLabel, type ButtonTone, type SocialProvider } from './Buttons';
export { Alert, AuthTitle, Small, TextLink, linkCls, type AlertTone } from './Feedback';
export { StepProgress, Stepper, StepPanel, BackButton, AccountChip, AccountChooser, type ChooserAccount } from './Steps';
export { ThemeSwitch } from './ThemeSwitch';
export { WorkSuiteLogo } from './Logo';
export { passwordStrength, STRENGTH_WORDS, safeAccent, safeIcon, cx } from './strength';
