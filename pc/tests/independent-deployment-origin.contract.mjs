import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const service = fs.readFileSync(path.join(root, 'src/services/ecomDesign.ts'), 'utf8')

assertIncludes(service, 'DEPLOY_TOKEN?: string', 'runtime config 缺少自动部署凭证类型')
assertIncludes(service, "url.searchParams.set('tenant_sn', sn)", 'API URL 未自动携带租户标识')
assertIncludes(service, "url.searchParams.set('app_code', appCode)", 'API URL 未自动携带应用标识')
assertIncludes(service, "url.searchParams.set('deploy_token', deploymentToken)", 'API URL 未自动携带部署凭证')

console.log('Independent deployment origin contract passed: zero-input tenant/app/token query propagation')

function assertIncludes(actual, expected, message) {
  if (!actual.includes(expected)) throw new Error(message)
}
