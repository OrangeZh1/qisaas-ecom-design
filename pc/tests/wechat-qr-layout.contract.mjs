import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'

const [source, qrCss] = await Promise.all([
  readFile(new URL('../src/components/auth/AuthModal.vue', import.meta.url), 'utf8'),
  readFile(new URL('../public/wechat-login.css', import.meta.url), 'utf8'),
])

assert.match(source, /:dismissible="false"/, '登录弹窗的遮罩和 ESC 关闭保护不能回退')
assert.match(source, /aria-label="关闭"[\s\S]{0,180}@click="auth\.modalOpen = false"/, '必须保留显式关闭按钮')

const frame = source.match(/<div\s+data-wechat-qr-frame[\s\S]*?<\/div>/)?.[0] || ''
assert.ok(frame, '缺少独立的微信二维码视口')
assert.match(frame, /size-\[200px\]/, '微信二维码必须收敛为 Image2 同款 200px 视口')
assert.match(frame, /overflow-hidden/, '二维码视口必须隐藏微信默认页的溢出内容')
assert.doesNotMatch(frame, /\bh-72\b/, '不得继续使用会裁切微信二维码的 18rem 高度')
assert.match(frame, /wechat-qr-frame/, '二维码容器缺少可控制 SDK 外层 iframe 的稳定类名')
assert.match(frame, /\{ ready: wechatQrReady \}/, '二维码 iframe 未在实际加载完成后显示')
assert.match(source, /\.wechat-qr-frame :deep\(iframe\)\s*\{[\s\S]*?width:\s*200px;[\s\S]*?height:\s*200px;[\s\S]*?border:\s*0;/, 'WxLogin 外层 iframe 默认 300×400，必须在父页强制为 200×200')
assert.match(source, /\.wechat-qr-frame\.ready :deep\(iframe\)\s*\{[\s\S]*?opacity:\s*1;/, '二维码就绪后未显示外层 iframe')

assert.match(source, /new window\.WxLogin\(\{/, '必须使用微信 WxLogin 组件生成紧凑二维码')
assert.match(source, /QRCode\.toDataURL\(wechatScanUrl\.value,/, '公众号授权地址必须由本站本地生成二维码')
assert.match(source, /wechatProvider\.value === 'oa'/, '二维码渲染必须按框架返回的公众号渠道分流')
assert.match(source, /alt="微信公众号登录二维码"/, '公众号二维码必须提供可访问名称')
assert.match(source, /href:\s*encodeURIComponent\(getWechatCssHref\(\)\)/, '必须向微信二维码注入受控样式')
assert.match(source, /data:text\/css;base64/, '二维码样式必须内嵌，避免微信 iframe 无法加载客户域名样式')
assert.match(source, /window\.btoa\(css\)/, '内嵌二维码样式必须稳定编码后传给微信组件')
assert.doesNotMatch(source, /new URL\('\.', window\.location\.href\)/, '不得相对租户页面地址生成二维码样式 URL')
assert.doesNotMatch(source, /<iframe[\s\S]*?title="微信扫码登录"/, '不得退回显示完整微信授权页的 iframe')
assert.match(qrCss, /html,[\s\S]*?body\s*\{[\s\S]*?width:\s*200px;[\s\S]*?height:\s*200px;[\s\S]*?overflow:\s*hidden;/, '注入样式必须固定 200px 且禁止内部滚动')
assert.match(qrCss, /\.impowerBox \.title,[\s\S]*?\.impowerBox \.info,[\s\S]*?\.impowerBox \.status[\s\S]*?display:\s*none;/, '必须隐藏微信默认标题、说明与状态重复内容')
assert.match(qrCss, /\.impowerBox \.qrcode[\s\S]*?width:\s*180px;[\s\S]*?height:\s*180px;/, '实际二维码需完整显示在紧凑视口内')

const wechatView = source.match(/<template v-else-if="view === 'wechat'">([\s\S]*?)<template v-else-if="view === 'policy'">/)?.[1] || ''
assert.ok(wechatView, '缺少微信扫码视图')
assert.doesNotMatch(wechatView, />微信扫码登录<\/p>/, '二维码下方不得重复显示微信扫码标题')
assert.doesNotMatch(wechatView, /二维码来自本站后台配置的微信开放平台/, '二维码下方不得重复显示来源说明')
assert.doesNotMatch(wechatView, /使用其他方式登录/, '底部返回入口需使用更紧凑的短标签')
assert.match(wechatView, /data-wechat-back[\s\S]{0,1200}返回其他登录方式/, '缺少紧凑的其他登录方式返回入口')
assert.match(source, /v-if="view !== 'main' && view !== 'wechat'"/, '微信扫码视图不得重复显示顶部返回入口')
assert.match(source, /<h3 v-if="view !== 'wechat'"/, '微信扫码视图不得显示通用标题')
assert.match(source, /<p v-if="view !== 'wechat'" class="mt-1 text-sm text-muted">/, '微信扫码视图不得显示通用副标题')
assert.match(source, /v-if="wechatRenderError"[\s\S]{0,500}打开微信登录页面/, '仅组件失败时提供低权重备用入口')
assert.match(source, /createWxLoginScriptLoader\(\{[\s\S]*?timeoutMs:\s*WECHAT_SDK_TIMEOUT_MS/, 'WxLogin SDK 加载必须有界且可重试')
assert.match(source, /loadWechatScanUrl\(requestController\.signal\)/, '扫码地址请求必须可取消，刷新后旧请求不得污染新轮次')
assert.match(source, /const sdkErrorPromise = loadWxLoginScript\(\)[\s\S]{0,420}const scanSession = await loadWechatScanUrl\(requestController\.signal\)/, '首次二维码必须并行预热微信 SDK，不能等扫码地址返回后再串行加载')
assert.match(source, /scanSession\.provider === 'open'[\s\S]{0,160}const sdkError = await sdkErrorPromise[\s\S]{0,120}if \(sdkError\) throw sdkError/, 'WxLogin SDK 异常只能阻断开放平台渠道，不能影响公众号本地二维码')
assert.match(source, /const scanSession = await loadWechatScanUrl\(requestController\.signal\)[\s\S]{0,180}attemptId !== wechatAttemptId[\s\S]{0,280}wechatScanUrl\.value = scanSession\.url/, '旧轮次扫码地址响应不得覆盖刷新后的二维码')
assert.match(source, /finally \{[\s\S]{0,120}attemptId === wechatAttemptId[\s\S]{0,260}wechatLoading\.value = false/, '旧轮次 finally 不得清除新轮次 loading 状态')
assert.match(source, /observeWechatQrReadiness\(\{[\s\S]*?iframeInsertTimeoutMs:[\s\S]*?frameLoadTimeoutMs:/, '必须覆盖 iframe 晚插入、晚 load 与超时')
assert.match(source, /attemptId !== wechatAttemptId/, '重复刷新必须使旧轮次失效')
assert.match(source, /role="status"[\s\S]{0,300}二维码生成中/, '二维码生成中提示必须可被辅助技术感知')
assert.match(source, /checkWechatPageCallback[\s\S]*?queryRouteSearchParams\(window\.location\.search\)/, 'WxLogin 顶层回调必须兼容查询参数路由')
assert.match(source, /window\.self !== window\.top \|\| window\.name === WECHAT_QR_MOUNT_ID/, 'iframe 与备用弹窗必须交由父窗口轮询，不能重复消费一次性 code')
assert.match(source, /params\.get\('wechat_callback'\) !== '1'/, '只允许处理本站发起的微信回调')
assert.match(source, /const state = wechatState\.value[\s\S]{0,180}loadWechatScanStatus\(state\)/, '公众号扫码后必须轮询框架公共授权状态')
assert.match(source, /status\.status === 'ready' && status\.code/, '只有微信授权完成后才能发起登录')

assert.match(
  source,
  /max-h-\[calc\(100dvh-2rem\)\][^'"]*overflow-y-auto/,
  '低高度视口必须允许弹窗整体滚动，不能裁掉底部动作',
)

console.log('WeChat QR contracts passed: OA local QR, compact WxLogin, framework polling and guarded dismissal')

await import('./wechat-qr-lifecycle.contract.mjs')
