import { useEffect, useState } from 'react'
import QRCode from 'qrcode'
import { TwoFactorSetup } from '@worksuite/auth-ui'
import { I18nProvider } from '@worksuite/localization'
import { api, ApiError } from '../api/client'

/** What `POST /me/mfa/enable` returns. */
export interface MfaEnrolment { secret: string; otpauth_url: string }

/** The name the authenticator app shows: the `issuer` the API put in the otpauth link (its APP_NAME). */
export function issuerOf(otpauthUrl: string | undefined, fallback = 'CloudPanel') {
  try { return new URL(otpauthUrl ?? '').searchParams.get('issuer') || fallback } catch { return fallback }
}

/** A wrong code is a 422 with the reason on `otp`; show that, or what else went wrong. */
export function verifyError(e: unknown): Error {
  if (e instanceof ApiError) return new Error(e.fields.otp?.[0] ?? e.message)
  return e instanceof Error ? e : new Error(String(e))
}

const locale = () => (typeof document !== 'undefined' && document.documentElement.lang.toLowerCase().startsWith('ar') ? 'ar' : 'en')

/**
 * Turning on two-factor sign-in: the standard WorkSuite 2-step verification wizard (`TwoFactorSetup` from
 * `@worksuite/auth-ui`) on the panel's own API. The caller starts enrolment (`POST /me/mfa/enable`) and passes the
 * result; the wizard confirms the code with `POST /me/mfa/confirm`. The API issues no recovery codes, so the wizard
 * has three steps (`recoveryCodesStep={false}`) and goes from Verify to Done.
 *
 * `.ws-ui` gives the wizard WorkSuite UI's radii, spacing and colours where the panel's theme uses the same names
 * (see index.css), so the rest of the panel is unchanged.
 */
export function TwoFactorSetupDialog({ enrolment, account, onClose, onEnabled, onFinish }: {
  enrolment: MfaEnrolment | null
  account: string
  onClose: () => void
  /** The code was accepted: two-factor is on. */
  onEnabled: () => void
  onFinish: () => void
}) {
  const [qr, setQr] = useState<string>()
  const url = enrolment?.otpauth_url
  useEffect(() => {
    let live = true
    setQr(undefined)
    if (url) QRCode.toDataURL(url, { margin: 0, width: 352, errorCorrectionLevel: 'M' }).then((d) => { if (live) setQr(d) }, () => {})
    return () => { live = false }
  }, [url])

  return (
    <I18nProvider locale={locale()} manageDocument={false}>
      <div className="ws-ui">
        <TwoFactorSetup
          open={!!enrolment}
          onClose={onClose}
          account={account}
          issuer={issuerOf(url)}
          secret={enrolment?.secret ?? ''}
          qrCode={qr}
          otpauthUrl={url}
          recoveryCodesStep={false}
          onVerify={async (otp) => {
            try { await api.post('/me/mfa/confirm', { otp }, { retries: 0 }) } catch (e) { throw verifyError(e) }
            onEnabled()
          }}
          onFinish={onFinish}
        />
      </div>
    </I18nProvider>
  )
}
