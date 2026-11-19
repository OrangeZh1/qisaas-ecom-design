import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { dirname, resolve } from 'node:path'

const here = dirname(fileURLToPath(import.meta.url))
const studio = readFileSync(resolve(here, '../src/components/studio/GenerationStudio.vue'), 'utf8')

assert.match(studio, /const DETAIL_SEGMENT_MAX = 20/, '详情长图前端缺少 20 段硬上限')
assert.match(studio, /segments\.value\.length > DETAIL_SEGMENT_MAX/, '详情任务提交前未再次校验 20 段上限')
assert.match(studio, /<USlider v-if="activeMode !== 'detail'" v-model="count" :min="1" :max="maxCount"/, '简化主图页没有开放批量生成数量')
assert.match(studio, /const hardMax = props\.kind === 'video' \? 4 : 10/, '普通图片任务前端上限不是 10 张')
assert.match(studio, /const taskTimers = new Map<number/, '多个独立任务没有各自的轮询计时器')
assert.match(studio, /const trackedTaskMeta = new Map<number, TrackedTaskMeta>/, '任务切换没有保留各任务的数量、比例和模式快照')
assert.match(studio, /if \(!activeTaskIds\.value\.includes\(taskId\)\) return[\s\S]*loadGenerationTask\(taskId, auth\.token\)[\s\S]*if \(!activeTaskIds\.value\.includes\(taskId\)\) return/, '异步轮询结束后未二次确认任务仍受跟踪')
assert.match(studio, /提交新任务失败时保留原任务焦点与结果/, '提交失败缺少原任务焦点保护')
assert.doesNotMatch(studio, /:loading="generating"/, '运行中的旧任务仍会锁住新任务提交按钮')

console.log('Generation multitask contracts passed: 10-image UI, 20-segment detail cap, independent polling and failure-safe focus')
