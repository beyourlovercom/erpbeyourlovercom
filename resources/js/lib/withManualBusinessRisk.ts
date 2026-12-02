import axios from 'axios'

/** Retry exactly once, only after a user explicitly accepts a server-issued business-risk challenge. */
export async function withManualBusinessRisk<T, P extends Record<string, unknown>>(
  label: string, payload: P, submit: (payload: P & {risk_confirmation?: string}) => Promise<T>,
  confirm: (message: string) => boolean = message => window.confirm(message),
): Promise<T | null> {
  try {
    return await submit(payload)
  } catch (error: unknown) {
    const risk = axios.isAxiosError(error) ? error.response?.data : undefined
    if (risk?.error_code !== 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED'
      || typeof risk.confirmation !== 'string' || !Array.isArray(risk.warnings)
      || !risk.warnings.length || !risk.warnings.every((warning: unknown) => typeof warning === 'string')) throw error
    if (!confirm(label + '：\n' + risk.warnings.join('\n') + '\n确认风险并继续执行？')) return null
    return await submit({...payload, risk_confirmation: risk.confirmation})
  }
}
