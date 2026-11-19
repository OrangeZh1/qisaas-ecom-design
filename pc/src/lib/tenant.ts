import { queryRouteSearchParams } from '@/router/queryHistory'

const TENANT_SN_PATTERN = /^[A-Za-z0-9_]{1,32}$/

type TenantRuntimeWindow = Window & {
  __APP_PC_CONFIG__?: { TENANT_SN?: string }
}

export function normalizeTenantSn(value: unknown): string {
  const tenantSn = String(value ?? '').trim()
  return TENANT_SN_PATTERN.test(tenantSn) ? tenantSn : ''
}

export function resolveTenantSn(): string {
  const runtimeTenant = normalizeTenantSn((window as TenantRuntimeWindow).__APP_PC_CONFIG__?.TENANT_SN)
  const pathMatch = window.location.pathname.match(/^\/pc\/ecom_design\/([^/]+)(?:\/|$)/i)
  const pathTenant = normalizeTenantSn(pathMatch?.[1])
  const queryTenant = normalizeTenantSn(queryRouteSearchParams(window.location.search).get('tenant_sn'))
  const savedTenant = normalizeTenantSn(window.localStorage.getItem('tenant_sn'))
  const localDefault = import.meta.env.DEV ? 'test001' : ''
  const tenantSn = runtimeTenant || pathTenant || queryTenant || savedTenant || localDefault
  if (tenantSn) window.localStorage.setItem('tenant_sn', tenantSn)
  return tenantSn
}

export function tenantStorageKey(baseKey: string, tenantSn = resolveTenantSn()): string {
  const normalizedTenant = normalizeTenantSn(tenantSn)
  return normalizedTenant ? `${baseKey}:${normalizedTenant}` : ''
}
