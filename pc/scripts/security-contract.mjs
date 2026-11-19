import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { fileURLToPath } from 'node:url'
import {
  normalizeImagePreviewUrl,
  normalizeNavigationLink,
  normalizeWebResourceUrl,
} from '../src/lib/safeUrl.ts'

const origin = 'https://tenant.example'

assert.equal(normalizeWebResourceUrl('/uploads/result.png', origin), `${origin}/uploads/result.png`)
assert.equal(normalizeWebResourceUrl('https://cdn.example/result.png', origin), 'https://cdn.example/result.png')
assert.equal(normalizeWebResourceUrl('http://cdn.example/result.png', origin), 'http://cdn.example/result.png')
assert.equal(normalizeWebResourceUrl('http://user:pass@cdn.example/result.png', origin), '')
assert.equal(normalizeWebResourceUrl('javascript:alert(1)', origin), '')
assert.equal(normalizeWebResourceUrl('data:text/html,<script>alert(1)</script>', origin), '')
assert.equal(normalizeWebResourceUrl('//attacker.example/result.png', origin), '')
assert.equal(normalizeWebResourceUrl(String.raw`\\attacker.example\result.png`, origin), '')

assert.equal(normalizeNavigationLink('/history', '', origin), '/history')
assert.equal(normalizeNavigationLink('#cases', '', origin), '#cases')
assert.equal(normalizeNavigationLink('//attacker.example', '', origin), '')
assert.equal(normalizeNavigationLink('javascript:alert(1)', '', origin), '')

assert.match(normalizeImagePreviewUrl('data:image/png;base64,AA==', origin), /^data:image\/png/)
assert.equal(normalizeImagePreviewUrl('data:image/svg+xml,<svg/>', origin), '')
assert.equal(normalizeImagePreviewUrl(`blob:${origin}/local-preview`, origin), `blob:${origin}/local-preview`)

const root = fileURLToPath(new URL('../', import.meta.url))
const [homeSource, authSource, authModalSource, serviceSource, analysisSource, accountSource, tenantImageSource, tenantVideoSource] = await Promise.all([
  readFile(new URL('../src/views/HomeView.vue', import.meta.url), 'utf8'),
  readFile(new URL('../src/stores/auth.ts', import.meta.url), 'utf8'),
  readFile(new URL('../src/components/auth/AuthModal.vue', import.meta.url), 'utf8'),
  readFile(new URL('../src/services/ecomDesign.ts', import.meta.url), 'utf8'),
  readFile(new URL('../src/views/AnalysisView.vue', import.meta.url), 'utf8'),
  readFile(new URL('../src/views/AccountView.vue', import.meta.url), 'utf8'),
  readFile(new URL('../../tenant/ecom_design/views/generation-image/index.vue', import.meta.url), 'utf8'),
  readFile(new URL('../../tenant/ecom_design/views/generation-video/index.vue', import.meta.url), 'utf8'),
])

assert.doesNotMatch(homeSource, /postMessage\([\s\S]{0,300},\s*['"]\*['"]\s*\)/)
assert.match(homeSource, /referrer\.origin\s*===\s*window\.location\.origin/)
assert.doesNotMatch(homeSource, /\['http:',\s*'https:'\]\.includes\(referrer\.protocol\)/)
assert.match(homeSource, /event\.source\s*!==\s*window\.parent/)
assert.match(homeSource, /event\.origin\s*!==\s*trustedParentOrigin/)
assert.match(authSource, /tenantStorageKey\(LEGACY_TOKEN_KEY, activeTenant\)/)
assert.match(authSource, /Legacy sessions did not record the tenant/)
assert.doesNotMatch(authSource, /setItem\(tokenKey, legacyToken\)/)
assert.match(authModalSource, /wechatPopup\.opener\s*=\s*null/)
assert.match(serviceSource, /file_url:\s*normalizeWebResourceUrl\(row\.file_url\)/)
assert.match(serviceSource, /normalizedScanUrl\s*=\s*normalizeWebResourceUrl\(scanUrl\)/)
assert.doesNotMatch(serviceSource, /\/\^https:\\\/\\\/\/i\.test\(scanUrl\)/)
assert.match(analysisSource, /\['http:',\s*'https:'\]\.includes\(url\.protocol\)/)
assert.match(analysisSource, /HTTP\/HTTPS 公开图片地址/)
assert.match(analysisSource, /URL 模式仅接受单个公开图片地址/)
assert.match(analysisSource, /不是淘宝、京东等需要登录的商品页面地址/)
assert.match(accountSource, /fulfillmentStatus\s*===\s*['"]pending['"][\s\S]{0,180}return[\s\S]{0,120}stopPayPolling\(\)/)
for (const source of [tenantImageSource, tenantVideoSource]) {
  assert.match(source, /\['http:',\s*'https:'\]\.includes\(resolved\.protocol\)/)
  assert.match(source, /resolved\.username\s*\|\|\s*resolved\.password/)
  assert.match(source, /target="_blank"\s+rel="noopener noreferrer"/)
}
assert.match(tenantVideoSource, /v-if="safeFileUrl\(item\.thumb_url\)"\s+:src="safeFileUrl\(item\.thumb_url\)"/)

console.log(`security contracts passed for ${root}`)
