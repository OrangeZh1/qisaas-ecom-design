import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { transform } from 'esbuild'

const sourceUrl = new URL('../src/router/queryHistory.ts', import.meta.url)
const source = await readFile(sourceUrl, 'utf8')
const transformed = await transform(source, { loader: 'ts', format: 'esm', target: 'es2022' })
const moduleUrl = `data:text/javascript;base64,${Buffer.from(transformed.code).toString('base64')}`
const { decodeQueryRouteLocation, encodeQueryRouteHref, queryRouteSearchParams } = await import(moduleUrl)
const authModalSource = await readFile(new URL('../src/components/auth/AuthModal.vue', import.meta.url), 'utf8')
const homeViewSource = await readFile(new URL('../src/views/HomeView.vue', import.meta.url), 'utf8')
const tenantSource = await readFile(new URL('../src/lib/tenant.ts', import.meta.url), 'utf8')
const routerSource = await readFile(new URL('../src/router/index.ts', import.meta.url), 'utf8')

const base = '/pc/ecom_design/tenant_001/'

assert.equal(
  encodeQueryRouteHref('/history', base),
  '/pc/ecom_design/tenant_001/?route=%2Fhistory',
  'history 地址必须留在租户根入口',
)
assert.equal(
  encodeQueryRouteHref('/history/123?tab=result#preview', base),
  '/pc/ecom_design/tenant_001/?route=%2Fhistory%2F123%3Ftab%3Dresult%23preview',
  '动态路径、查询参数和锚点必须整体编码，不能生成真实 Hash',
)
assert.equal(
  decodeQueryRouteLocation(
    {
      pathname: '/pc/ecom_design/tenant_001/',
      search: '?route=%2Fanalysis',
      hash: '',
    },
    base,
  ),
  '/analysis',
  '刷新时必须恢复内部 analysis 路由',
)
assert.equal(
  decodeQueryRouteLocation(
    {
      pathname: '/pc/ecom_design/tenant_001/history/123',
      search: '?tab=result',
      hash: '#preview',
    },
    base,
  ),
  '/history/123?tab=result#preview',
  '已具备服务器 fallback 的环境仍需兼容旧 History 深路径',
)
assert.equal(
  decodeQueryRouteLocation(
    {
      pathname: '/pc/ecom_design/tenant_001/',
      search: '?wechat_callback=1&code=test',
      hash: '',
    },
    base,
  ),
  '/?wechat_callback=1&code=test',
  '无 route 参数的登录回调查询参数不能丢失',
)
assert.equal(
  decodeQueryRouteLocation(
    {
      pathname: '/pc/ecom_design/tenant_001/',
      search: '?route=%2F%2Fevil.example',
      hash: '',
    },
    base,
  ),
  '/',
  '协议相对地址必须回退首页',
)
assert.equal(encodeQueryRouteHref('/', base), base, '首页地址不应携带冗余 route 参数')

const callbackParams = queryRouteSearchParams(
  '?route=%2F%3Fwechat_callback%3D1%26code%3Dwechat-code%26state%3Dwechat-state',
)
assert.equal(callbackParams.get('code'), 'wechat-code', '查询路由改写后仍须读取微信回调 code')
assert.equal(callbackParams.get('state'), 'wechat-state', '查询路由改写后仍须读取微信回调 state')
assert.equal(
  queryRouteSearchParams('?mode=decorate').get('mode'),
  'decorate',
  '尚未改写的顶层查询参数仍须兼容',
)
assert.equal(
  queryRouteSearchParams('?route=%2F%3Ftenant_sn%3Dstandalone_001').get('tenant_sn'),
  'standalone_001',
  '独立部署的 tenant_sn 在查询路由改写后不能丢失',
)
assert.equal(
  queryRouteSearchParams('?route=%2F%3Fcode%3Dinner&code=outer').get('code'),
  'outer',
  '混合回调地址必须优先使用同源顶层参数',
)

assert.ok(source.includes("window.addEventListener('popstate'"), '缺少浏览器前进后退监听')
assert.ok(source.includes("window.history[replace ? 'replaceState' : 'pushState']"), '缺少浏览器历史写入')
assert.ok(!source.includes('createWebHashHistory'), '查询参数方案不得退回 Hash 路由')
assert.ok(
  source.indexOf('...buildState(null, currentLocation') < source.indexOf('...window.history.state'),
  '刷新初始化必须保留已保存的 back/forward/scroll 状态',
)
assert.ok(authModalSource.includes('queryRouteSearchParams(location.search)'), '微信回调没有兼容 route 内部查询参数')
assert.match(routerSource, /router\.beforeEach\(async \(to, from\)[\s\S]{0,240}if \(to\.path === from\.path\) return/, '同页查询参数清理不得淡出并隐藏复用的页面内容')
assert.ok(homeViewSource.includes("route.query.mode === 'decorate'"), '首页装修模式没有读取 Vue 内部路由参数')
assert.ok(tenantSource.includes('queryRouteSearchParams(window.location.search)'), '租户识别没有兼容 route 内部查询参数')

console.log('Query route history contracts passed: refresh, dynamic paths, callbacks, history and no Hash')
